<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * What one needs for a recipe, derived from its steps
 *
 * An item is needed if a step uses it as source or target and no step has it
 * as result. An item that every way of a step uses is required; one that only
 * some ways use is an alternative of that step. A step is done as often as
 * later steps use up its result, and the item it repeats is used `times` times
 * with the other one, so the amounts multiply along the chain. A tool that is
 * used without being used up in the step that uses it up last, or after that,
 * cannot be the same piece and adds one to the amount. Objects and
 * NPCs that every way uses are listed apart from the items: one does not bring
 * them along.
 */
final class NeededItems {
	/**
	 * @param list<NeededItem>       $required     Items needed whichever way one takes
	 * @param list<StepAlternatives> $alternatives Per step with several ways, what each way needs on top
	 * @param list<NeededItem>       $world        Objects and NPCs needed whichever way one takes
	 */
	public function __construct(
		public readonly array $required,
		public readonly array $alternatives,
		public readonly array $world=[],
	) {
	}

	public static function of(RecipeDefinition $recipe): self {
		$results = $recipe->resultAliases();
		$runs = self::runs($recipe);

		/** @var array<string,int> number of consuming uses by alias */
		$required = [];

		/** @var array<string,int> last step that uses up an alias */
		$lastConsumed = [];

		/** @var array<string,int> last step that uses an alias without using it up */
		$lastKept = [];
		$alternatives = [];
		foreach ($recipe->steps as $i => $step) {
			/** @var non-empty-list<array<string,int>> */
			$perWay = array_map(
				static fn (Way $way): array => self::baseUses($way, $step, $runs[$i], $results),
				$step->ways,
			);
			$common = $perWay[0];
			foreach ($perWay as $uses) {
				$common = array_intersect_key($common, $uses);
			}
			foreach (array_keys($common) as $alias) {
				$required[$alias] = ($required[$alias] ?? 0)
					+ max(array_map(static fn (array $uses): int => $uses[$alias], $perWay));
				if ($required[$alias] > 0) {
					$lastConsumed[$alias] = $i;
				}
				if (self::keepsAlias($step, $alias)) {
					$lastKept[$alias] = $i;
				}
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
		foreach ($lastKept as $alias => $step) {
			if (isset($lastConsumed[$alias]) && $step >= $lastConsumed[$alias]) {
				$required[$alias]++;
			}
		}
		$items = self::toItems($recipe, $required);
		return new self(
			array_values(array_filter($items, static fn (NeededItem $item): bool => $item->item instanceof ItemRef)),
			$alternatives,
			array_values(array_filter($items, static fn (NeededItem $item): bool => !($item->item instanceof ItemRef))),
		);
	}

	/**
	 * How often each step has to be done: once, or as often as later steps use up its result
	 *
	 * @return array<int,int> by step index
	 */
	public static function runs(RecipeDefinition $recipe): array {
		/** @var array<string,int> how many of each result later steps use up */
		$demand = [];
		$runs = [];
		for ($i = count($recipe->steps) - 1; $i >= 0; $i--) {
			$step = $recipe->steps[$i];
			$runs[$i] = max([1, ...array_map(static fn (string $alias): int => $demand[$alias] ?? 0, array_values($step->resultItems()))]);

			/** @var array<string,int> */
			$stepDemand = [];
			foreach ($step->ways as $way) {
				$wayDemand = [];
				foreach (self::counts($way, $step) as [$use, $count]) {
					if ($use->consumed) {
						$wayDemand[$use->item] = ($wayDemand[$use->item] ?? 0) + $count * $runs[$i];
					}
				}
				foreach ($wayDemand as $alias => $count) {
					$stepDemand[$alias] = max($stepDemand[$alias] ?? 0, $count);
				}
			}
			foreach ($stepDemand as $alias => $count) {
				$demand[$alias] = ($demand[$alias] ?? 0) + $count;
			}
		}
		ksort($runs);
		return $runs;
	}

	/**
	 * The uses of a way that are no step's result, with how many of them the step uses up
	 *
	 * @param array<string,true> $results
	 *
	 * @return array<string,int>
	 */
	private static function baseUses(Way $way, Step $step, int $runs, array $results): array {
		$uses = [];
		foreach (self::counts($way, $step) as [$use, $count]) {
			if (isset($results[$use->item])) {
				continue;
			}
			$uses[$use->item] = ($uses[$use->item] ?? 0) + ($use->consumed ? $count * $runs : 0);
		}
		return $uses;
	}

	/** Whether every way of a step uses the alias without using it up */
	private static function keepsAlias(Step $step, string $alias): bool {
		foreach ($step->ways as $way) {
			$kept = false;
			foreach (self::counts($way, $step) as [$use]) {
				if ($use->item === $alias && !$use->consumed) {
					$kept = true;
				}
			}
			if (!$kept) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The source and target of a way, each with how often one run of the step uses it
	 *
	 * @return list<array{ItemUse,int}>
	 */
	private static function counts(Way $way, Step $step): array {
		$counts = [[$way->source, $step->repeats === Side::Source ? $step->times : 1]];
		if (isset($way->target)) {
			$counts[] = [$way->target, $step->repeats === Side::Target ? $step->times : 1];
		}
		return $counts;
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
