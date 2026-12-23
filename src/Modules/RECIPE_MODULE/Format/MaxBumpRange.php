<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** The highest a bump may go within a QL range of the base QL */
final class MaxBumpRange {
	public function __construct(
		public readonly int $minQl,
		public readonly int $maxQl,
		public readonly int $value,
	) {
	}
}
