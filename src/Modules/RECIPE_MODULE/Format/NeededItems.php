<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * What one needs for a recipe, derived from its steps
 *
 * An item is needed if a step uses it as source or target and no step has it
 * as result. An item that every way of a step uses is required; one that only
 * some ways use is an alternative of that step.
 */
final class NeededItems {
	/**
	 * @param list<NeededItem>       $required     Needed whichever way one takes
	 * @param list<StepAlternatives> $alternatives Per step with several ways, what each way needs on top
	 */
	public function __construct(
		public readonly array $required,
		public readonly array $alternatives,
	) {
	}

	public static function of(RecipeDefinition $recipe): self {
		$results = $recipe->resultAliases();

		/** @var array<string,int> number of consuming uses by alias */
		$required = [];
		$alternatives = [];
		foreach ($recipe->steps as $i => $step) {
			/** @var non-empty-list<array<string,int>> */
			$perWay = array_map(
				static fn (Way $way): array => self::baseUses($way, $results),
				$step->ways,
			);
			$common = $perWay[0];
			foreach ($perWay as $uses) {
				$common = array_intersect_key($common, $uses);
			}
			foreach (array_keys($common) as $alias) {
				$required[$alias] = ($required[$alias] ?? 0)
					+ max(array_map(static fn (array $uses): int => $uses[$alias], $perWay));
			}
			if (count($perWay) < 2) {
				continue;
			}
			$ways = [];
			foreach ($perWay as $uses) {
				$ways[] = self::toItems($recipe, array_diff_key($uses, $common));
			}
			$alternatives[] = new StepAlternatives($i, $ways);
		}
		return new self(self::toItems($recipe, $required), $alternatives);
	}

	/**
	 * The uses of a way that are no step's result, with how many of them consume the item
	 *
	 * @param array<string,true> $results
	 *
	 * @return array<string,int>
	 */
	private static function baseUses(Way $way, array $results): array {
		$uses = [];
		foreach ([$way->source, $way->target] as $use) {
			if (isset($results[$use->item])) {
				continue;
			}
			$uses[$use->item] = ($uses[$use->item] ?? 0) + ($use->consumed ? 1 : 0);
		}
		return $uses;
	}

	/**
	 * @param array<string,int> $uses number of consuming uses by alias
	 *
	 * @return list<NeededItem>
	 */
	private static function toItems(RecipeDefinition $recipe, array $uses): array {
		$items = [];
		foreach ($uses as $alias => $consumed) {
			$items[] = new NeededItem(
				alias: $alias,
				item: $recipe->items[$alias],
				amount: max(1, $consumed),
				consumed: $consumed > 0,
			);
		}
		return $items;
	}
}
