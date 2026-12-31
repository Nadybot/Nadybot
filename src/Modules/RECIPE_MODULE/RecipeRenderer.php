<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\{LiBuilder, SectionBuilder, WindowBuilder};
use AO\Markup\Node\ItemShow;
use ArrayObject;
use Closure;
use Nadybot\Core\Markup\Widgets\Warning;
use Nadybot\Core\Types\ItemFlag;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Display\{ItemDisplay, MarkStyle, RecipeDisplay, SkillsDisplay, StepLayout, StepRepeat};
use Nadybot\Modules\RECIPE_MODULE\Format\{
	ItemFamily,
	ItemRef,
	ItemSource,
	Location,
	MetaRecipeDefinition,
	NeededItem,
	NeededItems,
	NpcRef,
	QlRanges,
	QlResolver,
	QlRule,
	RecipeCompleteness,
	RecipeDefinition,
	ResolvedQls,
	Side,
	SkillRequirement,
	SourceType,
	Step,
	StepResult,
	Way,
	WorldObjectRef,
};

/**
 * Shows a recipe in the JSON format as the rules of docs/RecipeDisplay.md say
 *
 * The rule IDs in the comments (W1, B2.3, F12.4) point to that document. Every
 * format of it is one method here.
 */
final class RecipeRenderer {
	/** The recipe being rendered, set by render() on a copy of the renderer */
	private RecipeDefinition $recipe;

	/** The ID of the recipe being rendered */
	private int $id = 0;

	/** The QLs for the given QL, null without a given QL */
	private ?ResolvedQls $given = null;

	/** The known QLs: those of the given QL, or without one the fixed QLs of the items */
	private ResolvedQls $known;

	/** What the recipe leaves open, null unless the check is on */
	private ?RecipeCompleteness $open = null;

	/** How items are shown where the renderer is: in the Steps or in the Ingredients (F21.4) */
	private ItemDisplay $items = ItemDisplay::TextOnly;

	/**
	 * Where F4.13 collects the icons of a cell of the table, instead of putting them
	 * above the links; null outside such a table
	 *
	 * @var ?ArrayObject<int,int>
	 */
	private ?ArrayObject $icons = null;

	/**
	 * @param Closure(string):Document       $parseNotes  Parses AoXML notes
	 * @param Closure(string):?InlineContent $parseInline Parses AoXML that stays on one line
	 * @param bool                           $check       Flag what a recipe leaves open: unknown QLs, skills and skill values
	 * @param RecipeDisplay                  $display     How the player who asked wants recipes to be shown (P1)
	 */
	public function __construct(
		private RecipeLookup $lookup,
		private Closure $parseNotes,
		private Closure $parseInline,
		private bool $check=false,
		private RecipeDisplay $display=new RecipeDisplay(),
	) {
	}

	/**
	 * The window of a recipe, or the answer that the given QL does not exist (W5)
	 *
	 * @param ?ResolvedQls $qls    The QLs of the items for the given QL of the result, see QlResolver
	 * @param bool         $header Whether the window has the Header (B1); not for a recipe a command builds itself (B1.6)
	 */
	public function render(int $id, RecipeDefinition $recipe, ?Recipe $parent=null, ?ResolvedQls $qls=null, bool $header=true, ?InlineContent $results=null): Content {
		$r = $this->for($id, $recipe, $qls);
		$outside = isset($qls) ? $recipe->resultNotIn($qls->ql) : null;
		if (isset($outside)) {
			return $r->notInRange($outside);
		}
		$window = $r->window($parent, $header);
		return isset($results) ? B::document($window->link(), $results) : $window->asDocument();
	}

	/**
	 * The window of a recipe without a given QL (W1-W4), for a message that has its link (S5)
	 *
	 * @param bool $header Whether the window has the Header (B1); not for a recipe a command builds itself (B1.6)
	 */
	public function renderWindow(int $id, RecipeDefinition $recipe, ?Recipe $parent=null, bool $header=true): WindowBuilder {
		return $this->for($id, $recipe, null)->window($parent, $header);
	}

	/**
	 * A meta recipe: its notes and the recipes that are part of it (M1-M7)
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
				$part->meta ? ' (several recipes)' : null,
				isset($incomplete[$part->id]) ? self::incomplete() : null,
			));
		}
		$window = B::window($meta->name)->add(self::header($id, $meta->author, $parent));
		if (count($parts) || !count($meta->items)) {
			$window->add(B::section('Choose a recipe')->add(count($parts) ? $list : B::p('There are no recipes for this yet.')));
		}
		if (isset($meta->notes)) {
			$window->add(B::section('Notes')->add(($this->parseNotes)($meta->notes)));
		}
		return $window;
	}

	/**
	 * The steps of a recipe without the window around them, for a command that
	 * lays them out itself (G3): for each step its warnings with a given QL
	 * (F3), then its ways (F1)
	 *
	 * @param ?ResolvedQls      $qls   The QLs of the items for the given QL of the result, see QlResolver
	 * @param array<int,string> $after Text after the COMBINE of the ways of a step, by index of the step (G3.9)
	 *
	 * @return list<list<Content>> The blocks of each step
	 */
	public function renderSteps(RecipeDefinition $recipe, ?ResolvedQls $qls, array $after=[]): array {
		$r = $this->for(0, $recipe, $qls)->showing($this->display->steps);
		$steps = [];
		foreach ($recipe->steps as $i => $step) {
			$blocks = $r->stepBlocks($step, $after[$i] ?? null);
			$steps[] = ($step->times > 1) ? [$r->repeat($step, ...$blocks)] : $blocks;
		}
		return $steps;
	}

	/** W6: the footer that points to !recipecfg */
	public static function footer(): Content {
		return B::footer('Use ', B::cmd('recipecfg'), ' to tailor the display of recipes to your needs.');
	}

	/** S6 RESULT-LINKS: " [result]" per result of the recipe in the game, at its highest QL */
	public function resultLinks(RecipeDefinition $recipe, ?int $ql=null): ?InlineContent {
		$results = [];
		foreach ($recipe->itemRoles() as $alias => $role) {
			$ref = $recipe->items[$alias];
			if ($role === RecipeItemRole::Result && ($ref instanceof ItemRef)) {
				$results[] = $ref;
			}
		}
		$links = [];
		foreach ($results as $i => $ref) {
			$entry = $this->lookup->item($ref->lowId, $ref->highId);
			if ($entry === null) {
				continue;
			}
			$linkQl = (isset($ql) && $ref->existsIn($ql)) ? $ql : $ref->highestQl();
			$label = (count($results) > 1) ? 'result ' . ($i + 1) : 'result';
			$links[] = B::text(' [', ItemFamily::at($this->rows($ref, $entry), $linkQl)->itemLink($linkQl, $label), ']');
		}
		return count($links) ? B::text(...$links) : null;
	}

	/** " (incomplete)" after a link to a recipe that leaves something open (M6) */
	public static function incomplete(): InlineContent {
		return B::text(' (', B::red('incomplete'), ')');
	}

	/**
	 * A copy of the renderer for one recipe and the given QL, if any; without
	 * one, the QL of final results that have one single QL is the given QL
	 */
	private function for(int $id, RecipeDefinition $recipe, ?ResolvedQls $qls): self {
		$single = $recipe->singleResultQl();
		if (!isset($qls) && isset($single)) {
			$qls = QlResolver::resolve($recipe, $single);
		}
		// F11.3: without a given QL, results get the QL range of the side they are made in the QL of
		if (!isset($qls)) {
			$recipe = QlRanges::narrow($recipe);
		}
		$r = clone $this;
		$r->recipe = $recipe;
		$r->id = $id;
		$r->given = $qls;
		$r->known = $qls ?? self::fixedQls($recipe);
		$r->open = $this->check ? RecipeCompleteness::of($recipe) : null;
		return $r;
	}

	/** A copy of the renderer that shows items as $items (F21.4) */
	private function showing(ItemDisplay $items): self {
		$r = clone $this;
		$r->items = $items;
		return $r;
	}

	// ------------------------------------------------------------------
	// 1 Window and 2 Blocks
	// ------------------------------------------------------------------

	/** W1-W4 */
	private function window(?Recipe $parent, bool $header=true): WindowBuilder {
		$needed = NeededItems::of($this->recipe);
		$title = (isset($this->given) && $this->recipe->singleResultQl() === null)
			? "Recipe for {$this->recipe->name} (QL {$this->given->ql})"
			: "Recipe for {$this->recipe->name}";
		$window = B::window($title);
		if ($header) {
			$window->add(self::header($this->id, $this->recipe->author, $parent));
		}
		$ingredients = $this->showing($this->display->ingredients);
		$window->add($ingredients->ingredients($needed));
		if (count($needed->world)) {
			$window->add($ingredients->alsoNeeded($needed->world));
		}
		$steps = $this->showing($this->display->steps);
		foreach ($this->recipe->steps as $i => $step) {
			$window->add(B::pagebreak(), $steps->step($i + 1, $step));
		}
		if (isset($this->recipe->notes)) {
			$window->add(B::pagebreak(), B::section('Notes')->add(($this->parseNotes)($this->recipe->notes)));
		}
		$window->add(self::footer());
		return $window;
	}

	/** W5: "{result} only exists in QL {range}." */
	private function notInRange(ItemRef $ref): Content {
		return B::document(B::p($this->link($ref, $ref->lowestQl()), " only exists in QL {$ref->qlRange()}."));
	}

	/** B1 */
	private static function header(int $id, ?string $author, ?Recipe $parent): Content {
		return B::dl()
			->addField('Recipe Id', (string)$id)
			->addField('Author', $author ?? 'Unknown')
			->addField('Part of', isset($parent) ? B::cmd("recipe {$parent->id}", $parent->name) : null);
	}

	/** B2 */
	private function ingredients(NeededItems $needed): SectionBuilder {
		$list = B::ul();
		foreach ($needed->required as $item) {
			$list->addItem($this->ingredient($item));
		}
		foreach ($needed->alternatives as $alternative) {
			$list->addItem($this->alternatives($alternative->ways));
		}
		return B::section('Ingredients')->add($list);
	}

	/**
	 * B3
	 *
	 * @param list<NeededItem> $world
	 */
	private function alsoNeeded(array $world): SectionBuilder {
		$list = B::ul();
		foreach ($world as $needed) {
			$list->add($this->worldItem($needed->item));
		}
		return B::section('You also need')->add($list);
	}

	/** B4: the section of a step, in a REPEAT (F2) if the step is done more than once */
	private function step(int $number, Step $step): Content {
		$section = B::section("Step {$number}")->add(...$this->stepBlocks($step));
		return ($step->times > 1) ? $this->repeat($step, $section) : $section;
	}

	/**
	 * B4.2-B4.6: the content of a step
	 *
	 * @param ?string $after Text after the COMBINE of each way
	 *
	 * @return list<Content>
	 */
	private function stepBlocks(Step $step, ?string $after=null): array {
		$blocks = [];
		if (isset($this->given)) {
			foreach ($this->warnings($step->ways, $this->given) as $warning) {
				$blocks[] = B::p($warning);
			}
		}
		foreach ($step->ways as $i => $way) {
			if ($i > 0) {
				$blocks[] = B::p(B::strong('OR'));
			}
			array_push($blocks, ...$this->way($way, $step->results, $after));
		}
		if (isset($step->notes)) {
			$blocks[] = ($this->parseNotes)($step->notes);
		}
		return $blocks;
	}

	// ------------------------------------------------------------------
	// 3 Formats: block formats
	// ------------------------------------------------------------------

	/**
	 * F1 WAY: the combine, the limit lines, the skills, then the notes
	 *
	 * @param non-empty-list<StepResult> $results
	 * @param ?string                    $after   Text after the COMBINE
	 *
	 * @return list<Content>
	 */
	private function way(Way $way, array $results, ?string $after=null): array {
		[$line, $list] = $this->skills($way);
		$blocks = [];
		if ($this->display->layout === StepLayout::Vertical) {
			// F4.7-F4.12, F1.7: one line per use and result, the limits after the uses
			$oneLine = $this->display->skills === SkillsDisplay::OneLine;
			$lines = $this->verticalCombine($way, $results, $after, $oneLine ? $line : null);
			if (!$oneLine && isset($line)) {
				$lines[] = $line;
			}
		} else {
			$lines = [];
			if ($this->items === ItemDisplay::IconAbove) {
				// F1.8 F4.13: the combine is a table with the icons above the items
				$blocks[] = $this->combineTable($way, $results, $after);
			} else {
				$lines[] = B::text($this->combine($way, $results), $after);
			}
			foreach ([Side::Source, Side::Target] as $side) {
				$limits = $this->display->limits ? $this->limitLineText($way, $side) : null;
				if (isset($limits)) {
					$lines[] = $this->limitLine($way, $side, $limits);
				}
			}
			if (isset($line)) {
				$lines[] = $line;
			}
		}
		if (count($lines)) {
			$blocks[] = B::p(B::join($lines, B::br()));
		}
		if (isset($list)) {
			$blocks[] = B::indent($list);
		}
		if (isset($way->notes)) {
			$blocks[] = ($this->parseNotes)($way->notes);
		}
		return $blocks;
	}

	/** F2 REPEAT: $content in a step-repeat with the name of the item that is new each time */
	private function repeat(Step $step, Content ...$content): Content {
		$names = [];
		foreach ($step->ways as $way) {
			$use = $way->use($step->repeats);
			$ref = isset($use) ? $this->recipe->items[$use->item] : null;
			if ($ref instanceof ItemRef) {
				$entry = $this->lookup->item($ref->lowId, $ref->highId);
				$names[] = isset($entry) ? ($this->lookup->groupName($entry->lowid) ?? $entry->name) : "Item {$ref->lowId}";
			}
		}
		return StepRepeat::of($step->times, implode(' or ', array_values(array_unique($names))), ...$content);
	}

	/**
	 * F3 WARNING: QLs that cannot be computed, and items needed in a QL they do not exist in
	 *
	 * @param list<Way> $ways
	 *
	 * @return list<InlineContent>
	 */
	private function warnings(array $ways, ResolvedQls $qls): array {
		$warnings = [];
		$missing = false;
		foreach ($ways as $way) {
			foreach (self::sidesWithRules($way) as $side) {
				$missing = $missing || ($qls->side($way, $side) === null);
			}
			foreach (array_filter([$way->source, $way->target]) as $use) {
				$ref = $this->recipe->items[$use->item];
				$ql = $qls->of($use->item);
				if (!($ref instanceof ItemRef) || !isset($ql) || ($ql >= $ref->lowestQl() && $ql <= $ref->highestQl())) {
					continue;
				}
				$warnings[$use->item] = Warning::of(
					$this->link($ref, $ref->lowestQl()),
					" is needed in QL {$ql}, but only exists in QL {$ref->lowestQl()}-{$ref->highestQl()}.",
				);
			}
		}
		if ($missing) {
			array_unshift($warnings, Warning::of('Cannot compute the required QLs of this step due to missing dependencies.'));
		}
		return array_values($warnings);
	}

	// ------------------------------------------------------------------
	// 3 Formats: line formats
	// ------------------------------------------------------------------

	/**
	 * F4 COMBINE: source + target = results, or Use (right-click) source = results
	 *
	 * @param non-empty-list<StepResult> $results
	 */
	private function combine(Way $way, array $results): InlineContent {
		$made = B::join(array_map(fn (StepResult $result): InlineContent => $this->result($way, $result), $results), B::strong(' + '));
		if (!isset($way->target)) {
			return B::text('Use (right-click) ', $this->use($way, Side::Source), B::strong(' = '), $made);
		}
		return B::text($this->use($way, Side::Source), B::strong(' + '), $this->use($way, Side::Target), B::strong(' = '), $made);
	}

	/**
	 * F4.7-F4.12 COMBINE with `recipe-layout` `vertical`: one line per use and result
	 *
	 * @param non-empty-list<StepResult> $results
	 * @param ?string                    $after   Text after the last result
	 * @param ?InlineContent             $skills  The skills on one line, after the last result (F4.12)
	 *
	 * @return non-empty-list<InlineContent>
	 */
	private function verticalCombine(Way $way, array $results, ?string $after, ?InlineContent $skills): array {
		$source = B::text($this->use($way, Side::Source), $this->limitsAfterUse($way, Side::Source));
		if (!isset($way->target)) {
			$lines = [B::text('Use (right-click) ', $source)];
		} else {
			$lines = [$source, B::strong('+'), B::text($this->use($way, Side::Target), $this->limitsAfterUse($way, Side::Target))];
		}
		$lines[] = B::strong('=');
		foreach ($results as $i => $result) {
			if ($i > 0) {
				$lines[] = B::strong('+');
			}
			$lines[] = $this->result($way, $result);
		}
		$last = array_pop($lines);
		$lines[] = B::text($last, $after, isset($skills) ? B::text(' - ', $skills) : null);
		return $lines;
	}

	/** F4.10: " <i>(QL {limits})</i>" after a use whose side would have a LIMIT-LINE */
	private function limitsAfterUse(Way $way, Side $side): ?InlineContent {
		$limits = $this->display->limits ? $this->limitLineText($way, $side) : null;
		return isset($limits) ? B::text(' ', B::i("(QL {$limits})")) : null;
	}

	/**
	 * F4.13 COMBINE as a table: the icons in the first row, above the items in the second
	 *
	 * @param non-empty-list<StepResult> $results
	 * @param ?string                    $after   Text after the last result
	 */
	private function combineTable(Way $way, array $results, ?string $after): Content {
		/** @var list<array{InlineContent,?int}> $cells */
		$cells = [];
		$source = $this->collectingIcons(static fn (self $r): InlineContent => $r->use($way, Side::Source));
		if (!isset($way->target)) {
			$cells[] = [B::text('Use (right-click) ', $source[0]), $source[1]];
		} else {
			$cells[] = $source;
			$cells[] = [B::strong('+'), null];
			$cells[] = $this->collectingIcons(static fn (self $r): InlineContent => $r->use($way, Side::Target));
		}
		$cells[] = [B::strong('='), null];
		foreach ($results as $i => $result) {
			if ($i > 0) {
				$cells[] = [B::strong('+'), null];
			}
			$cells[] = $this->collectingIcons(static fn (self $r): InlineContent => $r->result($way, $result));
		}
		if (isset($after)) {
			$last = array_pop($cells);
			$cells[] = [B::text($last[0], $after), $last[1]];
		}
		$icons = B::tr();
		$items = B::tr();
		foreach ($cells as [$content, $icon]) {
			$icons->add(B::td(isset($icon) ? B::icon($icon) : null));
			$items->add(B::td($content));
		}
		return B::table()->add($icons, $items);
	}

	/**
	 * Render something with the icons of its items collected instead of shown (F4.13)
	 *
	 * @param Closure(self):InlineContent $render
	 *
	 * @return array{InlineContent,?int} What was rendered, and the icon of its first item
	 */
	private function collectingIcons(Closure $render): array {
		$r = clone $this;

		/** @var ArrayObject<int,int> */
		$icons = new ArrayObject();
		$r->icons = $icons;
		$content = $render($r);
		return [$content, $icons[0] ?? null];
	}

	/**
	 * F5 ALTERNATIVES: what each way needs on top of the required items, joined with OR
	 *
	 * @param list<list<NeededItem>> $ways
	 */
	private function alternatives(array $ways): InlineContent {
		$entries = [];
		foreach ($ways as $items) {
			if (count($items)) {
				$entries[] = B::join(array_map($this->ingredient(...), $items), ' and ');
			}
		}
		return B::join($entries, B::text(B::br(), B::strong('OR'), ' '));
	}

	/** F6 INGREDIENT: "{amount}× {item} (not used up) - {sources}" */
	private function ingredient(NeededItem $needed): InlineContent {
		$ref = $needed->item;
		if (!($ref instanceof ItemRef)) {
			return $this->place($ref);
		}
		if ($this->lookup->item($ref->lowId, $ref->highId) === null) {
			return B::text("{$needed->amount}× ", self::notInGame($ref));
		}
		$ql = $this->given?->of($needed->alias);
		$minimum = $this->given?->isMinimum($needed->alias) ?? false;
		$any = $this->given?->isAny($needed->alias) ?? false;
		$item = match (true) {
			isset($ql) => $this->itemAtQl($ref, $ql, $minimum, $any),
			$this->onlyAnyQl($needed->alias) => $this->itemAtQl($ref, $ref->lowestQl(), true, true),
			$this->open?->itemQlMissing($needed->alias) ?? false => $this->unknownQl($ref),
			default => $this->overviewItem($ref, ...$this->sharedLimits($needed->alias)),
		};
		$sources = $this->sources($ref);
		return B::text(
			"{$needed->amount}× ",
			$this->mark($item, $needed->consumed),
			isset($sources) ? B::text(' - ', $sources) : null,
		);
	}

	/** F6.8: an ingredient with the mark of the style for used up or not */
	private function mark(InlineContent $item, bool $consumed): InlineContent {
		$symbol = $consumed ? B::red(B::emoji('✗', '×')) : B::green(B::emoji('✓', '√'));
		return match ($this->display->style($consumed)) {
			MarkStyle::None => $item,
			MarkStyle::SuffixText => B::text($item, $consumed ? ' (used up)' : ' (not used up)'),
			MarkStyle::Parentheses => B::text('(', $item, ')'),
			MarkStyle::PrefixSymbol => B::text($symbol, ' ', $item),
			MarkStyle::SuffixSymbol => B::text($item, ' ', $symbol),
		};
	}

	/** F7 WORLD-ITEM: the object or NPC, then its notes */
	private function worldItem(ItemRef|WorldObjectRef|NpcRef $ref): LiBuilder {
		assert(!($ref instanceof ItemRef));
		$li = B::li()->add(B::p($this->place($ref)));
		if (isset($ref->notes)) {
			$li->add(($this->parseNotes)($ref->notes));
		}
		return $li;
	}

	/** F8 LIMIT-LINE: "<i>Source: QL {limits}</i>" */
	private function limitLine(Way $way, Side $side, string $limits): InlineContent {
		$name = match (true) {
			$way->isUse() => 'Used item',
			$side === Side::Source => 'Source',
			default => 'Target',
		};
		return B::i("{$name}: QL {$limits}");
	}

	/**
	 * F9 SKILLS: the line in the paragraph of the way, and the <dl> after it for several skills
	 *
	 * @return array{?InlineContent,?Content}
	 */
	private function skills(Way $way): array {
		if (!isset($way->skills)) {
			return [isset($this->open) ? B::text('Skills: ', self::unknown()) : null, null];
		}
		if (!count($way->skills)) {
			return [B::text('Skills: none'), null];
		}
		if ($this->display->skills === SkillsDisplay::OneLine) {
			// F9.6: abbreviations on one line, without the notes of the rules
			$skills = [];
			foreach ($way->skills as $req) {
				$value = $this->skillValue($req, $way);
				$skills[] = B::text($req->skill->abbreviation(), ' ', is_string($value) ? B::strong($value) : $value);
			}
			return [B::text((count($skills) === 1) ? 'Skill: ' : 'Skills: ', B::join($skills, ' | ')), null];
		}
		if (count($way->skills) === 1) {
			$req = $way->skills[0];
			$value = $this->skillValue($req, $way);
			$note = $this->skillNote($req, $way);
			return [B::text(
				'Skill: ',
				$req->skill->fullName(),
				' ',
				is_string($value) ? B::strong($value) : $value,
				isset($note) ? B::text(' ', B::i($note)) : null,
			), null];
		}
		$list = B::dl()->withoutColon();
		foreach ($way->skills as $req) {
			$list->addField($req->skill->fullName(), B::dd($this->skillValue($req, $way), note: $this->skillNote($req, $way)));
		}
		return [B::text('Skills:'), $list];
	}

	// ------------------------------------------------------------------
	// 3 Formats: inline formats
	// ------------------------------------------------------------------

	/** F10 USE: a source or target with its QL limits if they are numbers */
	private function use(Way $way, Side $side): InlineContent {
		$use = $way->use($side);
		assert(isset($use));
		$ref = $this->recipe->items[$use->item];
		if (!($ref instanceof ItemRef)) {
			return $this->place($ref);
		}
		if ($this->lookup->item($ref->lowId, $ref->highId) === null) {
			return self::notInGame($ref);
		}
		if ($this->open?->qlMissing($use) ?? false) {
			return $this->unknownQl($ref);
		}
		if ($use->anyQl && !isset($this->given)) {
			return $this->itemAtQl($ref, $ref->lowestQl(), true, true);
		}
		$limits = $this->limits($way, $side);
		if (isset($limits) && !$limits->relative) {
			$ql = $this->known->of($use->item) ?? $limits->min ?? $limits->max ?? $ref->lowestQl();
			return B::text($this->link($ref, $ql), " @ QL {$limits->text}");
		}
		$ql = $this->given?->of($use->item);
		$minimum = $this->given?->isMinimum($use->item) ?? false;
		$any = $this->given?->isAny($use->item) ?? false;
		if (isset($ql)) {
			return $this->itemAtQl($ref, $ql, $minimum, $any);
		}
		if (isset($limits)) {
			return $this->link($ref, $ref->lowestQl());
		}
		return $this->item($ref);
	}

	/** F11 RESULT, followed by NODROP or YESDROP when the combine changes it (F4.4-F4.6) */
	private function result(Way $way, StepResult $result): InlineContent {
		if (!isset($result->item)) {
			assert(isset($result->text));
			$ql = isset($result->ql) ? $this->known->side($way, $result->ql->sameAs) : null;
			return B::text(
				$this->inline($result->text),
				$this->bumpInfo($way, $result),
				isset($ql) ? " @ QL {$ql}" : null,
			);
		}
		$ref = $this->recipe->items[$result->item];
		assert($ref instanceof ItemRef);
		if ($this->lookup->item($ref->lowId, $ref->highId) === null) {
			return self::notInGame($ref);
		}
		$ql = $this->given?->of($result->item);
		$minimum = $this->given?->isMinimum($result->item) ?? false;
		$any = $this->given?->isAny($result->item) ?? false;
		$final = ($this->recipe->itemRoles()[$result->item] ?? null) === RecipeItemRole::Result;
		$item = match (true) {
			isset($ql) => $this->itemAtQl($ref, $ql, $minimum, $any),
			$final => $this->overviewItem($ref),
			default => $this->item($ref),
		};
		$nodrop = $this->isNodrop($ref, $ql ?? $ref->lowestQl());
		$source = $this->useIsNodrop($way, Side::Source);
		$target = $this->useIsNodrop($way, Side::Target);
		return B::text(
			$item,
			$this->bumpInfo($way, $result),
			match (true) {
				$nodrop && !$source && !($target ?? false) => B::text(' ', B::red('NODROP')),
				!$nodrop && ($target ?? false) => B::text(' ', B::green('YESDROP')),
				default => null,
			},
		);
	}

	/**
	 * F11.4 BUMP: what the recipe's `result.ql.bump` says, shown after a result
	 * whose QL can bump above the one its combine gives
	 *
	 * The bump itself depends on the player's skill, which the bot does not know,
	 * so it shows the caps of the bump: how high the result can go, and how fast
	 * it climbs. The ceiling takes the pair of IDs of the result into account —
	 * a result cannot leave the QL range of the low and high ID the combine gives,
	 * however far the skill and `maxBump` let it climb. Nothing is shown when
	 * neither a cap nor a rate is known, or the base QL is not.
	 */
	private function bumpInfo(Way $way, StepResult $result): ?InlineContent {
		$ql = $result->ql;
		if (!isset($ql->bump)) {
			return null;
		}
		$bump = $ql->bump;
		$parts = [];
		$base = $this->known->side($way, $ql->sameAs);
		if (isset($base)) {
			$idMax = null;
			if (isset($result->item)) {
				$ref = $this->recipe->items[$result->item];
				if ($ref instanceof ItemRef) {
					$idMax = $this->lookup->item($ref->lowId, $ref->highId)?->highql;
				}
			}
			$ceiling = $bump->ceiling($base, $idMax);
			if (isset($ceiling)) {
				$parts[] = "up to QL {$ceiling}";
			}
		}
		if (isset($bump->every, $bump->addQl)) {
			$parts[] = "+{$bump->addQl} QL per {$bump->every} {$bump->skill->fullName()}";
		}
		if (count($parts) === 0) {
			return null;
		}
		return B::text(' (bump: ', implode(', ', $parts), ')');
	}

	/**
	 * F12 OVERVIEW-ITEM: an item with all the QLs it may have
	 *
	 * @param ?string $limits Shared limits that replace the QL range (F6.3), with their lowest and highest QL
	 */
	private function overviewItem(ItemRef $ref, ?string $limits=null, ?int $min=null, ?int $max=null): InlineContent {
		$low = $min ?? $ref->lowestQl();
		$high = $max ?? $ref->highestQl();
		$range = match (true) {
			isset($limits) => " @ QL {$limits}",
			isset($ref->ql) => null,
			default => $this->qlRange($ref),
		};
		$entry = $this->lookup->item($ref->lowId, $ref->highId);
		assert(isset($entry));
		$rows = $this->rows($ref, $entry);
		if (count($rows) < 2) {
			return B::text($this->link($ref, $low), $range);
		}
		$parts = [$this->link($ref, $low, $this->lookup->groupName($entry->lowid) ?? $entry->name), $range];
		foreach (ItemFamily::linkQls($rows, $low, $high) as $ql) {
			$parts[] = ' [';
			$parts[] = $this->link($ref, $ql, (string)$ql, plain: true);
			$parts[] = ']';
		}
		return B::text(...$parts);
	}

	/** F13 ITEM: linked in its lowest QL, with its QL range */
	private function item(ItemRef $ref): InlineContent {
		return B::text(
			$this->link($ref, $ref->lowestQl()),
			isset($ref->ql) ? null : $this->qlRange($ref),
		);
	}

	/** F12.2 F13.2: " @ QL {min}-{max}", or " @ QL {min}+" up to the top QL of the item */
	private function qlRange(ItemRef $ref): string {
		return ' @ QL ' . (self::limitsText($ref->lowestQl(), $ref->highestQl(), $this->topQl($ref)) ?? '');
	}

	/**
	 * F14 ITEM-AT-QL: linked in its known QL, followed by it
	 *
	 * @param bool $minimum Whether the QL is only the lowest that is enough
	 */
	private function itemAtQl(ItemRef $ref, int $ql, bool $minimum, bool $any=false): InlineContent {
		$entry = $this->lookup->item($ref->lowId, $ref->highId);
		$single = isset($entry) && $ref->lowId === $ref->highId && count($this->rows($ref, $entry)) === 1;
		return B::text(
			$this->link($ref, max($ref->lowestQl(), min($ref->highestQl(), $ql))),
			match (true) {
				$single => null,
				$any => ' @ any QL',
				default => ' @ QL ' . $ql . ($minimum ? '+' : ''),
			},
		);
	}

	/** F15 UNKNOWN-QL: linked in its highest QL, "@ QL ???" */
	private function unknownQl(ItemRef $ref): InlineContent {
		return B::text($this->link($ref, $ref->highestQl()), ' @ QL ', self::unknown());
	}

	/**
	 * F16 LIMITS of a side of a way, null if it has none
	 *
	 * A relative limit is computed if the QL of the side it refers to is known.
	 */
	private function limits(Way $way, Side $side): ?UseLimits {
		$use = $way->use($side);
		if (!isset($use) || (!isset($use->minQl) && !isset($use->maxQl))) {
			return null;
		}
		$min = isset($use->minQl) ? $this->limit($use->minQl, $way, atLeast: true) : null;
		$max = isset($use->maxQl) ? $this->limit($use->maxQl, $way, atLeast: false) : null;
		$ref = $this->recipe->items[$use->item];
		$top = ($ref instanceof ItemRef) ? $this->topQl($ref) : null;
		// F16.1: a computed limit is cut to the QL range of the item
		if (is_int($min) && ($ref instanceof ItemRef) && ($use->minQl instanceof QlRule)) {
			$min = max($min, $ref->lowestQl());
		}
		if (is_int($max) && isset($top) && $max >= $top) {
			$max = null;
		}
		$text = self::limitsText($min, $max);
		if (!isset($text)) {
			return null;
		}
		return new UseLimits(
			text: $text,
			relative: is_string($min) || is_string($max),
			min: is_int($min) ? $min : null,
			max: is_int($max) ? $max : null,
		);
	}

	/** One QL limit: a number, the computed rule, or the rule as text (F16.1, F16.5) */
	private function limit(int|QlRule $ql, Way $way, bool $atLeast): int|string {
		if (is_int($ql)) {
			return $ql;
		}
		$of = $this->known->side($way, $ql->of);
		if (isset($of)) {
			return $atLeast ? QlResolver::minQl($ql->factor * $of) : QlResolver::atMost($ql->factor * $of);
		}
		// F16.7: the lowest QL that is enough for the lowest QL of the side, the highest for its highest
		$range = $this->rangeOf($way, $ql->of);
		if (isset($range)) {
			return $atLeast ? QlResolver::minQl($ql->factor * $range[0]) : QlResolver::atMost($ql->factor * $range[1]);
		}
		return self::percentRule($ql->factor, "the QL of the {$ql->of->value}");
	}

	/**
	 * F16.3 F16.4: "20-50", "20+", "up to 50", "at least {rule}, up to 50"
	 *
	 * @param ?int $top The top QL of the item: a highest QL that reaches it is left out (F16.2)
	 */
	private static function limitsText(null|int|string $min, null|int|string $max, ?int $top=null): ?string {
		if (is_int($max) && isset($top) && $max >= $top) {
			$max = null;
		}
		if (is_int($min) && is_int($max)) {
			return "{$min}-{$max}";
		}
		if (is_int($min) && !isset($max)) {
			return "{$min}+";
		}
		if (is_int($min)) {
			return "{$min}+, up to {$max}";
		}
		$parts = [];
		if (isset($min)) {
			$parts[] = "at least {$min}";
		}
		if (isset($max)) {
			$parts[] = "up to {$max}";
		}
		return count($parts) ? implode(', ', $parts) : null;
	}

	/** F16.5: "{percent}% of {what}", or {what} for the factor 1 */
	private static function percentRule(float $factor, string $what): string {
		if ($factor === 1.0) {
			return $what;
		}
		$percent = rtrim(rtrim(number_format($factor * 100, 2, '.', ''), '0'), '.');
		return "{$percent}% of {$what}";
	}

	/** F17.4: "{factor} × {what}", or {what} for the factor 1 */
	private static function rule(float $factor, string $what): string {
		return ($factor === 1.0) ? $what : "{$factor} × {$what}";
	}

	/** F17 SKILL: the value of a skill, a number or a rule as text, or ??? */
	private function skillValue(SkillRequirement $req, Way $way): string|InlineContent {
		if (isset($req->value)) {
			return (string)$req->value;
		}
		if (!isset($req->factor, $req->of)) {
			return self::unknown();
		}
		$of = $this->known->side($way, $req->of);
		if (isset($of)) {
			return (string)QlResolver::atLeast($req->factor * $of);
		}
		// F17.7: the values for the lowest and the highest QL of the side
		$range = $this->rangeOf($way, $req->of);
		if (isset($range)) {
			$low = QlResolver::atLeast($req->factor * $range[0]);
			$high = QlResolver::atLeast($req->factor * $range[1]);
			return ($low === $high) ? (string)$low : "{$low}-{$high}";
		}
		return self::rule($req->factor, self::sideQl($way, $req->of));
	}

	/** F17.4: "the QL of the {source|target}", or "the QL of the used item" in a way without a target */
	private static function sideQl(Way $way, Side $side): string {
		return $way->isUse() ? 'the QL of the used item' : "the QL of the {$side->value}";
	}

	/** F17.6 F17.7: "({factor} × the QL of the {side})" for a value computed from a QL that is only the lowest that is enough, or from a QL range */
	private function skillNote(SkillRequirement $req, Way $way): ?string {
		if (!isset($req->factor, $req->of) || !$this->isLooseSide($way, $req->of)) {
			return null;
		}
		return '(' . self::rule($req->factor, self::sideQl($way, $req->of)) . ')';
	}

	/** Whether the known QL of a side of the way is only the lowest that is enough */
	private function isMinimumSide(Way $way, Side $side): bool {
		$use = $way->use($side);
		return isset($use) && ($this->given?->isMinimum($use->item) ?? false);
	}

	/**
	 * Whether what is computed from the QL of a side is not the exact requirement: the
	 * QL is only the lowest that is enough (F17.6), or a QL range (F16.7, F17.7)
	 */
	private function isLooseSide(Way $way, Side $side): bool {
		return $this->isMinimumSide($way, $side)
			|| ($this->known->side($way, $side) === null && $this->rangeOf($way, $side) !== null);
	}

	/**
	 * F16.7 F17.7: without a given QL, the QL range of a side: the QL range of its item
	 * (F11.3 included), cut to its limits that are numbers
	 *
	 * @return ?array{int,int}
	 */
	private function rangeOf(Way $way, Side $side): ?array {
		if (isset($this->given)) {
			return null;
		}
		$use = $way->use($side);
		$ref = isset($use) ? $this->recipe->items[$use->item] : null;
		if (!isset($use) || !($ref instanceof ItemRef)) {
			return null;
		}
		$low = is_int($use->minQl) ? max($ref->lowestQl(), $use->minQl) : $ref->lowestQl();
		$high = is_int($use->maxQl) ? min($ref->highestQl(), $use->maxQl) : $ref->highestQl();
		return ($low <= $high) ? [$low, $high] : null;
	}

	/** F1.3: the limits of a side for its LIMIT-LINE, null if it has none */
	private function limitLineText(Way $way, Side $side): ?string {
		$limits = $this->limits($way, $side);
		return match (true) {
			!isset($limits) => null,
			$limits->relative => $limits->text,
			$this->limitsFromLooseSide($way, $side) => $this->ruleLimits($way, $side),
			default => null,
		};
	}

	/** F1.3: whether a limit of the side is computed from a QL that is only the lowest that is enough, or from a QL range */
	private function limitsFromLooseSide(Way $way, Side $side): bool {
		$use = $way->use($side);
		foreach ([$use?->minQl, $use?->maxQl] as $ql) {
			if (($ql instanceof QlRule) && $this->isLooseSide($way, $ql->of)) {
				return true;
			}
		}
		return false;
	}

	/** F1.3: the limits of the side with their rules as text (F16.4, F16.5) */
	private function ruleLimits(Way $way, Side $side): string {
		$use = $way->use($side);
		assert(isset($use));
		$text = static fn (null|int|QlRule $ql): null|int|string => ($ql instanceof QlRule)
			? self::percentRule($ql->factor, "the QL of the {$ql->of->value}")
			: $ql;
		return self::limitsText($text($use->minQl), $text($use->maxQl)) ?? '';
	}

	/** F18 SOURCES: the item sources and the other recipes making the item, grouped by type */
	private function sources(ItemRef $ref): ?InlineContent {
		/** @var list<string> $intros the intro of each group */
		$intros = [];

		/** @var list<list<InlineContent>> $groups the sources of each group */
		$groups = [];

		/** @var array<string,int> $index the group of each type, by type */
		$index = [];
		foreach ($this->lookup->sources($ref->lowId)->sources ?? [] as $source) {
			$entry = $this->source($source);
			$type = $source->type->value;
			if ($source->type === SourceType::Other || !isset($index[$type])) {
				$index[$type] = count($groups);
				$intros[] = self::intro($source->type);
				$groups[] = [];
			}
			$groups[$index[$type]][] = $entry;
		}
		$makers = array_values(array_filter($this->lookup->makers($ref->lowId), fn (int $maker): bool => $maker !== $this->id));
		if (count($makers)) {
			$intros[] = 'made with ';
			$groups[] = array_map(static fn (int $maker): InlineContent => B::text('[', B::cmd("recipe {$maker}", "recipe {$maker}"), ']'), $makers);
		}
		if (!count($groups)) {
			return null;
		}
		$texts = [];
		foreach ($groups as $i => $sources) {
			$texts[] = B::text($intros[$i], B::join($sources, ', ', ' or '));
		}
		return B::join($texts, ', ', ', or ');
	}

	/** F18.3 The intro of a group of sources */
	private static function intro(SourceType $type): string {
		return match ($type) {
			SourceType::Shop => 'sold in ',
			SourceType::Vendor => 'sold by ',
			SourceType::Drop => 'drops from ',
			SourceType::Dungeon => 'found in ',
			SourceType::Location => 'found at ',
			SourceType::Quest => 'obtained from ',
			SourceType::Other => '',
		};
	}

	/** F18.3 F18.6-F18.8 One source without its intro */
	private function source(ItemSource $source): InlineContent {
		$range = self::range('QL', $source->minQl, $source->maxQl);
		if ($source->type === SourceType::Other) {
			return B::text($this->inline($source->name), $range);
		}
		return B::text(
			($source->type === SourceType::Quest) ? "{$source->name} quest" : self::placeName($source->name, $source->location),
			($source->type === SourceType::Location) ? null : self::location($source->location),
			$range,
			isset($source->notes) ? B::text(' (', $this->inline($source->notes), ')') : null,
		);
	}

	/** F19 OBJECT and F20 NPC */
	private function place(WorldObjectRef|NpcRef $ref): InlineContent {
		$name = self::placeName($ref->name, $ref->location);
		return B::text(
			is_string($name) ? B::strong($name) : $name,
			($ref instanceof WorldObjectRef)
				? self::range('QL', $ref->minQl, $ref->maxQl)
				: self::range('level', $ref->minLevel, $ref->maxLevel),
			self::location($ref->location),
		);
	}

	/**
	 * F21 Item link: the item in a QL, linked with the id-pair of its family that QL
	 * falls in, with its icon as the display says (F21.4-F21.8)
	 *
	 * @param bool $plain Never with an icon: the links to single QLs of a family (F21.5)
	 */
	private function link(ItemRef $ref, int $ql, ?string $label=null, bool $plain=false): InlineContent {
		$entry = $this->lookup->item($ref->lowId, $ref->highId);
		if ($entry === null) {
			return self::notInGame($ref);
		}
		$row = ItemFamily::at($this->rows($ref, $entry), $ql);
		$icon = $row->icon;
		if ($plain || $icon <= 0 || $this->items === ItemDisplay::TextOnly) {
			return $row->itemLink($ql, $label);
		}
		$name = $label ?? $row->getNameAtQL($ql);
		if ($this->items === ItemDisplay::IconAbove) {
			if (isset($this->icons)) {
				$this->icons->append($icon);
				return $row->itemLink($ql, $label);
			}
			return B::text(B::icon($icon), B::br(), $row->itemLink($ql, $label));
		}
		return B::item(
			$row->lowid,
			$row->highid,
			$ql,
			$name,
			icon: $icon,
			show: ($this->items === ItemDisplay::IconOnly) ? ItemShow::Icon : ItemShow::Both,
		);
	}

	/** F21.3 */
	private static function notInGame(ItemRef $ref): InlineContent {
		return B::text("Item {$ref->lowId} ", B::error('(Item not in game!)'));
	}

	/** F22 LOCATION: " in {playfield}" or " in {text}" */
	private static function location(null|string|Location $location): ?string {
		return match (true) {
			$location === null => null,
			is_string($location) => " in {$location}",
			default => " in {$location->playfield->long()}",
		};
	}

	/** F23 RANGE: " @ QL 100-200", " @ level 50+", " @ QL up to 200" */
	private static function range(string $unit, ?int $min, ?int $max): ?string {
		return match (true) {
			isset($min, $max) => " @ {$unit} {$min}-{$max}",
			isset($min) => " @ {$unit} {$min}+",
			isset($max) => " @ {$unit} up to {$max}",
			default => null,
		};
	}

	/** F24 PLACE-NAME: a waypoint for a complete location, else the plain name */
	private static function placeName(string $name, null|string|Location $location): string|InlineContent {
		if (!($location instanceof Location) || !isset($location->x, $location->y)) {
			return $name;
		}
		return B::waypoint($location->x, $location->y, $location->playfield->value, $name);
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/** "???" for what a recipe leaves open */
	private static function unknown(): InlineContent {
		return B::red('???');
	}

	private function inline(string $aoxml): InlineContent {
		return ($this->parseInline)($aoxml) ?? B::text(strip_tags($aoxml));
	}

	/** The known QLs without a given QL: the items with a fixed QL */
	private static function fixedQls(RecipeDefinition $recipe): ResolvedQls {
		$qls = [];
		foreach ($recipe->items as $alias => $ref) {
			if (($ref instanceof ItemRef) && isset($ref->ql)) {
				$qls[$alias] = $ref->ql;
			}
		}
		return new ResolvedQls(0, $qls);
	}

	/**
	 * The id-pairs the QL range of an item spans
	 *
	 * @return non-empty-list<AODBEntry>
	 */
	private function rows(ItemRef $ref, AODBEntry $entry): array {
		return ItemFamily::cover($entry, $this->lookup->family($entry->lowid), $ref->lowestQl(), $ref->highestQl()) ?? [$entry];
	}

	/** The highest QL an item exists in, over its whole family */
	private function topQl(ItemRef $ref): int {
		$entry = $this->lookup->item($ref->lowId, $ref->highId);
		if ($entry === null) {
			return $ref->highestQl();
		}
		return max([$entry->highql, ...array_map(static fn (AODBEntry $row): int => $row->highql, $this->lookup->family($entry->lowid))]);
	}

	/** F14.2: without a given QL, whether every use of an item is of any QL */
	private function onlyAnyQl(string $alias): bool {
		if (isset($this->given)) {
			return false;
		}
		$found = false;
		foreach ($this->recipe->steps as $step) {
			foreach ($step->ways as $way) {
				foreach ([$way->source, $way->target] as $use) {
					if (!isset($use) || $use->item !== $alias) {
						continue;
					}
					if (!$use->anyQl) {
						return false;
					}
					$found = true;
				}
			}
		}
		return $found;
	}

	/**
	 * F6.3: the limits all uses of an item share, if they are numbers (also computed ones, F16.1, F16.7) and read the same
	 *
	 * @return array{?string,?int,?int} The limits, their lowest and their highest QL
	 */
	private function sharedLimits(string $alias): array {
		$shared = null;
		foreach ($this->recipe->steps as $step) {
			foreach ($step->ways as $way) {
				foreach ([Side::Source, Side::Target] as $side) {
					$use = $way->use($side);
					if (!isset($use) || $use->item !== $alias) {
						continue;
					}
					$limits = $this->limits($way, $side);
					if (!isset($limits) || $limits->relative || (isset($shared) && $shared->text !== $limits->text)) {
						return [null, null, null];
					}
					$shared = $limits;
				}
			}
		}
		return isset($shared) ? [$shared->text, $shared->min, $shared->max] : [null, null, null];
	}

	/** Whether the id-pair an item is linked with in a QL is NODROP (F4.6) */
	private function isNodrop(ItemRef $ref, int $ql): bool {
		$entry = $this->lookup->item($ref->lowId, $ref->highId);
		if ($entry === null) {
			return false;
		}
		$ql = max($ref->lowestQl(), min($ref->highestQl(), $ql));
		return ItemFamily::at($this->rows($ref, $entry), $ql)->flags->has(ItemFlag::NO_DROP);
	}

	/** Whether the item of a side of a way is NODROP, null if the way has no such side */
	private function useIsNodrop(Way $way, Side $side): ?bool {
		$use = $way->use($side);
		if (!isset($use)) {
			return null;
		}
		$ref = $this->recipe->items[$use->item];
		if (!($ref instanceof ItemRef)) {
			return false;
		}
		return $this->isNodrop($ref, $this->known->of($use->item) ?? $ref->lowestQl());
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
}
