<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\{SectionBuilder, WindowBuilder};
use Closure;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	ItemRef,
	ItemUse,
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

	public function render(int $id, RecipeDefinition $recipe): WindowBuilder {
		$window = B::window("Recipe for {$recipe->name}")->add(
			B::dl()
				->addField('Recipe Id', B::strong((string)$id))
				->addField('Author', B::strong($recipe->author ?? 'Unknown')),
			$this->ingredients($recipe),
		);
		foreach ($recipe->steps as $i => $step) {
			$section = B::section('Step ' . ($i + 1));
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
