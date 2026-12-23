<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** One step of a recipe: its results and the ways to get there */
final class Step {
	/**
	 * @param non-empty-list<StepResult> $results What one run of the step gives, usually one item
	 * @param non-empty-list<Way>        $ways    The alternatives, each gives the same results
	 * @param ?string                    $notes   AoXML
	 * @param positive-int               $times   How often the repeated item is used, one after another
	 * @param Side                       $repeats The item that is used `times` times, one new each time; the other one stays the same item
	 */
	public function __construct(
		public readonly array $results,
		public readonly array $ways,
		public readonly ?string $notes=null,
		public readonly int $times=1,
		public readonly Side $repeats=Side::Source,
	) {
	}

	/**
	 * The aliases of the step's results that are items, by their index in results
	 *
	 * @return array<int,string>
	 */
	public function resultItems(): array {
		$items = [];
		foreach ($this->results as $i => $result) {
			if (isset($result->item)) {
				$items[$i] = $result->item;
			}
		}
		return $items;
	}

	/** Where a result is in the file: "result", or "results[1]" if the step has several */
	public function resultPath(int $index): string {
		return (count($this->results) === 1) ? 'result' : "results[{$index}]";
	}
}
