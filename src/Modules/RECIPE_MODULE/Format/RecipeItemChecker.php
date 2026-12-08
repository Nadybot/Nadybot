<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Closure;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;

/** Checks the items of a recipe against the item database */
final class RecipeItemChecker {
	/** @param Closure(int):?AODBEntry $findByLowId Looks up an item by its low ID, e.g. ItemsController::findById(...) */
	public function __construct(
		private Closure $findByLowId,
	) {
	}

	/**
	 * Every problem with the recipe's items, an empty list if there is none
	 *
	 * @return list<string>
	 */
	public function problems(RecipeDefinition $recipe): array {
		$problems = [];
		foreach ($recipe->items as $alias => $ref) {
			$problem = $this->check($ref);
			if ($problem !== null) {
				$problems[] = "items.{$alias}: {$problem}";
			}
		}
		return $problems;
	}

	private function check(ItemRef $ref): ?string {
		$entry = ($this->findByLowId)($ref->lowId);
		if ($entry === null || $entry->lowid !== $ref->lowId) {
			return "there is no item with the low ID {$ref->lowId}";
		}
		if ($entry->highid !== $ref->highId) {
			return "the high ID of {$entry->name} is {$entry->highid}, not {$ref->highId}";
		}
		if ($ref->lowestQl() < $entry->lowql || $ref->highestQl() > $entry->highql) {
			$wanted = ($ref->ql !== null) ? "QL {$ref->ql}" : "QL {$ref->lowestQl()}-{$ref->highestQl()}";
			return "{$entry->name} exists in QL {$entry->lowql}-{$entry->highql}, not in {$wanted}";
		}
		return null;
	}
}
