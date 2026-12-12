<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\{SectionBuilder, WindowBuilder};
use Closure;
use Nadybot\Core\Markup\Widgets\Warning;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	ItemFamily,
	ItemRef,
	ItemSource,
	ItemSources,
	Location,
	MetaRecipeDefinition,
	NeededItem,
	NeededItems,
	NpcRef,
	QlResolver,
	QlRule,
	RecipeCompleteness,
	RecipeDefinition,
	ResolvedQls,
	Side,
	SkillRequirement,
	SourceType,
	StepResult,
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
	 * @param Closure(int, int):?AODBEntry    $findItem    Looks up an item by its low and high ID
	 * @param Closure(string):Document        $parseNotes  Parses AoXML notes
	 * @param ?Closure(int):?ItemSources      $findSources Where to get the item with this low ID
	 * @param ?Closure(string):?InlineContent $parseInline Parses AoXML that stays on one line
	 * @param ?Closure(int):list<int>         $findMakers  IDs of the recipes that make the item with this low ID
	 * @param bool                            $check       Flag what a recipe leaves open: unknown QLs, skills and skill values
	 * @param ?Closure(int):list<AODBEntry>   $findFamily  All items of the family of the item with this low ID
	 */
	public function __construct(
		private Closure $findItem,
		private Closure $parseNotes,
		private ?Closure $findSources=null,
		private ?Closure $parseInline=null,
		private ?Closure $findMakers=null,
		private bool $check=false,
		private ?Closure $findFamily=null,
	) {
	}

	/** @param ?ResolvedQls $qls The QLs of the items for one QL of the result, see QlResolver */
	public function render(int $id, RecipeDefinition $recipe, ?Recipe $parent=null, ?ResolvedQls $qls=null): WindowBuilder {
		$needed = NeededItems::of($recipe);
		$open = $this->check ? RecipeCompleteness::of($recipe) : null;
		$title = isset($qls) ? "Recipe for {$recipe->name} (QL {$qls->ql})" : "Recipe for {$recipe->name}";
		$window = B::window($title)->add(
			$this->header($id, $recipe->author, $parent),
			$this->ingredients($id, $recipe, $needed, $qls, $open),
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
			if (isset($qls)) {
				foreach ($this->qlWarnings($recipe, $step->ways, $qls) as $warning) {
					$section->add(B::p($warning));
				}
			}
			foreach ($step->ways as $wayIndex => $way) {
				if ($wayIndex > 0) {
					$section->add(B::p(B::strong('OR')));
				}
				$section->add(...$this->way($recipe, $way, $step->results, $qls, $open));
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
	 * Its items are only there to find it, so they are not shown.
	 *
	 * @param list<Recipe>    $parts
	 * @param array<int,true> $incomplete The IDs of the parts that leave something open, flagged as such
	 */
	public function renderMeta(int $id, MetaRecipeDefinition $meta, ?Recipe $parent, array $parts, array $incomplete=[]): WindowBuilder {
		$list = B::ul();
		foreach ($parts as $part) {
			$list->addItem(B::text(
				B::cmd("recipe {$part->id}", $part->name),
				($part->format === RecipeFileFormat::Meta) ? ' (several recipes)' : null,
				isset($incomplete[$part->id]) ? self::incomplete() : null,
			));
		}
		$window = B::window($meta->name)->add($this->header($id, $meta->author, $parent));
		if (count($parts) || !count($meta->items)) {
			$window->add(B::section('Choose a recipe')->add(count($parts) ? $list : B::p('There are no recipes for this yet.')));
		}
		if (isset($meta->notes)) {
			$window->add(B::section('Notes')->add(($this->parseNotes)($meta->notes)));
		}
		return $window;
	}

	/** " (incomplete)" after a link to a recipe that leaves something open */
	public static function incomplete(): InlineContent {
		return B::text(' (', B::red('incomplete'), ')');
	}

	private function header(int $id, ?string $author, ?Recipe $parent): Content {
		return B::dl()
			->addField('Recipe Id', B::strong((string)$id))
			->addField('Author', B::strong($author ?? 'Unknown'))
			->addField('Part of', isset($parent) ? B::cmd("recipe {$parent->id}", $parent->name) : null);
	}

	private function ingredients(int $id, RecipeDefinition $recipe, NeededItems $needed, ?ResolvedQls $qls, ?RecipeCompleteness $open): SectionBuilder {
		$list = B::ul();
		foreach ($needed->required as $item) {
			$list->addItem($this->neededItem($id, $recipe, $item, $qls, $open));
		}
		foreach ($needed->alternatives as $alternative) {
			$ways = array_values(array_filter(
				array_map(
					fn (array $items): ?InlineContent => count($items)
						? B::join(array_map(fn (NeededItem $item): InlineContent => $this->neededItem($id, $recipe, $item, $qls, $open, inAlternative: true), $items), ' and ')
						: null,
					$alternative->ways,
				),
			));
			if (count($ways)) {
				$list->addItem(B::join($ways, B::text(B::br(), B::strong('or'), ' ')));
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
	 * "1× Item: where to get it [recipe]": the item sources, then a link "recipe" to
	 * every other recipe that makes it; in an alternative the sources go in
	 * parentheses, so their "or" is not mistaken for the one between the ways
	 *
	 * @param int $id The ID of the recipe shown, which does not count as a maker
	 */
	private function neededItem(int $id, RecipeDefinition $recipe, NeededItem $item, ?ResolvedQls $qls, ?RecipeCompleteness $open, bool $inAlternative=false): InlineContent {
		if (!($item->item instanceof ItemRef)) {
			return $this->item($item->item);
		}
		$sources = isset($this->findSources) ? ($this->findSources)($item->item->lowId) : null;
		$makers = isset($this->findMakers) ? ($this->findMakers)($item->item->lowId) : [];
		$where = array_map($this->source(...), $sources->sources ?? []);
		$recipes = array_map(
			static fn (int $maker): InlineContent => B::text(' [', B::cmd("recipe {$maker}", 'recipe'), ']'),
			array_values(array_filter($makers, static fn (int $maker): bool => $maker !== $id)),
		);
		return B::text(
			"{$item->amount}× ",
			$this->item(
				$item->item,
				$qls?->of($item->alias),
				minimum: $qls?->isMinimum($item->alias) ?? false,
				qlMissing: $open?->itemQlMissing($item->alias) ?? false,
				overview: true,
				limits: $this->sharedLimits($recipe, $item->alias),
			),
			$item->consumed ? null : ' (not used up)',
			match (true) {
				!count($where) => null,
				$inAlternative => B::text(' (', B::join($where, ', ', ', or '), ')'),
				default => B::text(': ', B::join($where, ', ', ', or ')),
			},
			...$recipes,
		);
	}

	/**
	 * The absolute QL limits all uses of an item share, "100+" or "20-50", so the
	 * ingredients show them like the steps do; null if a use has none or other ones
	 */
	private function sharedLimits(RecipeDefinition $recipe, string $alias): ?string {
		$shared = null;
		foreach ($recipe->steps as $step) {
			foreach ($step->ways as $way) {
				foreach ([$way->source, $way->target] as $use) {
					if (!isset($use) || $use->item !== $alias) {
						continue;
					}
					$min = $use->minQl;
					$max = $use->maxQl;
					if ($min instanceof QlRule || $max instanceof QlRule) {
						return null;
					}
					$ref = $recipe->items[$alias];
					$limits = self::limits($min, $max, ($ref instanceof ItemRef) ? $this->topQl($ref) : null);
					if (!isset($limits) || (isset($shared) && $shared !== $limits)) {
						return null;
					}
					$shared = $limits;
				}
			}
		}
		return $shared;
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
	 * @param non-empty-list<StepResult> $results
	 *
	 * @return list<Content>
	 */
	private function way(RecipeDefinition $recipe, Way $way, array $results, ?ResolvedQls $qls, ?RecipeCompleteness $open): array {
		$made = B::join(array_map(fn (StepResult $result): InlineContent => $this->result($recipe, $way, $result, $qls), $results), B::strong(' + '));
		$lines = [
			isset($way->target)
				? B::text(
					$this->use($recipe, $way, Side::Source, $qls, $open),
					B::strong(' + '),
					$this->use($recipe, $way, Side::Target, $qls, $open),
					B::strong(' = '),
					$made,
				)
				: B::text(
					'Use (right-click) ',
					$this->use($recipe, $way, Side::Source, $qls, $open),
					B::strong(' = '),
					$made,
				),
		];
		foreach ([Side::Source, Side::Target] as $side) {
			[$limits, $relative] = $this->useLimits($recipe, $way, $side, $qls);
			if (isset($limits) && $relative) {
				$name = match (true) {
					$way->isUse() => 'Used item',
					$side === Side::Source => 'Source',
					default => 'Target',
				};
				$lines[] = B::i("{$name}: QL {$limits}");
			}
		}
		$skills = array_map(fn (SkillRequirement $req): InlineContent => $this->skill($req, $way, $qls, isset($open)), $way->skills ?? []);
		if (isset($open) && RecipeCompleteness::skillsMissing($way)) {
			$lines[] = B::text('Skills: ', self::unknown());
		} elseif (isset($way->skills) && count($skills) < 2) {
			$lines[] = B::text('Skills: ', $skills[0] ?? 'none');
		} elseif (count($skills) > 1) {
			$lines[] = 'Skills:';
		}
		$blocks = [B::p(B::join($lines, B::br()))];
		if (count($skills) > 1) {
			$list = B::ul();
			foreach ($skills as $skill) {
				$list->addItem($skill);
			}
			$blocks[] = B::indent($list);
		}
		if (isset($way->notes)) {
			$blocks[] = ($this->parseNotes)($way->notes);
		}
		return $blocks;
	}

	/** An item that a way makes, or the text of a result that is no one defined item */
	private function result(RecipeDefinition $recipe, Way $way, StepResult $result, ?ResolvedQls $qls): InlineContent {
		if (isset($result->item)) {
			$final = ($recipe->itemRoles()[$result->item] ?? null) === RecipeItemRole::Result;
			return $this->item($recipe->items[$result->item], $qls?->of($result->item), overview: $final);
		}
		assert(isset($result->text));
		$ql = isset($result->ql) ? $qls?->side($way, $result->ql->sameAs) : null;
		return B::text($this->inline($result->text), isset($ql) ? " (QL {$ql})" : null);
	}

	/**
	 * A source or target with its QL limits if they are numbers; limits
	 * relative to the QL of the other side get a line of their own in way()
	 */
	private function use(RecipeDefinition $recipe, Way $way, Side $side, ?ResolvedQls $qls, ?RecipeCompleteness $open): InlineContent {
		$use = $way->use($side);
		assert(isset($use));
		[$limits, $relative] = $this->useLimits($recipe, $way, $side, $qls);
		$inline = $relative ? null : $limits;
		$ql = $qls?->of($use->item);
		if (isset($inline) && !isset($ql)) {
			// The limits say the QLs: link the lowest QL that is enough instead of the item's range
			$ql = is_int($use->minQl) ? $use->minQl : (is_int($use->maxQl) ? $use->maxQl : null);
		}
		return B::text(
			$this->item($recipe->items[$use->item], $ql, showQl: !isset($inline), qlMissing: $open?->qlMissing($use) ?? false),
			isset($inline) ? " (QL {$inline})" : null,
		);
	}

	/**
	 * The QL limits of a side of a way, and whether they are relative to a QL
	 * that is not known
	 *
	 * @return array{?string,bool}
	 */
	private function useLimits(RecipeDefinition $recipe, Way $way, Side $side, ?ResolvedQls $qls): array {
		$use = $way->use($side);
		if (!isset($use)) {
			return [null, false];
		}
		$min = isset($use->minQl) ? $this->ql($use->minQl, $way, $qls, atLeast: true) : null;
		$max = isset($use->maxQl) ? $this->ql($use->maxQl, $way, $qls, atLeast: false) : null;
		$ref = $recipe->items[$use->item];
		$top = ($ref instanceof ItemRef) ? $this->topQl($ref) : null;
		return [self::limits($min, $max, $top), is_string($min) || is_string($max)];
	}

	/**
	 * The QL limits of a use: "24-50", "24+", "at most 50", or with a QL that
	 * is not known "at least 0.2 × the QL of the target"
	 *
	 * @param ?int $top The highest QL the item exists in: a maximum that reaches it is no limit, "24+"
	 */
	private static function limits(null|int|string $min, null|int|string $max, ?int $top=null): ?string {
		if (is_int($max) && isset($top) && $max >= $top) {
			$max = null;
		}
		if (is_int($min) && is_int($max)) {
			return "{$min}-{$max}";
		}
		$limits = array_values(array_filter([
			match (true) {
				is_int($min) => "{$min}+",
				isset($min) => "at least {$min}",
				default => null,
			},
			isset($max) ? "at most {$max}" : null,
		]));
		return count($limits) ? implode(', ', $limits) : null;
	}

	/** A QL limit: a number, or factor × the QL of the other side, computed if that QL is known */
	private function ql(int|QlRule $ql, Way $way, ?ResolvedQls $qls, bool $atLeast): int|string {
		if (is_int($ql)) {
			return $ql;
		}
		$of = $qls?->side($way, $ql->of);
		if (isset($of)) {
			return $atLeast ? QlResolver::atLeast($ql->factor * $of) : QlResolver::atMost($ql->factor * $of);
		}
		return (($ql->factor === 1.0) ? '' : "{$ql->factor} × ") . "the QL of the {$ql->of->value}";
	}

	/** @param bool $check Flag a skill without a value */
	private function skill(SkillRequirement $req, Way $way, ?ResolvedQls $qls, bool $check): InlineContent {
		$name = B::skill($req->skill->value, $req->skill->fullName());
		if (isset($req->value)) {
			return B::text($name, ' ', B::strong((string)$req->value));
		}
		if (isset($req->factor, $req->of)) {
			$of = $qls?->side($way, $req->of);
			if (isset($of)) {
				return B::text($name, ' ', B::strong((string)QlResolver::atLeast($req->factor * $of)));
			}
			return B::text($name, ' ', B::strong("{$req->factor} × QL"), $way->isUse() ? ' of the used item' : " of the {$req->of->value}");
		}
		return $check ? B::text($name, ' ', self::unknown()) : $name;
	}

	/** "???" for what a recipe leaves open */
	private static function unknown(): InlineContent {
		return B::red('???');
	}

	/**
	 * The warnings of a step shown for one QL of the result: QLs that cannot be
	 * computed, and items that do not exist in the QL they need
	 *
	 * @param list<Way> $ways
	 *
	 * @return list<InlineContent>
	 */
	private function qlWarnings(RecipeDefinition $recipe, array $ways, ResolvedQls $qls): array {
		$warnings = [];
		$missing = false;
		foreach ($ways as $way) {
			foreach (self::sidesWithRules($way) as $side) {
				$missing = $missing || ($qls->side($way, $side) === null);
			}
			foreach (array_filter([$way->source, $way->target]) as $use) {
				$ref = $recipe->items[$use->item];
				$ql = $qls->of($use->item);
				if (!($ref instanceof ItemRef) || !isset($ql) || ($ql >= $ref->lowestQl() && $ql <= $ref->highestQl())) {
					continue;
				}
				$warnings[$use->item] = Warning::of(
					$this->item($ref),
					" is needed in QL {$ql}, but only exists in QL {$ref->lowestQl()}-{$ref->highestQl()}.",
				);
			}
		}
		if ($missing) {
			array_unshift($warnings, Warning::of('Cannot compute the required QLs of this step due to missing dependencies.'));
		}
		return array_values($warnings);
	}

	/**
	 * The sides of a way whose QL a skill or QL limit is relative to
	 *
	 * @return list<Side>
	 */
	private static function sidesWithRules(Way $way): array {
		$sides = [];
		foreach ($way->skills ?? [] as $req) {
			if (isset($req->factor, $req->of)) {
				$sides[$req->of->value] = $req->of;
			}
		}
		foreach ([$way->source, $way->target] as $use) {
			foreach ([$use?->minQl, $use?->maxQl] as $limit) {
				if ($limit instanceof QlRule) {
					$sides[$limit->of->value] = $limit->of;
				}
			}
		}
		return array_values($sides);
	}

	/**
	 * @param ?int    $ql        The QL the item is needed in, if known
	 * @param bool    $showQl    Whether to show that QL after an item with a QL range: not when the QL limits of its use say it
	 * @param bool    $minimum   Whether that QL is the lowest that is enough, shown as "QL 24+"
	 * @param bool    $qlMissing Whether the recipe leaves the QL open, shown as "(QL ???)"
	 * @param bool    $overview  Whether the item is shown with all its QLs (ingredients and final
	 *                           results): with links to each part of its family, and else linked
	 *                           in its highest QL; inside a step it is linked in its lowest QL
	 * @param ?string $limits    The QL limits of its uses, "100+", shown instead of its QL range
	 */
	private function item(ItemRef|WorldObjectRef|NpcRef $ref, ?int $ql=null, bool $showQl=true, bool $minimum=false, bool $qlMissing=false, bool $overview=false, ?string $limits=null): InlineContent {
		if ($ref instanceof WorldObjectRef) {
			return B::text(B::strong($ref->name), self::range('QL', $ref->minQl, $ref->maxQl), self::location($ref->location));
		}
		if ($ref instanceof NpcRef) {
			return B::text(B::strong($ref->name), self::range('level', $ref->minLevel, $ref->maxLevel), self::location($ref->location));
		}
		$entry = ($this->findItem)($ref->lowId, $ref->highId);
		if ($entry === null) {
			return B::text("Item {$ref->lowId} ", B::error('(Item not in game!)'));
		}
		$family = isset($this->findFamily) ? ($this->findFamily)($entry->lowid) : [];
		$rows = ItemFamily::cover($entry, $family, $ref->lowestQl(), $ref->highestQl()) ?? [$entry];
		if ($qlMissing) {
			return B::text(ItemFamily::at($rows, $ref->highestQl())->itemLink($ref->highestQl()), ' ', B::red('(QL ???)'));
		}
		if (isset($ql)) {
			$ql = max($ref->lowestQl(), min($ref->highestQl(), $ql));
			$plus = $minimum ? '+' : '';
			$spansQls = $ref->lowId !== $ref->highId || count($rows) > 1;
			return B::text(ItemFamily::at($rows, $ql)->itemLink($ql), ($showQl && $spansQls) ? " (QL {$ql}{$plus})" : null);
		}
		$range = match (true) {
			isset($limits) => " (QL {$limits})",
			$ref->ql === null => ' (QL ' . (self::limits($ref->lowestQl(), $ref->highestQl(), $this->topQl($ref)) ?? '') . ')',
			default => null,
		};
		if (!$overview) {
			return B::text(ItemFamily::at($rows, $ref->lowestQl())->itemLink($ref->lowestQl()), $range);
		}
		if (count($rows) > 1) {
			return $this->familyLinks($entry, $rows, $ref, $range);
		}
		return B::text($entry->itemLink($ref->highestQl()), $range);
	}

	/** The highest QL an item exists in, over its whole family */
	private function topQl(ItemRef $ref): int {
		$entry = ($this->findItem)($ref->lowId, $ref->highId);
		if ($entry === null) {
			return $ref->highestQl();
		}
		$family = isset($this->findFamily) ? ($this->findFamily)($entry->lowid) : [];
		return max([$entry->highql, ...array_map(static fn (AODBEntry $row): int => $row->highql, $family)]);
	}

	/**
	 * An item whose QL range spans several items of its family: its name and QL range,
	 * then a link to the lowest and highest QL of each of them, "Pistol (QL 100-300) [100] [199] [200] [299] [300]"
	 *
	 * @param non-empty-list<AODBEntry> $rows
	 */
	private function familyLinks(AODBEntry $entry, array $rows, ItemRef $ref, ?string $range): InlineContent {
		$parts = [$entry->name, $range];
		foreach (ItemFamily::linkQls($rows, $ref->lowestQl(), $ref->highestQl()) as $ql) {
			$parts[] = ' [';
			$parts[] = ItemFamily::at($rows, $ql)->itemLink($ql, (string)$ql);
			$parts[] = ']';
		}
		return B::text(...$parts);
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
