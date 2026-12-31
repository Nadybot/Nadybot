<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Import;

use function Safe\json_decode;

use JsonException;
use Nadybot\Modules\ITEMS_MODULE\Exceptions\ItemImportException;
use Nadybot\Modules\ITEMS_MODULE\Import\{ItemRowSink, JsonElementSplitter};
use Nadybot\Modules\RECIPE_MODULE\Exceptions\RecipeImportException;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	InvalidRecipeException,
	RecipeCompleteness,
	RecipeDefinition,
	RecipeItemChecker,
	RecipeParser
};
use Nadybot\Modules\RECIPE_MODULE\{Recipe, RecipeController, RecipeItemIndex, RecipeItemSources, RecipeTerm};
use Psr\Log\LoggerInterface;

/**
 * Reads an export of the recipe data and writes it to the sink, checked
 *
 * An export is complete, so its rows replace everything that was stored
 * before. A recipe that does not follow the format is left out and logged,
 * the others are written to the sink, which the caller fills in during an
 * open transaction. Items that are not in the item database are logged and
 * written anyway. The parsed definition of a recipe is used to build its
 * rows and is discarded after it; the rows it needed for are written to the
 * sink right away.
 *
 * @phpstan-type Export array{format: ?string, version: ?string, recipes: array<int,string>, sources: list<string>}
 *
 * @psalm-type Export = array{format: ?string, version: ?string, recipes: array<int, string>, sources: list<string>}
 */
final class RecipeImport {
	/** The format of the export this bot reads */
	public const int FORMAT = 1;

	/** Number of bytes of the export looked at at once */
	public const int CHUNK_SIZE = 65_536;

	/**
	 * Read an export and write it to the sink, checking it
	 *
	 * @param iterable<string>|string $chunks The export in chunks, or as one
	 *
	 * @throws RecipeImportException if the export is no one this bot can read
	 */
	public static function read(string|iterable $chunks, RecipeItemChecker $checker, ItemRowSink $sink, LoggerInterface $logger): RecipeImportResult {
		return self::readExport(self::split($chunks), $checker, $sink, $logger);
	}

	/**
	 * Check an export that was split before, e.g. to look its items up first
	 *
	 * @param Export $export What split() gave
	 *
	 * @throws RecipeImportException if the export is no one this bot can read
	 */
	public static function readExport(array $export, RecipeItemChecker $checker, ItemRowSink $sink, LoggerInterface $logger): RecipeImportResult {
		$version = self::version($export);
		$unreadable = [];

		// what the checks of the meta recipes need: id -> partOf, whether it is
		// a meta recipe, and whether it has rows of its own
		$isPart = [];
		$isMeta = [];
		$hasItems = [];
		$partOf = [];
		$recipes = 0;
		$metaRecipes = 0;
		$parser = new RecipeParser();
		foreach ($export['recipes'] as $id => $json) {
			try {
				$definition = $parser->parse($json);
			} catch (InvalidRecipeException $e) {
				$unreadable[] = "recipe {$id}: {$e->getMessage()}";
				$logger->error('Recipe {id} of the recipe data could not be read: {error}', [
					'id' => $id,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
				continue;
			}
			$isRecipe = $definition instanceof RecipeDefinition;
			$complete = !($definition instanceof RecipeDefinition) || RecipeCompleteness::of($definition)->isComplete();
			$sink->add(Recipe::class, [
				'id' => $id,
				'name' => $definition->name,
				'author' => $definition->author ?? '',
				'meta' => (int)!$isRecipe,
				'complete' => (int)$complete,
				'part_of' => $definition->partOf,
				'definition' => $json,
			]);
			$isRecipe ? $recipes++ : $metaRecipes++;
			$isMeta[$id] = !$isRecipe;
			$partOf[$id] = $definition->partOf;
			if ($definition->partOf !== null) {
				$isPart[$definition->partOf] = true;
			}
			foreach (RecipeController::indexRows($id, $definition) as $row) {
				$hasItems[$id] = true;
				$sink->add(RecipeItemIndex::class, [
					'recipe_id' => $row->recipe_id,
					'item_id' => $row->item_id,
					'role' => $row->role->value,
					'min_ql' => $row->min_ql,
					'max_ql' => $row->max_ql,
				]);
			}
			foreach (RecipeController::terms($id, $definition) as $term) {
				$sink->add(RecipeTerm::class, ['recipe_id' => $term->recipe_id, 'term' => $term->term]);
			}
			foreach ($checker->problems($definition) as $problem) {
				$logger->warning('Recipe {id} of the recipe data: {problem}', ['id' => $id, 'problem' => $problem]);
			}
		}
		self::checkParts($partOf, $isMeta, $hasItems, $logger);

		$itemSources = 0;
		$known = [];
		foreach ($export['sources'] as $i => $json) {
			try {
				$entries = $parser->parseItemSources("[{$json}]");
			} catch (InvalidRecipeException $e) {
				$unreadable[] = "item source {$i}: {$e->getMessage()}";
				$logger->error('Item source {index} of the recipe data could not be read: {error}', [
					'index' => $i,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
				continue;
			}
			$entry = $entries[0];
			if (isset($known[$entry->lowId])) {
				$unreadable[] = "item source {$i}: the item {$entry->lowId} is in the data twice";
				$logger->error('Item source {index} of the recipe data: the item {item} is in the data twice, the first entry is kept.', [
					'index' => $i,
					'item' => $entry->lowId,
				]);
				continue;
			}
			$known[$entry->lowId] = true;
			foreach ($checker->sourceProblems($entry) as $problem) {
				$logger->warning('Item source {index} of the recipe data: {problem}', ['index' => $i, 'problem' => $problem]);
			}
			$sink->add(RecipeItemSources::class, ['low_id' => $entry->lowId, 'high_id' => $entry->highId, 'sources' => $json]);
			$itemSources++;
		}
		$sink->flush();
		return new RecipeImportResult(
			version: $version,
			recipes: $recipes,
			metaRecipes: $metaRecipes,
			itemSources: $itemSources,
			unreadable: $unreadable,
		);
	}

	/**
	 * Split the export into its sections without holding it as a whole
	 *
	 * @param iterable<string>|string $chunks
	 *
	 * @return Export
	 *
	 * @throws RecipeImportException if the export is not one this bot can read
	 */
	public static function split(string|iterable $chunks): array {
		$export = ['format' => null, 'version' => null, 'recipes' => [], 'sources' => []];
		$hasRecipes = false;
		$splitter = new JsonElementSplitter();
		try {
			foreach (is_string($chunks) ? [$chunks] : $chunks as $chunk) {
				foreach ($splitter->feed($chunk) as [$section, $key, $raw]) {
					switch ($section) {
						case 'format':
						case 'version':
							if ($key !== null || isset($export[$section])) {
								throw new RecipeImportException("The \"{$section}\" of the export has to be one value.");
							}
							$export[$section] = $raw;
							break;
						case 'recipes':
							$id = is_string($key) ? filter_var($key, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
							if ($id === false) {
								throw new RecipeImportException('The "recipes" of the export has to be an object by recipe ID.');
							}
							if (isset($export['recipes'][$id])) {
								throw new RecipeImportException("The export has recipe {$id} twice.");
							}
							$export['recipes'][$id] = $raw;
							$hasRecipes = true;
							break;
						case 'item_sources':
							if ($key !== null) {
								throw new RecipeImportException('The "item_sources" of the export has to be a list.');
							}
							$export['sources'][] = $raw;
							break;
						default:
							// A consumer ignores sections it does not know ("Unknown fields"
							// in docs/RecipeFormat.md of Nadybot/Recipes); "format" is the
							// contract and refuses what this bot would read wrong.
							break;
					}
				}
			}
			$splitter->finish();
		} catch (ItemImportException $e) {
			throw new RecipeImportException('The export is not a JSON document this bot can read.', 0, $e);
		}
		if ($export['format'] === null) {
			throw new RecipeImportException('The export has format none, this bot reads format ' . self::FORMAT . '.');
		}
		$format = json_decode($export['format']);
		if ($format !== self::FORMAT) {
			$shown = is_scalar($format) ? (string)$format : 'none';
			throw new RecipeImportException("The export has format {$shown}, this bot reads format " . self::FORMAT . '.');
		}
		if (!$hasRecipes) {
			throw new RecipeImportException('The export has no "recipes".');
		}
		return $export;
	}

	/**
	 * The version of the export
	 *
	 * @param Export $export
	 *
	 * @throws RecipeImportException if the export has no version this bot can read
	 */
	private static function version(array $export): string {
		$raw = $export['version'];
		if ($raw === null) {
			throw new RecipeImportException('The export has no "version".');
		}
		try {
			$version = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new RecipeImportException('The export has no version this bot can read.', 0, $e);
		}
		if (!is_string($version) || trim($version) === '') {
			throw new RecipeImportException('The export has no version this bot can read.');
		}
		return $version;
	}

	/**
	 * Log every meta recipe reference that does not work: a part of a missing recipe or
	 * of one that is no meta recipe, a meta recipe without parts and items, and loops
	 *
	 * @param array<int, ?int> $partOf   What each recipe is part of, by ID
	 * @param array<int, bool> $isMeta   Whether a recipe is a meta recipe, by ID
	 * @param array<int, true> $hasItems
	 */
	private static function checkParts(array $partOf, array $isMeta, array $hasItems, LoggerInterface $logger): void {
		$hasParts = [];
		foreach ($partOf as $id => $parent) {
			if ($parent === null) {
				continue;
			}
			if (!isset($isMeta[$parent])) {
				$logger->error('Recipe {id} of the recipe data is part of {parent}, which is no meta recipe', ['id' => $id, 'parent' => $parent]);
				continue;
			}
			$hasParts[$parent] = true;
			$seen = [$id => true];
			$upId = $parent;
			while (isset($upId, $partOf[$upId])) {
				if (isset($seen[$upId])) {
					$logger->error('Recipe {id} of the recipe data is part of itself', ['id' => $id]);
					break;
				}
				$seen[$upId] = true;
				$upId = $partOf[$upId] ?? null;
			}
		}
		foreach ($isMeta as $id => $meta) {
			if ($meta && !isset($hasParts[$id]) && !isset($hasItems[$id])) {
				$logger->error('Meta recipe {id} of the recipe data has no parts', ['id' => $id]);
			}
		}
	}
}
