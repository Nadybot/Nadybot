<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Import;

use function Safe\json_decode;

use JsonException;
use Nadybot\Modules\ITEMS_MODULE\Exceptions\ItemImportException;
use Nadybot\Modules\ITEMS_MODULE\Import\JsonElementSplitter;
use Nadybot\Modules\RECIPE_MODULE\Exceptions\RecipeImportException;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	InvalidRecipeException,
	MetaRecipeDefinition,
	RecipeCompleteness,
	RecipeDefinition,
	RecipeItemChecker,
	RecipeParser
};
use Nadybot\Modules\RECIPE_MODULE\{Recipe, RecipeController, RecipeItemIndex, RecipeItemSources, RecipeTerm};
use Psr\Log\LoggerInterface;

/**
 * An export of the recipe data, read and checked: the rows that replace the recipe tables
 *
 * An export is complete, so its rows replace everything that was stored before. A
 * recipe that does not follow the format is left out and logged, the others are
 * stored. Items that are not in the item database are logged and stored anyway.
 *
 * @phpstan-type Rows array<class-string<\Nadybot\Core\DBTable>, list<array<string,mixed>>>
 * @phpstan-type Export array{format: ?string, version: ?string, recipes: array<int,string>, sources: list<string>}
 *
 * @psalm-type Rows = array<class-string<\Nadybot\Core\DBTable>, list<array<string, mixed>>>
 * @psalm-type Export = array{format: ?string, version: ?string, recipes: array<int, string>, sources: list<string>}
 */
final class RecipeImport {
	/** The format of the export this bot reads */
	public const int FORMAT = 1;

	/** Number of bytes of the export looked at at once */
	public const int CHUNK_SIZE = 65_536;

	/** @var Rows */
	private array $rows;

	/** @param Rows $rows By table */
	private function __construct(
		public readonly RecipeImportResult $result,
		array $rows,
	) {
		$this->rows = $rows;
	}

	/**
	 * Read an export and check it
	 *
	 * @param iterable<string>|string $chunks The export in chunks, or as one
	 *
	 * @throws RecipeImportException if the export is no one this bot can read
	 */
	public static function read(string|iterable $chunks, RecipeItemChecker $checker, LoggerInterface $logger): self {
		return self::readExport(self::split($chunks), $checker, $logger);
	}

	/**
	 * Check an export that was split before, e.g. to look its items up first
	 *
	 * @param Export $export What split() gave
	 *
	 * @throws RecipeImportException if the export is no one this bot can read
	 */
	public static function readExport(array $export, RecipeItemChecker $checker, LoggerInterface $logger): self {
		$version = self::version($export);
		$unreadable = [];

		/** @var array<int,RecipeDefinition|MetaRecipeDefinition> the recipes that follow the format, by ID */
		$definitions = [];
		$recipeRows = [];
		$index = [];
		$terms = [];
		$hasItems = [];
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
			$definitions[$id] = $definition;
			$isRecipe = $definition instanceof RecipeDefinition;
			$complete = !($definition instanceof RecipeDefinition) || RecipeCompleteness::of($definition)->isComplete();
			$recipeRows[] = [
				'id' => $id,
				'name' => $definition->name,
				'author' => $definition->author ?? '',
				'meta' => !$isRecipe,
				'complete' => $complete,
				'part_of' => $definition->partOf,
				'definition' => $json,
			];
			foreach (RecipeController::indexRows($id, $definition) as $row) {
				$hasItems[$id] = true;
				$index[] = [
					'recipe_id' => $row->recipe_id,
					'item_id' => $row->item_id,
					'role' => $row->role->value,
					'min_ql' => $row->min_ql,
					'max_ql' => $row->max_ql,
				];
			}
			foreach (RecipeController::terms($id, $definition) as $term) {
				$terms[] = ['recipe_id' => $term->recipe_id, 'term' => $term->term];
			}
		}
		foreach ($definitions as $id => $definition) {
			foreach ($checker->problems($definition) as $problem) {
				$logger->warning('Recipe {id} of the recipe data: {problem}', ['id' => $id, 'problem' => $problem]);
			}
		}
		self::checkParts($definitions, $hasItems, $logger);

		$sourceRows = [];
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
			$sourceRows[] = ['low_id' => $entry->lowId, 'high_id' => $entry->highId, 'sources' => $json];
		}
		$recipes = array_filter($definitions, static fn (RecipeDefinition|MetaRecipeDefinition $definition): bool => $definition instanceof RecipeDefinition);
		return new self(
			new RecipeImportResult(
				version: $version,
				recipes: count($recipes),
				metaRecipes: count($definitions) - count($recipes),
				itemSources: count($sourceRows),
				unreadable: $unreadable,
			),
			[
				Recipe::class => $recipeRows,
				RecipeItemIndex::class => $index,
				RecipeTerm::class => $terms,
				RecipeItemSources::class => $sourceRows,
			],
		);
	}

	/**
	 * The rows of the export, by the table they replace
	 *
	 * @return array<class-string<\Nadybot\Core\DBTable>, list<array<string,mixed>>>
	 */
	public function rows(): array {
		return $this->rows;
	}

	/**
	 * Split the export into its sections without holding it as a whole
	 *
	 * The export comes in chunks, decompressed as it was transferred, so its
	 * uncompressed size never has to be in memory at once; a string is one
	 * chunk.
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
							if ($section === 'format' && json_decode($raw) !== self::FORMAT) {
								throw new RecipeImportException("The export has format {$raw}, this bot reads format " . self::FORMAT . '.');
							}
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
							throw new RecipeImportException("The export has the section \"{$section}\", which this bot does not know.");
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
		if (!$hasRecipes) {
			throw new RecipeImportException('The export has no "recipes".');
		}
		return $export;
	}

	/** @throws RecipeImportException if the export has no version this bot can read */
	/** @param Export $export */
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
	 * @param array<int,RecipeDefinition|MetaRecipeDefinition> $definitions
	 * @param array<int,true>                                  $hasItems
	 */
	private static function checkParts(array $definitions, array $hasItems, LoggerInterface $logger): void {
		$hasParts = [];
		foreach ($definitions as $id => $definition) {
			$partOf = $definition->partOf;
			if ($partOf === null) {
				continue;
			}
			$parent = $definitions[$partOf] ?? null;
			if (!($parent instanceof MetaRecipeDefinition)) {
				$logger->error('Recipe {id} of the recipe data is part of {parent}, which is no meta recipe', ['id' => $id, 'parent' => $partOf]);
				continue;
			}
			$hasParts[$partOf] = true;
			$seen = [$id => true];
			$upId = $partOf;
			while (isset($definitions[$upId])) {
				if (isset($seen[$upId])) {
					$logger->error('Recipe {id} of the recipe data is part of itself', ['id' => $id]);
					break;
				}
				$seen[$upId] = true;
				$up = $definitions[$upId];
				if ($up->partOf === null) {
					break;
				}
				$upId = $up->partOf;
			}
		}
		foreach ($definitions as $id => $definition) {
			if ($definition instanceof MetaRecipeDefinition && !isset($hasParts[$id]) && !isset($hasItems[$id])) {
				$logger->error('Meta recipe {id} of the recipe data has no parts', ['id' => $id]);
			}
		}
	}
}
