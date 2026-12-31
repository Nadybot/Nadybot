<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Import;

/** What an import of the recipe data gave */
final class RecipeImportResult {
	/**
	 * @param int          $recipes     The recipes with steps that are stored
	 * @param int          $metaRecipes The meta recipes that are stored
	 * @param int          $itemSources The items with sources that are stored
	 * @param list<string> $unreadable  What could not be read and is not stored, with the reason
	 */
	public function __construct(
		public readonly string $version,
		public readonly int $recipes,
		public readonly int $metaRecipes,
		public readonly int $itemSources,
		public readonly array $unreadable,
	) {
	}

	/** How many recipes are stored, meta recipes included */
	public function stored(): int {
		return $this->recipes + $this->metaRecipes;
	}
}
