<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** One step of a recipe: its result and the ways to get there */
final class Step {
	/**
	 * @param non-empty-list<Way> $ways  The alternatives, each gives the same result
	 * @param ?string             $notes AoXML
	 * @param positive-int        $times How often the source is used on the same target, one after another
	 */
	public function __construct(
		public readonly StepResult $result,
		public readonly array $ways,
		public readonly ?string $notes=null,
		public readonly int $times=1,
	) {
	}
}
