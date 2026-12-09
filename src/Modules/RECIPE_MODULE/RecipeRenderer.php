<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\{SectionBuilder, WindowBuilder};
use Closure;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	ItemRef,
	ItemSource,
	ItemSources,
	ItemUse,
	Location,
	MetaRecipeDefinition,
	NeededItem,
	NeededItems,
	NpcRef,
	QlRule,
	RecipeDefinition,
	Side,
	SkillRequirement,
	SourceType,
	Way,
	WorldObjectRef,
};

/**
 * A plain window for a recipe in the JSON format: what one needs, then the steps
 *
 * This is the interim output until the rendering gets its own design.
 */
final class RecipeRenderer {
	/**
	 * @param Closure(int):?AODBEntry         $findItem    Looks up an item by its low ID
	 * @param Closure(string):Document        $parseNotes  Parses AoXML notes
	 * @param ?Closure(int):?ItemSources      $findSources Where to get the item with this low ID
	 * @param ?Closure(string):?InlineContent $parseInline Parses AoXML that stays on one line
	 */
	public function __construct(
		private Closure $findItem,
		private Closure $parseNotes,
		private ?Closure $findSources=null,
		private ?Closure $parseInline=null,
	) {
	}

	public function render(int $id, RecipeDefinition $recipe, ?Recipe $parent=null): WindowBuilder {
		$needed = NeededItems::of($recipe);
		$window = B::window("Recipe for {$recipe->name}")->add(
			$this->header($id, $recipe->author, $parent),
			$this->ingredients($needed),
		);
		if (count($needed->world)) {
			$window->add($this->alsoNeeded($needed->world));
		}
		foreach ($recipe->steps as $i => $step) {
			$section = B::section('Step ' . ($i + 1));
			if ($step->times > 1) {
				$section->add(B::p(B::text(
					'Do this ',
					B::strong("{$step->times} times"),
					$step->repeats === Side::Source
						? ', each time with a new source on the same target:'
						: ', each time with the same source on a new target:',
				)));
			}
			if (count($step->ways) === 1) {
				$section->add(...$this->way($recipe, $step->ways[0], $step->resultItems()));
			} else {
				$ways = B::ul();
				foreach ($step->ways as $way) {
					$ways->add(B::li()->add(...$this->way($recipe, $way, $step->resultItems())));
				}
				$section->add(B::p('One of these ways:'), $ways);
			}
			if (isset($step->notes)) {
				$section->add(($this->parseNotes)($step->notes));
			}
			$window->add(B::pagebreak(), $section);
		}
		if (isset($recipe->notes)) {
			$window->add(B::pagebreak(), B::section('Notes')->add(($this->parseNotes)($recipe->notes)));
		}
		return $window;
	}

	/**
	 * A meta recipe: its notes and the recipes that are part of it
	 *
	 * @param list<Recipe> $parts
	 */
	public function renderMeta(int $id, MetaRecipeDefinition $meta, ?Recipe $parent, array $parts): WindowBuilder {
		$list = B::ul();
		foreach ($parts as $part) {
			$list->addItem(B::text(
				B::cmd("recipe {$part->id}", $part->name),
				($part->format === RecipeFileFormat::Meta) ? ' (several recipes)' : null,
			));
		}
		$window = B::window($meta->name)->add($this->header($id, $meta->author, $parent));
		if (count($parts) || !count($meta->items)) {
			$window->add(B::section('Choose a recipe')->add(count($parts) ? $list : B::p('There are no recipes for this yet.')));
		}
		if (isset($meta->notes)) {
			$window->add(B::section('Notes')->add(($this->parseNotes)($meta->notes)));
		}
		if (count($meta->items)) {
			$items = B::ul();
			foreach ($meta->items as $ref) {
				$items->addItem($this->item($ref));
			}
			$window->add(B::pagebreak(), B::section('Items')->add($items));
		}
		return $window;
	}

	private function header(int $id, ?string $author, ?Recipe $parent): Content {
		return B::dl()
			->addField('Recipe Id', B::strong((string)$id))
			->addField('Author', B::strong($author ?? 'Unknown'))
			->addField('Part of', isset($parent) ? B::cmd("recipe {$parent->id}", $parent->name) : null);
	}

	private function ingredients(NeededItems $needed): SectionBuilder {
		$list = B::ul();
		foreach ($needed->required as $item) {
			$list->addItem($this->neededItem($item));
		}
		foreach ($needed->alternatives as $alternative) {
			$ways = array_values(array_filter(
				array_map(
					fn (array $items): ?InlineContent => count($items)
						? B::join(array_map(fn (NeededItem $item): InlineContent => $this->neededItem($item, inAlternative: true), $items), ' and ')
						: null,
					$alternative->ways,
				),
			));
			if (count($ways)) {
				$list->addItem(B::text('For step ' . ($alternative->step + 1) . ': ', B::join($ways, ', ', ' or ')));
			}
		}
		return B::section('Ingredients')->add($list);
	}

	/**
	 * The objects and NPCs every way needs, with where they are and their notes
	 *
	 * @param list<NeededItem> $world
	 */
	private function alsoNeeded(array $world): SectionBuilder {
		$list = B::ul();
		foreach ($world as $needed) {
			$ref = $needed->item;
			assert(!($ref instanceof ItemRef));
			$li = B::li()->add(B::p($this->item($ref)));
			if (isset($ref->notes)) {
				$li->add(($this->parseNotes)($ref->notes));
			}
			$list->add($li);
		}
		return B::section('You also need')->add($list);
	}

	/**
	 * "1× Item: where to get it"; in an alternative the sources go in parentheses,
	 * so their "or" is not mistaken for the one between the ways
	 */
	private function neededItem(NeededItem $item, bool $inAlternative=false): InlineContent {
		if (!($item->item instanceof ItemRef)) {
			return $this->item($item->item);
		}
		$sources = isset($this->findSources) ? ($this->findSources)($item->item->lowId) : null;
		return B::text(
			"{$item->amount}× ",
			$this->item($item->item),
			$item->consumed ? null : ' (not used up)',
			match (true) {
				!isset($sources) => null,
				$inAlternative => B::text(' (', B::join(array_map($this->source(...), $sources->sources), ', ', ', or '), ')'),
				default => B::text(': ', B::join(array_map($this->source(...), $sources->sources), ', ', ', or ')),
			},
		);
	}

	/** "Guarding the Source quest", "drops from The Beast in Pandemonium", "sold in …" */
	private function source(ItemSource $source): InlineContent {
		if ($source->type === SourceType::Other) {
			return B::text($this->inline($source->name), self::range('QL', $source->minQl, $source->maxQl));
		}
		return B::text(
			match ($source->type) {
				SourceType::Shop => "sold in {$source->name}",
				SourceType::Drop => "drops from {$source->name}",
				SourceType::Quest => "{$source->name} quest",
				SourceType::Dungeon => "found in {$source->name}",
			},
			self::location($source->location),
			self::range('QL', $source->minQl, $source->maxQl),
			isset($source->notes) ? B::text(' (', $this->inline($source->notes), ')') : null,
		);
	}

	private function inline(string $aoxml): InlineContent {
		$content = isset($this->parseInline) ? ($this->parseInline)($aoxml) : null;
		return $content ?? B::text(strip_tags($aoxml));
	}

	/**
	 * @param non-empty-list<string> $results
	 *
	 * @return list<Content>
	 */
	private function way(RecipeDefinition $recipe, Way $way, array $results): array {
		$made = B::join(array_map(fn (string $alias): InlineContent => $this->item($recipe->items[$alias]), $results), B::strong(' + '));
		$lines = [
			isset($way->target)
				? B::text(
					$this->use($recipe, $way->source),
					B::strong(' + '),
					$this->use($recipe, $way->target),
					B::strong(' = '),
					$made,
				)
				: B::text(
					'Use (right-click) ',
					$this->use($recipe, $way->source),
					B::strong(' = '),
					$made,
				),
		];
		if (isset($way->skills)) {
			$lines[] = B::text('Skills: ', count($way->skills) ? B::join(array_map(fn (SkillRequirement $req): InlineContent => $this->skill($req, $way->isUse()), $way->skills)) : 'none');
		}
		$blocks = [B::p(B::join($lines, B::br()))];
		if (isset($way->notes)) {
			$blocks[] = ($this->parseNotes)($way->notes);
		}
		return $blocks;
	}

	private function use(RecipeDefinition $recipe, ItemUse $use): InlineContent {
		$limits = array_values(array_filter([
			isset($use->minQl) ? B::text('at least ', $this->ql($use->minQl)) : null,
			isset($use->maxQl) ? B::text('at most ', $this->ql($use->maxQl)) : null,
		]));
		return B::text(
			$this->item($recipe->items[$use->item]),
			count($limits) ? B::text(' (QL ', B::join($limits, ', '), ')') : null,
		);
	}

	private function ql(int|QlRule $ql): string {
		if (is_int($ql)) {
			return (string)$ql;
		}
		return "{$ql->factor} × the QL of the {$ql->of->value}";
	}

	private function skill(SkillRequirement $req, bool $isUse=false): InlineContent {
		$name = B::skill($req->skill->value, $req->skill->fullName());
		if (isset($req->value)) {
			return B::text($name, ' ', B::strong((string)$req->value));
		}
		if (isset($req->factor, $req->of)) {
			return B::text($name, ' ', B::strong("{$req->factor} × QL"), $isUse ? ' of the used item' : " of the {$req->of->value}");
		}
		return $name;
	}

	private function item(ItemRef|WorldObjectRef|NpcRef $ref): InlineContent {
		if ($ref instanceof WorldObjectRef) {
			return B::text(B::strong($ref->name), self::range('QL', $ref->minQl, $ref->maxQl), self::location($ref->location));
		}
		if ($ref instanceof NpcRef) {
			return B::text(B::strong($ref->name), self::range('level', $ref->minLevel, $ref->maxLevel), self::location($ref->location));
		}
		$entry = ($this->findItem)($ref->lowId);
		if ($entry === null || $entry->lowid !== $ref->lowId) {
			return B::text("Item {$ref->lowId} ", B::error('(Item not in game!)'));
		}
		$range = ($ref->ql === null) ? " (QL {$ref->lowestQl()}-{$ref->highestQl()})" : null;
		return B::text($entry->itemLink($ref->highestQl()), $range);
	}

	/** " (QL 100+)", " (level 50-100)", " (QL up to 200)" or nothing */
	private static function range(string $unit, ?int $min, ?int $max): ?string {
		return match (true) {
			isset($min, $max) => " ({$unit} {$min}-{$max})",
			isset($min) => " ({$unit} {$min}+)",
			isset($max) => " ({$unit} up to {$max})",
			default => null,
		};
	}

	/** " in Inferno (1328, 583)", " in Temple of the Three Winds" or nothing */
	private static function location(null|string|Location $location): ?string {
		if ($location === null) {
			return null;
		}
		if (is_string($location)) {
			return " in {$location}";
		}
		$coordinates = isset($location->x, $location->y) ? " ({$location->x}, {$location->y})" : '';
		return " in {$location->playfield->long()}{$coordinates}";
	}
}
