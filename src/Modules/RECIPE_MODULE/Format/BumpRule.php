<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Nadybot\Core\Types\Skill;

/**
 * How a step's result can bump above the QL its ingredients give
 *
 * The bump depends on $skill: from $threshold above, $every points of the skill
 * are $addQl QL, and a bump never climbs above the cap of its base QL's range:
 *
 *     bump = min(floor((skill - threshold) / every) × addQl, cap(base QL))
 *
 * A detail unknown is left out: without $threshold the bump starts at what the
 * combine itself needs of $skill, without $every and $addQl its rate is unknown,
 * without $maxBump it is uncapped. With none of them, all that is known is that
 * the result can bump with $skill.
 */
final class BumpRule {
	/**
	 * @param null|int|QlRule         $threshold The skill value the bump starts above, or factor × the QL of an item of the combine
	 * @param null|list<MaxBumpRange> $maxBump   The highest bump per QL range of the base QL, sorted and not overlapping
	 */
	public function __construct(
		public readonly Skill $skill,
		public readonly null|int|QlRule $threshold=null,
		public readonly ?int $every=null,
		public readonly ?int $addQl=null,
		public readonly ?array $maxBump=null,
	) {
	}

	/**
	 * The highest bump at a base QL, null if the table has none there
	 *
	 * Ranges are sorted and do not overlap, so the first one that covers the base
	 * QL is the only one.
	 */
	public function cap(int $base): ?int {
		foreach ($this->maxBump ?? [] as $range) {
			if ($base >= $range->minQl && $base <= $range->maxQl) {
				return $range->value;
			}
		}
		return null;
	}

	/**
	 * The highest result QL the bump can reach from a base QL, null if unknown
	 *
	 * The result of a combine always has one fixed pair of low and high ID, so it
	 * cannot exist beyond the highest QL of that pair in the item database: $idMax
	 * caps the bump no matter what the skill says. $maxBump caps it as well; the
	 * rate ($every, $addQl) is not part of the ceiling, as how high the bump
	 * actually climbs with a skill the bot does not know. Both unknown, the
	 * ceiling is.
	 */
	public function ceiling(int $base, ?int $idMax=null): ?int {
		$cap = $this->cap($base);
		$capCeiling = isset($cap) ? $base + $cap : null;
		$idCeiling = $idMax;
		if ($capCeiling === null && $idCeiling === null) {
			return null;
		}
		return min($capCeiling ?? \PHP_INT_MAX, $idCeiling ?? \PHP_INT_MAX);
	}
}
