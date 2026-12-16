<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Nadybot\Modules\RECIPE_MODULE\RecipeItemRole;

/**
 * Works out the QL of every item of a recipe from the QL one wants the result in
 *
 * It goes back from the last step: a result with `sameAs` passes its QL on to
 * the source or target it is the same as, as the lowest QL that is enough if it
 * is one for the result, and a use whose `minQl` is relative
 * to the other side gets the lowest QL that is enough. An item with a fixed QL
 * keeps it. Items whose QL follows from nothing stay unknown.
 */
final class QlResolver {
	/** The QLs of the recipe's items when its result is made in $ql */
	public static function resolve(RecipeDefinition $recipe, int $ql): ResolvedQls {
		$qls = [];
		$minimums = [];
		foreach ($recipe->items as $alias => $ref) {
			if (($ref instanceof ItemRef) && isset($ref->ql)) {
				$qls[$alias] = $ref->ql;
			}
		}
		foreach ($recipe->itemRoles() as $alias => $role) {
			if ($role === RecipeItemRole::Result) {
				$qls[$alias] = $ql;
			}
		}
		foreach (array_reverse($recipe->steps) as $step) {
			foreach ($step->results as $result) {
				// A text result is the end of a chain, so it is made in the QL one asked for
				$resultQl = isset($result->item) ? ($qls[$result->item] ?? null) : $ql;
				if (!isset($result->ql, $resultQl)) {
					continue;
				}
				foreach ($step->ways as $way) {
					$use = $way->use($result->ql->sameAs);
					if (!isset($use) || isset($qls[$use->item])) {
						continue;
					}
					$qls[$use->item] = $resultQl;
					// A result that is only needed in its lowest QL needs its side only in that QL or higher
					if (isset($result->item, $minimums[$result->item])) {
						$minimums[$use->item] = true;
					}
				}
			}
			foreach ($step->ways as $way) {
				foreach ([Side::Source, Side::Target] as $side) {
					$use = $way->use($side);
					if (!isset($use) || !($use->minQl instanceof QlRule)) {
						continue;
					}
					$otherQl = $qls[$way->use($use->minQl->of)->item ?? ''] ?? null;
					if (isset($otherQl) && !isset($qls[$use->item])) {
						// Never below the QL range the recipe gives the item
						$ref = $recipe->items[$use->item] ?? null;
						$lowest = ($ref instanceof ItemRef) ? $ref->lowestQl() : 1;
						$qls[$use->item] = max($lowest, self::atLeast($use->minQl->factor * $otherQl));
						$minimums[$use->item] = true;
					}
				}
			}
		}
		return new ResolvedQls($ql, $qls, $minimums);
	}

	/** A requirement of factor × QL, rounded up, so it is never too low */
	public static function atLeast(float $value): int {
		return (int)ceil(round($value, 6));
	}

	/** A limit of factor × QL, rounded down, so it is never too high */
	public static function atMost(float $value): int {
		return (int)floor(round($value, 6));
	}
}
