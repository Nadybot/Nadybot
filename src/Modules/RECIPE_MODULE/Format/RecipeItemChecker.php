<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Closure;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;

/** Checks the items of a recipe or of the item sources against the item database */
final class RecipeItemChecker {
	/**
	 * @param Closure(int, int):?AODBEntry  $findByPair  Looks up an item by its low and high ID, e.g. ItemsController::findByPair(...)
	 * @param Closure(int):?AODBEntry       $findByLowId Looks up an item by its low ID, to tell a missing low ID apart from a wrong high ID
	 * @param ?Closure(int):list<AODBEntry> $findFamily  All items of the family of an item, by its low ID; empty if it has none
	 */
	public function __construct(
		private Closure $findByPair,
		private Closure $findByLowId,
		private ?Closure $findFamily=null,
	) {
	}

	/**
	 * Every problem with the recipe's items, an empty list if there is none
	 *
	 * @return list<string>
	 */
	public function problems(RecipeDefinition|MetaRecipeDefinition $recipe): array {
		$problems = [];
		foreach ($recipe->items as $alias => $ref) {
			if (!($ref instanceof ItemRef)) {
				continue;
			}
			$problem = $this->check($ref);
			if ($problem !== null) {
				$problems[] = "items.{$alias}: {$problem}";
			}
		}
		return $problems;
	}

	/**
	 * Every problem with an entry of the item sources: the item, and the QLs of its sources
	 *
	 * @return list<string>
	 */
	public function sourceProblems(ItemSources $entry): array {
		$problems = [];
		foreach ($entry->sources as $i => $source) {
			$ref = new ItemRef(
				lowId: $entry->lowId,
				highId: $entry->highId,
				minQl: $source->minQl ?? $source->maxQl,
				maxQl: $source->maxQl ?? $source->minQl,
			);
			$hasQl = isset($source->minQl) || isset($source->maxQl);
			$problem = $this->check($ref, withQl: $hasQl);
			if ($problem !== null) {
				$problems[] = $hasQl ? "sources[{$i}]: {$problem}" : "item: {$problem}";
			}
		}
		return array_values(array_unique($problems));
	}

	private function check(ItemRef $ref, bool $withQl=true): ?string {
		$entry = ($this->findByPair)($ref->lowId, $ref->highId);
		if ($entry === null) {
			return $this->whyPairIsMissing($ref);
		}
		if ($withQl && !$this->covers($entry, $ref)) {
			$wanted = ($ref->lowestQl() === $ref->highestQl()) ? "QL {$ref->lowestQl()}" : "QL {$ref->lowestQl()}-{$ref->highestQl()}";
			return "{$entry->name} exists in QL {$entry->lowql}-{$entry->highql}, not in {$wanted}";
		}
		return null;
	}

	/**
	 * Why an item's low and high ID are no row of the item database: the low ID
	 * exists nowhere, or it exists, but with another high ID
	 */
	private function whyPairIsMissing(ItemRef $ref): string {
		$byLowId = ($this->findByLowId)($ref->lowId);
		if ($byLowId === null || $byLowId->lowid !== $ref->lowId) {
			return "there is no item with the low ID {$ref->lowId}";
		}
		return "the high ID of {$byLowId->name} is {$byLowId->highid}, not {$ref->highId}";
	}

	/** Whether the item, or else its family, exists in all QLs of the reference */
	private function covers(AODBEntry $entry, ItemRef $ref): bool {
		$family = isset($this->findFamily) ? ($this->findFamily)($entry->lowid) : [];
		return ItemFamily::cover($entry, $family, $ref->lowestQl(), $ref->highestQl()) !== null;
	}
}
