<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Nadybot\Core\Types\Skill;

/**
 * A skill a way needs: a fixed value, or factor × QL of the source or target
 *
 * Either $value is set, or $factor and $of are.
 */
final class SkillRequirement {
	public function __construct(
		public readonly Skill $skill,
		public readonly ?int $value=null,
		public readonly ?float $factor=null,
		public readonly ?Side $of=null,
	) {
	}
}
