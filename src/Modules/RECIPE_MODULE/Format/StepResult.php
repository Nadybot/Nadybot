<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** What a step produces, the same for all of its ways */
final class StepResult {
	/** @param string $item Alias of the item in the recipe's items */
	public function __construct(
		public readonly string $item,
		public readonly ?ResultQl $ql=null,
	) {
	}
}
