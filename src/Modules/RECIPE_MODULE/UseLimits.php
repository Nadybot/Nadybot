<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

/** The QL limits of a use as the recipe display shows them, see RecipeRenderer */
final class UseLimits {
	/**
	 * @param string $text     The limits as text: "20-50", "at least 0.8 × the QL of the target"
	 * @param bool   $relative Whether a limit is relative to a QL that is not known
	 * @param ?int   $min      The lowest QL if it is a number
	 * @param ?int   $max      The highest QL if it is a number
	 */
	public function __construct(
		public readonly string $text,
		public readonly bool $relative,
		public readonly ?int $min=null,
		public readonly ?int $max=null,
	) {
	}
}
