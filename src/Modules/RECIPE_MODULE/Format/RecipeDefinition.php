<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** A recipe in the presentation-neutral format, see docs/RecipeFormat.md */
final class RecipeDefinition {
	/**
	 * @param non-empty-array<string,ItemRef> $items  The recipe's items by alias
	 * @param non-empty-list<Step>            $steps  The steps, in order
	 * @param ?string                         $author null if unknown
	 * @param ?string                         $notes  AoXML
	 */
	public function __construct(
		public readonly string $name,
		public readonly array $items,
		public readonly array $steps,
		public readonly ?string $author=null,
		public readonly ?string $notes=null,
	) {
	}

	/**
	 * The aliases of all items that a step produces
	 *
	 * @return array<string,true>
	 */
	public function resultAliases(): array {
		$results = [];
		foreach ($this->steps as $step) {
			$results[$step->result->item] = true;
		}
		return $results;
	}
}
