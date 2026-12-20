<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * What a recipe leaves open: QLs, skills and skill values
 *
 * A use of an item with a QL range (low ID ≠ high ID, no fixed `ql`) needs a
 * QL: a `minQl` or `maxQl` of its own, `"ql": "any"`, or one that follows
 * from the chain of `sameAs` and QL rules. A way needs `skills`
 * (`[]` for none), and every skill a `value` or a `factor`.
 */
final class RecipeCompleteness {
	/** @param array<string,true> $missingQls The aliases with a use whose QL is not known */
	private function __construct(
		private readonly RecipeDefinition $recipe,
		private readonly array $missingQls,
	) {
	}

	public static function of(RecipeDefinition $recipe): self {
		$lowest = array_map(static fn (ItemRef $ref): int => $ref->lowestQl(), $recipe->resultQlItems());
		$qls = QlResolver::resolve($recipe, count($lowest) ? max($lowest) : 1);
		$missing = [];
		foreach ($recipe->steps as $step) {
			foreach ($step->ways as $way) {
				foreach (array_filter([$way->source, $way->target]) as $use) {
					$ref = $recipe->items[$use->item];
					if (
						!($ref instanceof ItemRef)
						|| $ref->lowId === $ref->highId
						|| isset($ref->ql)
						|| isset($use->minQl)
						|| isset($use->maxQl)
						|| $use->anyQl
						|| $qls->of($use->item) !== null
					) {
						continue;
					}
					$missing[$use->item] = true;
				}
			}
		}
		return new self($recipe, $missing);
	}

	/** Whether the QL of this use is not known */
	public function qlMissing(ItemUse $use): bool {
		return isset($this->missingQls[$use->item]) && !isset($use->minQl) && !isset($use->maxQl) && !$use->anyQl;
	}

	/** Whether an item has a use whose QL is not known */
	public function itemQlMissing(string $alias): bool {
		return isset($this->missingQls[$alias]);
	}

	/** Whether the skills of a way are not known */
	public static function skillsMissing(Way $way): bool {
		return $way->skills === null;
	}

	/** Whether a skill has neither a value nor a factor */
	public static function valueMissing(SkillRequirement $skill): bool {
		return !isset($skill->value) && !isset($skill->factor);
	}

	/** Whether nothing is left open */
	public function isComplete(): bool {
		if (count($this->missingQls)) {
			return false;
		}
		foreach ($this->recipe->steps as $step) {
			foreach ($step->ways as $way) {
				if (self::skillsMissing($way)) {
					return false;
				}
				foreach ($way->skills ?? [] as $skill) {
					if (self::valueMissing($skill)) {
						return false;
					}
				}
			}
		}
		return true;
	}
}
