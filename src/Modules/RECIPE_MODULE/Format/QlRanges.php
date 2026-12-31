<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * Works out the QL ranges of the results of a recipe without a given QL
 *
 * It goes forward through the steps: a result with `sameAs` is made in the QL
 * of that source or target, so it can only have the QLs that side can have,
 * cut to its own QL range (RecipeDisplay.md F11.3).
 */
final class QlRanges {
	/** The recipe with the QL range of each result with `sameAs` cut to the one of its side */
	public static function narrow(RecipeDefinition $recipe): RecipeDefinition {
		$items = $recipe->items;
		foreach ($recipe->steps as $step) {
			foreach ($step->results as $result) {
				if (!isset($result->item, $result->ql)) {
					continue;
				}
				$ref = $items[$result->item] ?? null;
				if (!($ref instanceof ItemRef) || isset($ref->ql)) {
					continue;
				}
				$range = self::stepRange($items, $step, $result->ql->sameAs);
				if (!isset($range)) {
					continue;
				}
				$min = max($ref->lowestQl(), $range[0]);
				$max = min($ref->highestQl(), $range[1]);
				if ($min > $max) {
					continue;
				}
				$items[$result->item] = new ItemRef($ref->lowId, $ref->highId, minQl: $min, maxQl: $max);
			}
		}
		if ($items === $recipe->items) {
			return $recipe;
		}
		return new RecipeDefinition(
			name: $recipe->name,
			items: $items,
			steps: $recipe->steps,
			author: $recipe->author,
			notes: $recipe->notes,
			partOf: $recipe->partOf,
		);
	}

	/**
	 * The QLs the side can have in any way of the step, null if one way has no such side or it is no item
	 *
	 * @param array<string,ItemRef|NpcRef|WorldObjectRef> $items
	 *
	 * @return ?array{int,int}
	 */
	private static function stepRange(array $items, Step $step, Side $side): ?array {
		$min = \PHP_INT_MAX;
		$max = 0;
		foreach ($step->ways as $way) {
			$use = $way->use($side);
			$ref = isset($use) ? ($items[$use->item] ?? null) : null;
			if (!isset($use) || !($ref instanceof ItemRef)) {
				return null;
			}
			$low = is_int($use->minQl) ? max($ref->lowestQl(), $use->minQl) : $ref->lowestQl();
			$high = is_int($use->maxQl) ? min($ref->highestQl(), $use->maxQl) : $ref->highestQl();
			$min = min($min, $low);
			$max = max($max, $high);
		}
		return [$min, $max];
	}
}
