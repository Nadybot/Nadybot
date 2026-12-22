<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Import;

use function Safe\json_decode;

use Generator;
use Illuminate\Database\QueryException;
use Nadybot\Core\{DB, ExportDownloader};
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, ItemGroup, ItemsController};
use Nadybot\Modules\RECIPE_MODULE\Exceptions\RecipeImportException;
use Nadybot\Modules\RECIPE_MODULE\Format\RecipeItemChecker;
use Nadybot\Modules\RECIPE_MODULE\{ItemSnapshot, Recipe, RecipeItemIndex, RecipeItemSources, RecipeTerm};
use Psr\Log\LoggerInterface;
use Throwable;

/** Replaces the recipe tables with an export of the recipe data */
final class RecipeImporter {
	public function __construct(
		private DB $db,
		private ItemsController $itemsController,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Replace the recipe tables with the export
	 *
	 * The export comes compressed, as it was transferred, and is decompressed
	 * in chunks, so its uncompressed size never has to be in memory at once.
	 * The items of the export are looked up first, outside of the transaction.
	 * Storing runs in a single transaction without giving control back to the
	 * event loop, so the old data stays intact if it fails. During the setup,
	 * the bot already has a transaction open that must not be rolled back; the
	 * tables are cleared again then, as they were empty before.
	 *
	 * @throws RecipeImportException if the export is no one this bot can read, or could not be stored
	 */
	public function import(string $body, ?string $encoding): RecipeImportRun {
		$deflateSeconds = 0.0;
		$bytes = 0;

		/** @var Generator<int,string> $chunks */
		$chunks = (static function () use ($body, $encoding, &$deflateSeconds, &$bytes): Generator {
			/** @var Generator<int,string> $iterator */
			$iterator = ExportDownloader::decode($body, $encoding);
			for ($iterator->rewind(); $iterator->valid(); $iterator->next()) {
				$start = microtime(true);

				/** @var string $chunk */
				$chunk = $iterator->current();
				$deflateSeconds += microtime(true) - $start;
				$bytes += strlen($chunk);
				yield $chunk;
			}
		})();
		$parseStart = microtime(true);
		$export = RecipeImport::split($chunks);
		$import = RecipeImport::readExport($export, $this->checker($export['recipes']), $this->logger);
		$parseSeconds = microtime(true) - $parseStart - $deflateSeconds;
		$ownTransaction = !$this->db->inTransaction();
		if ($ownTransaction) {
			$this->db->awaitBeginTransaction();
		}
		try {
			$this->clear();

			/** @var class-string<\Nadybot\Core\DBTable> $table */
			foreach ($import->rows() as $table => $rows) {
				$this->db->table($table::getTable())->chunkInsert($rows);
			}
			if ($ownTransaction) {
				$this->db->commit();
			}
		} catch (QueryException $e) {
			$this->undo($ownTransaction);
			throw new RecipeImportException('The recipe data could not be stored: ' . $e->getMessage(), 0, $e);
		} catch (Throwable $e) {
			$this->undo($ownTransaction);
			throw $e;
		}
		$storeSeconds = microtime(true) - $parseStart - $parseSeconds - $deflateSeconds;
		return new RecipeImportRun($import->result, $deflateSeconds, $parseSeconds, $storeSeconds, $bytes);
	}

	/** Delete all rows of the tables the import fills */
	private function clear(): void {
		foreach ([Recipe::class, RecipeItemIndex::class, RecipeTerm::class, RecipeItemSources::class] as $table) {
			$this->db->table($table::getTable())->delete();
		}
	}

	/** Undo a failed import: roll the transaction back, or empty the tables in the bot's own */
	private function undo(bool $ownTransaction): void {
		if ($ownTransaction) {
			$this->db->rollback();
		} else {
			$this->clear();
		}
	}

	/**
	 * The item checker for the recipes of the export, with their items and all
	 * members of their families in memory, in a few queries
	 *
	 * @param array<int,string> $recipes The raw JSON of the recipes, by ID
	 */
	private function checker(array $recipes): RecipeItemChecker {
		$lowIds = [];
		foreach ($recipes as $json) {
			$recipe = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
			$items = $recipe instanceof \stdClass ? ($recipe->items ?? null) : null;
			if ($items instanceof \stdClass) {
				foreach (get_object_vars($items) as $item) {
					if ($item instanceof \stdClass && isset($item->lowId) && is_int($item->lowId)) {
						$lowIds[$item->lowId] = $item->lowId;
					}
				}
			}
		}
		$groups = [];
		foreach (array_chunk(array_values($lowIds), 1_000) as $ids) {
			foreach ($this->db->table(ItemGroup::getTable())->whereIn('item_id', $ids)->asObjArr(ItemGroup::class) as $row) {
				$groups[$row->item_id][] = $row->group_id;
			}
		}
		$members = [];
		$groupIds = array_values(array_unique(array_merge(...array_values($groups))));
		foreach (array_chunk($groupIds, 1_000) as $ids) {
			foreach ($this->db->table(ItemGroup::getTable())->whereIn('group_id', $ids)->asObjArr(ItemGroup::class) as $row) {
				$members[$row->group_id][] = $row->item_id;
				$lowIds[$row->item_id] = $row->item_id;
			}
		}
		$items = [];
		foreach (array_chunk(array_values($lowIds), 1_000) as $ids) {
			array_push($items, ...$this->db->table(AODBEntry::getTable())->whereIn('lowid', $ids)->asObjArr(AODBEntry::class));
		}
		$snapshot = new ItemSnapshot($items, $groups, $members, $this->itemsController->findById(...));
		return new RecipeItemChecker($snapshot->findByPair(...), $snapshot->findById(...), $snapshot->family(...));
	}
}
