<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** The items that depend on which way of a step one takes */
final class StepAlternatives {
	/**
	 * @param int                    $step The index of the step
	 * @param list<list<NeededItem>> $ways Per way of the step, what that way needs on top of the required items
	 */
	public function __construct(
		public readonly int $step,
		public readonly array $ways,
	) {
	}
}
