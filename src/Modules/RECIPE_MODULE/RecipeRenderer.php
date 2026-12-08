<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\{SectionBuilder, WindowBuilder};
use Closure;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	ItemRef,
	ItemUse,
	MetaRecipeDefinition,
	NeededItem,
	NeededItems,
	QlRule,
	RecipeDefinition,
	SkillRequirement,
	Way,
};

/**
 * A plain window for a recipe in the JSON format: what one needs, then the steps
 *
 * This is the interim output until the rendering gets its own design.
 */
final class RecipeRenderer {
	/**
	 * @param Closure(int):?AODBEntry  $findItem   Looks up an item by its low ID
	 * @param Closure(string):Document $parseNotes Parses AoXML notes
	 */
	public function __construct(
		private Closure $findItem,
		private Closure $parseNotes,
	) {
	}

	public function render(int $id, RecipeDefinition $recipe, ?Recipe $parent=null): WindowBuilder {
		$window = B::window("Recipe for {$recipe->name}")->add(
			$this->header($id, $recipe->author, $parent),
			$this->ingredients($recipe),
		);
		foreach ($recipe->steps as $i => $step) {
			$section = B::section('Step ' . ($i + 1));
			if ($step->times > 1) {
				$section->add(B::p(B::text('Do this ', B::strong("{$step->times} times"), ', each time with a new source on the same target:')));
			}
			if (count($step->ways) === 1) {
				$section->add(...$this->way($recipe, $step->ways[0], $step->result->item));
			} else {
				$ways = B::ul();
				foreach ($step->ways as $way) {
					$ways->add(B::li()->add(...$this->way($recipe, $way, $step->result->item)));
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
		$window = B::window($meta->name)->add(
			$this->header($id, $meta->author, $parent),
			B::section('Choose a recipe')->add(count($parts) ? $list : B::p('There are no recipes for this yet.')),
		);
		if (isset($meta->notes)) {
			$window->add(B::section('Notes')->add(($this->parseNotes)($meta->notes)));
		}
		return $window;
	}

	private function header(int $id, ?string $author, ?Recipe $parent): Content {
		return B::dl()
			->addField('Recipe Id', B::strong((string)$id))
			->addField('Author', B::strong($author ?? 'Unknown'))
			->addField('Part of', isset($parent) ? B::cmd("recipe {$parent->id}", $parent->name) : null);
	}

	private function ingredients(RecipeDefinition $recipe): SectionBuilder {
		$needed = NeededItems::of($recipe);
		$list = B::ul();
		foreach ($needed->required as $item) {
			$list->addItem($this->neededItem($item));
		}
		foreach ($needed->alternatives as $alternative) {
			$ways = array_values(array_filter(
				array_map(
					fn (array $items): ?InlineContent => count($items)
						? B::join(array_map($this->neededItem(...), $items), ' and ')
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

	private function neededItem(NeededItem $item): InlineContent {
		return B::text(
			"{$item->amount}× ",
			$this->item($item->item),
			$item->consumed ? null : ' (not used up)',
		);
	}

	/** @return list<Content> */
	private function way(RecipeDefinition $recipe, Way $way, string $result): array {
		$lines = [
			B::text(
				$this->use($recipe, $way->source),
				B::strong(' + '),
				$this->use($recipe, $way->target),
				B::strong(' = '),
				$this->item($recipe->items[$result]),
			),
		];
		if (isset($way->skills)) {
			$lines[] = B::text('Skills: ', count($way->skills) ? B::join(array_map($this->skill(...), $way->skills)) : 'none');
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

	private function skill(SkillRequirement $req): InlineContent {
		$name = B::skill($req->skill->value, $req->skill->fullName());
		if (isset($req->value)) {
			return B::text($name, ' ', B::strong((string)$req->value));
		}
		if (isset($req->factor, $req->of)) {
			return B::text($name, ' ', B::strong("{$req->factor} × QL"), " of the {$req->of->value}");
		}
		return $name;
	}

	private function item(ItemRef $ref): InlineContent {
		$entry = ($this->findItem)($ref->lowId);
		if ($entry === null || $entry->lowid !== $ref->lowId) {
			return B::text("Item {$ref->lowId} ", B::error('(Item not in game!)'));
		}
		$range = ($ref->ql === null) ? " (QL {$ref->lowestQl()}-{$ref->highestQl()})" : null;
		return B::text($entry->itemLink($ref->highestQl()), $range);
	}
}
