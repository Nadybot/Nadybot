<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Amp\File\FilesystemException;
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\WindowBuilder;
use Exception;
use Illuminate\Database\QueryException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Events\ConnectEvent,
	Filesystem,
	Markup,
	ModuleInstance,
	ParamClass\PItem,
	QueryBuilder,
	Safe,
	Types\AccessLevel,
	Types\Status,
};
use Nadybot\Modules\DISC_MODULE\{Disc, DiscController};
use Nadybot\Modules\ITEMS_MODULE\{
	AODBEntry,
	ItemGroup,
	ItemGroupName,
	ItemsController,
	ItemsImportedEvent,
};
use Nadybot\Modules\RECIPE_MODULE\Format\{
	InvalidRecipeException,
	ItemRef,
	MetaRecipeDefinition,
	NpcRef,
	QlResolver,
	RecipeCompleteness,
	RecipeDefinition,
	RecipeItemChecker,
	RecipeParser,
	WorldObjectRef,
};
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @author Tyrence
 * Based on a module written by Captainzero (RK1) of the same name for an earlier version of Budabot
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations('Migrations/Recipes'),
	NCA\DefineCommand(
		command: 'recipe',
		accessLevel: AccessLevel::Guest,
		description: 'Search for a recipe',
	)
]
class RecipeController extends ModuleInstance {
	/** The file with where to get the items, in this module's directory */
	private const string ITEM_SOURCES_FILE = 'item_sources.json';

	/** Always report and flag incomplete/missing data for recipes */
	#[NCA\Setting\Boolean]
	public bool $alwaysCheckRecipes = false;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private DiscController $discController;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private RecipeConfigController $recipeConfigController;

	#[NCA\Logger]
	private LoggerInterface $logger;

	/**
	 * Initializes the recipe database
	 *
	 * Recipes link their items, so they only load once the item data is
	 * imported: without it, the item import loads them when it is done.
	 */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function connectEvent(ConnectEvent $event): void {
		if (!$this->db->table(AODBEntry::getTable())->exists()) {
			$this->logger->notice('No item data yet, the recipes load after the item import');
			return;
		}
		$this->loadRecipes();
	}

	/** Loads the recipes once the item data is imported */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function itemsImportedEvent(ItemsImportedEvent $event): void {
		$this->loadRecipes();
	}

	/** Show a specific recipe */
	#[NCA\HandlesCommand('recipe')]
	public function recipeShowCommand(CmdContext $context, int $id): void {
		$row = $this->find($id);
		if ($row === null) {
			$context->reply(B::format('Could not find recipe with id <strong>{id}</strong>.', id: $id));
			return;
		}
		$window = $this->window($row, $context->char->name);
		$context->reply($window?->asDocument() ?? self::unreadable($id));
	}

	/** Show a recipe for a QL of its result, with the QLs and skill values that follow */
	#[NCA\HandlesCommand('recipe')]
	public function recipeShowQlCommand(CmdContext $context, int $id, int $ql): void {
		$row = $this->find($id);
		if ($row === null) {
			$context->reply(B::format('Could not find recipe with id <strong>{id}</strong>.', id: $id));
			return;
		}
		if ($row->meta) {
			$context->reply(B::format('Recipe <strong>{id}</strong> cannot be shown for a QL.', id: $id));
			return;
		}
		$recipe = $this->definition($id);
		if (!($recipe instanceof RecipeDefinition)) {
			$context->reply(self::unreadable($id));
			return;
		}
		$qls = QlResolver::resolve($recipe, $ql);
		$context->reply($this->renderer($context->char->name)->render($row->id, $recipe, $this->parentOf($row), $qls));
	}

	/** Search for a recipe; an Instruction Disc, dragged or by its full name, shows what it turns into, like !disc */
	#[NCA\HandlesCommand('recipe')]
	public function recipeSearchCommand(CmdContext $context, string $search): void {
		$disc = $this->discOf($search);
		if (isset($disc)) {
			$this->discController->discCommand($context, $disc);
			return;
		}
		$query = $this->db->table(Recipe::getTable())->orderBy('name');

		/** @var array<int,string> */
		$notes = [];
		if (PItem::matches($search)) {
			$item = new PItem($search);
			$search = $item->name;
			$notes = $this->addItemSearch($query, $item);
		} else {
			$this->addWordSearch($query, $search);
		}

		$data = $query->asObjArr(Recipe::class);

		$count = count($data);

		if ($count === 0) {
			$context->reply(B::text('Could not find any recipes matching your search criteria.'));
			return;
		}
		$results = $this->resultLinks($data, $context->char->name);
		if ($count === 1) {
			$hit = $data[0];
			$window = $this->window($hit, $context->char->name);
			$note = $notes[$hit->id] ?? null;
			$context->reply(isset($window) ? B::document($window->link(), $note, $results[$hit->id] ?? null) : self::unreadable($hit->id));
			return;
		}
		$list = B::ul();
		foreach ($data as $row) {
			$list->addItem(B::text(
				B::cmd("recipe {$row->id}", $row->name),
				$notes[$row->id] ?? null,
				$results[$row->id] ?? null,
				$this->isIncomplete($row) ? RecipeRenderer::incomplete() : null,
			));
		}
		$context->reply(
			B::window("Recipes matching '{$search}' ({$count})")
				->add(B::section("Recipes containing \"{$search}\"")->add($list))
				->asDocument()
		);
	}

	/**
	 * The rows of the item index for a recipe: one per item and role, with the
	 * QL range the recipe gives the item; an item with the same role under
	 * several aliases gets one row from the lowest to the highest QL of them
	 *
	 * @return list<RecipeItemIndex>
	 */
	public static function indexRows(int $id, RecipeDefinition|MetaRecipeDefinition $recipe): array {
		$roles = ($recipe instanceof RecipeDefinition)
			? $recipe->itemRoles()
			: array_map(
				static fn (ItemRef $ref): RecipeItemRole => RecipeItemRole::Related,
				array_filter($recipe->items, static fn (ItemRef|WorldObjectRef|NpcRef $ref): bool => $ref instanceof ItemRef),
			);

		/** @var array<string,RecipeItemIndex> */
		$rows = [];
		foreach ($roles as $alias => $role) {
			$ref = $recipe->items[$alias];
			assert($ref instanceof ItemRef);
			$key = "{$ref->lowId}/{$role->value}";
			$known = $rows[$key] ?? null;
			$rows[$key] = new RecipeItemIndex(
				recipe_id: $id,
				item_id: $ref->lowId,
				role: $role,
				min_ql: min($ref->lowestQl(), $known->min_ql ?? $ref->lowestQl()),
				max_ql: max($ref->highestQl(), $known->max_ql ?? $ref->highestQl()),
			);
		}
		return array_values($rows);
	}

	/**
	 * The names of a recipe's world objects and NPCs, for the word search
	 *
	 * @return list<RecipeTerm>
	 */
	public static function terms(int $id, RecipeDefinition|MetaRecipeDefinition $recipe): array {
		$terms = [];
		foreach ($recipe->items as $ref) {
			if (!($ref instanceof ItemRef)) {
				$terms[$ref->name] = new RecipeTerm(recipe_id: $id, term: $ref->name);
			}
		}
		return array_values($terms);
	}

	/**
	 * The QL-NOTE of a hit of a search with an item (S3, S4): null if the item's
	 * QL fits, otherwise " (needs QL {ranges})"
	 *
	 * @param list<RecipeItemIndex> $rows  The rows of the hit that the item's family matched
	 * @param ?int                  $topQl The top QL of the item's family, null if unknown
	 */
	public static function qlNote(int $ql, array $rows, ?int $topQl): ?string {
		$ranges = [];
		foreach ($rows as $row) {
			if ($row->role === RecipeItemRole::Result) {
				continue;
			}
			if ($ql >= $row->min_ql && $ql <= $row->max_ql) {
				return null;
			}
			$ranges[sprintf('%05d %05d', $row->min_ql, $row->max_ql)] = match (true) {
				$row->min_ql === $row->max_ql => (string)$row->min_ql,
				isset($topQl) && $row->max_ql >= $topQl => "{$row->min_ql}+",
				default => "{$row->min_ql}-{$row->max_ql}",
			};
		}
		if (!count($ranges)) {
			return null;
		}
		ksort($ranges);
		$ranges = array_values(array_unique($ranges));
		$last = array_pop($ranges);
		$text = match (count($ranges)) {
			0 => $last,
			1 => "{$ranges[0]} or {$last}",
			default => implode(', ', $ranges) . ", or {$last}",
		};
		return " (needs QL {$text})";
	}

	/** The recipe as it is in its file now, null if the file cannot be read or parsed */
	public function definition(int $id): null|RecipeDefinition|MetaRecipeDefinition {
		try {
			return (new RecipeParser())->parse($this->fs->read(self::path() . "{$id}.json"));
		} catch (FilesystemException | InvalidRecipeException $e) {
			$this->logger->error('Recipe {id} could not be read: {error}', [
				'id' => $id,
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return null;
		}
	}

	/**
	 * Find the recipes with an item of a dragged item's family (S1)
	 *
	 * @return array<int,string> The QL-NOTE of each hit that has one (S3), by recipe ID
	 */
	private function addItemSearch(QueryBuilder $query, PItem $item): array {
		$entry = $this->itemsController->findByPair($item->lowID, $item->highID)
			?? $this->itemsController->findById($item->lowID);
		$lowId = $entry->lowid ?? $item->lowID;
		$family = $this->lookup()->family($lowId);
		$ids = array_values(array_unique([$lowId, ...array_map(static fn (AODBEntry $member): int => $member->lowid, $family)]));
		$tops = array_map(static fn (AODBEntry $member): int => $member->highql, isset($entry) ? [$entry, ...$family] : $family);
		$topQl = count($tops) ? max($tops) : null;

		/** @var array<int,list<RecipeItemIndex>> */
		$hits = [];
		$rows = $this->db->table(RecipeItemIndex::getTable())
			->whereIn('item_id', $ids)
			->asObjArr(RecipeItemIndex::class);
		foreach ($rows as $row) {
			$hits[$row->recipe_id][] = $row;
		}
		$query->whereIn('id', array_keys($hits));

		$notes = [];
		foreach ($hits as $id => $matched) {
			$note = self::qlNote($item->ql, $matched, $topQl);
			if (isset($note)) {
				$notes[$id] = $note;
			}
		}
		return $notes;
	}

	/**
	 * Find the recipes that have every word of a search, case-insensitive, in
	 * their name, the names of their objects and NPCs, the names of their items,
	 * or of their items' families; a word starting with "-" must be in none of them
	 */
	private function addWordSearch(QueryBuilder $query, string $search): void {
		foreach (Safe::pregSplitNonEmpty('/\s+/', $search) as $word) {
			$exclude = str_starts_with($word, '-') && strlen($word) > 1;
			$pattern = '%' . ($exclude ? substr($word, 1) : $word) . '%';
			$matches = function (QueryBuilder $query) use ($pattern): void {
				$query->whereIlike('name', $pattern)
					->orWhereIn('id', $this->termMatches($pattern))
					->orWhereIn('id', $this->itemNameMatches($pattern))
					->orWhereIn('id', $this->familyNameMatches($pattern));
			};
			if ($exclude) {
				$query->whereNot($matches);
			} else {
				$query->where($matches);
			}
		}
	}

	/** The IDs of the recipes with an object or NPC whose name matches */
	private function termMatches(string $pattern): QueryBuilder {
		return $this->db->table(RecipeTerm::getTable())
			->whereIlike('term', $pattern)
			->select('recipe_id');
	}

	/** The IDs of the recipes with an item whose name matches */
	private function itemNameMatches(string $pattern): QueryBuilder {
		return $this->db->table(RecipeItemIndex::getTable(), 'ri')
			->join(AODBEntry::getTable(as: 'a'), 'a.lowid', 'ri.item_id')
			->where(static function (QueryBuilder $query) use ($pattern): void {
				$query->whereIlike('a.name', $pattern)
					->orWhereIlike('a.high_name', $pattern);
			})
			->select('ri.recipe_id');
	}

	/** The IDs of the recipes with an item whose family or one of its members has a matching name */
	private function familyNameMatches(string $pattern): QueryBuilder {
		return $this->db->table(RecipeItemIndex::getTable(), 'ri')
			->join(ItemGroup::getTable(as: 'g'), 'g.item_id', 'ri.item_id')
			->join(ItemGroup::getTable(as: 'm'), 'm.group_id', 'g.group_id')
			->join(AODBEntry::getTable(as: 'a'), 'a.lowid', 'm.item_id')
			->leftJoin(ItemGroupName::getTable(as: 'n'), 'n.group_id', 'g.group_id')
			->where(static function (QueryBuilder $query) use ($pattern): void {
				$query->whereIlike('a.name', $pattern)
					->orWhereIlike('a.high_name', $pattern)
					->orWhereIlike('n.name', $pattern);
			})
			->select('ri.recipe_id');
	}

	/** The Instruction Disc a search is: a dragged disc, or the full name of one */
	private function discOf(string $search): ?Disc {
		if (PItem::matches($search)) {
			return $this->discController->getDiscById((new PItem($search))->lowID);
		}
		foreach ($this->discController->getDiscsByName($search) as $disc) {
			if (strcasecmp($disc->disc_name, trim($search)) === 0) {
				return $disc;
			}
		}
		return null;
	}

	/**
	 * The RESULT-LINKS of the hits of a search (S6), if $character wants them
	 *
	 * @param list<Recipe> $hits
	 *
	 * @return array<int,InlineContent> by recipe ID
	 */
	private function resultLinks(array $hits, string $character): array {
		if (!$this->recipeConfigController->display($character)->searchResults) {
			return [];
		}
		$renderer = $this->renderer($character);
		$links = [];
		foreach ($hits as $hit) {
			$recipe = $hit->meta ? null : $this->definition($hit->id);
			$link = ($recipe instanceof RecipeDefinition) ? $renderer->resultLinks($recipe) : null;
			if (isset($link)) {
				$links[$hit->id] = $link;
			}
		}
		return $links;
	}

	private function find(int $id): ?Recipe {
		return $this->db->table(Recipe::getTable())->where('id', $id)->firstObj(Recipe::class);
	}

	/** The window of a recipe or meta recipe as $character wants it, null if its file cannot be read */
	private function window(Recipe $row, string $character): ?WindowBuilder {
		$recipe = $this->definition($row->id);
		if ($recipe instanceof RecipeDefinition) {
			return $this->renderer($character)->renderWindow($row->id, $recipe, $this->parentOf($row));
		}
		if ($recipe === null) {
			return null;
		}
		$parts = $this->db->table(Recipe::getTable())
			->where('part_of', $row->id)
			->orderBy('name')
			->asObjArr(Recipe::class);
		$incomplete = [];
		foreach ($parts as $part) {
			if ($this->isIncomplete($part)) {
				$incomplete[$part->id] = true;
			}
		}
		return $this->renderer()->renderMeta($row->id, $recipe, $this->parentOf($row), $parts, $incomplete);
	}

	private static function unreadable(int $id): Content {
		return B::format('Recipe <strong>{id}</strong> cannot be read.', id: $id);
	}

	private static function path(): string {
		return __DIR__ . '/recipes/';
	}

	private function parentOf(Recipe $row): ?Recipe {
		if ($row->part_of === null) {
			return null;
		}
		return $this->find($row->part_of);
	}

	/**
	 * Log every meta recipe reference that does not work: a part of a missing
	 * recipe or of one that is no meta recipe, a meta recipe without parts and items, and loops
	 */
	private function checkParts(): void {
		/** @var array<int,Recipe> */
		$recipes = $this->db->table(Recipe::getTable())->asObj(Recipe::class)->keyByInt('id')->toArray();
		$hasParts = [];

		$hasItems = [];
		foreach ($this->db->table(RecipeItemIndex::getTable())->select('recipe_id')->distinct()->pluckInts('recipe_id') as $id) {
			$hasItems[$id] = true;
		}
		foreach ($recipes as $id => $recipe) {
			if ($recipe->part_of === null) {
				continue;
			}
			$parent = $recipes[$recipe->part_of] ?? null;
			if ($parent === null || !$parent->meta) {
				$this->logger->error('Recipe {id} is part of {parent}, which is no meta recipe', ['id' => $id, 'parent' => $recipe->part_of]);
				continue;
			}
			$hasParts[$parent->id] = true;
			$seen = [$id => true];
			$up = $parent;
			while (isset($up)) {
				if (isset($seen[$up->id])) {
					$this->logger->error('Recipe {id} is part of itself', ['id' => $id]);
					break;
				}
				$seen[$up->id] = true;
				$up = isset($up->part_of) ? ($recipes[$up->part_of] ?? null) : null;
			}
		}
		foreach ($recipes as $id => $recipe) {
			if ($recipe->meta && !isset($hasParts[$id]) && !isset($hasItems[$id])) {
				$this->logger->error('Meta recipe {id} has no parts', ['id' => $id]);
			}
		}
	}

	/** The renderer for recipes as $character wants them, or as the bot's defaults say */
	private function renderer(?string $character=null): RecipeRenderer {
		return new RecipeRenderer(
			lookup: new CachingRecipeLookup($this->lookup()),
			parseNotes: $this->markup->parse(...),
			parseInline: $this->markup->inlineAoXml(...),
			check: $this->alwaysCheckRecipes,
			display: $this->recipeConfigController->display($character ?? ''),
		);
	}

	private function lookup(): DbRecipeLookup {
		return new DbRecipeLookup($this->db, $this->itemsController);
	}

	/** Whether to flag a recipe as leaving something open: only with the alwaysCheckRecipes setting */
	private function isIncomplete(Recipe $row): bool {
		return $this->alwaysCheckRecipes && !$row->complete;
	}

	/**
	 * Load item_sources.json into its table, replacing what was there
	 *
	 * A file that does not follow the format is logged as an error and the
	 * table is kept as it is; items that are not in the item database are
	 * logged as a warning and stored anyway.
	 */
	private function loadItemSources(): void {
		$file = __DIR__ . '/' . self::ITEM_SOURCES_FILE;
		try {
			$json = $this->fs->read($file);
			$entries = (new RecipeParser())->parseItemSources($json);
		} catch (FilesystemException | InvalidRecipeException $e) {
			$this->logger->error('{file} could not be loaded: {error}', [
				'file' => self::ITEM_SOURCES_FILE,
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		}

		/** @var list<mixed> the entries as they are in the file, parsed above */
		$raw = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
		$checker = new RecipeItemChecker(
			$this->itemsController->findByPair(...),
			$this->itemsController->findById(...),
			$this->lookup()->family(...),
		);
		$rows = [];
		foreach ($entries as $i => $entry) {
			foreach ($checker->sourceProblems($entry) as $problem) {
				$this->logger->warning('{file} [{index}]: {problem}', ['file' => self::ITEM_SOURCES_FILE, 'index' => $i, 'problem' => $problem]);
			}
			$rows[] = [
				'low_id' => $entry->lowId,
				'high_id' => $entry->highId,
				'sources' => json_encode($raw[$i], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
			];
		}
		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(RecipeItemSources::getTable())->truncate();
			$this->db->table(RecipeItemSources::getTable())->chunkInsert($rows);
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();
	}

	/**
	 * Load the recipe files that are new or changed since they were loaded
	 *
	 * The files are read and checked first, then everything is stored in one
	 * transaction. A recipe that does not follow the format is skipped and
	 * logged, a recipe whose items are not in the item database is stored with
	 * a warning. If storing fails, nothing is stored and it is logged. Recipes
	 * whose file is gone are removed. Only *.json files are recipes.
	 */
	private function loadRecipes(): void {
		$this->loadItemSources();
		try {
			$fileNames = $this->fs->listFiles(self::path());
		} catch (FilesystemException $e) {
			throw new Exception("Could not open '" . self::path() . "' for loading recipes: " . $e->getMessage(), 0, $e);
		}

		/** @var array<int,int> the date of every stored recipe, by ID */
		$dates = $this->db->table(Recipe::getTable())->asObj(Recipe::class)
			->keyByInt('id')
			->map(static fn (Recipe $recipe): int => $recipe->date)
			->toArray();

		/** @var array<int,array{string,int}> file name and date of the new and changed recipes, by ID */
		$changed = [];
		$files = [];
		foreach ($fileNames as $fileName) {
			if (!count($args = Safe::pregMatch('/^(\d+)\.json$/', $fileName))) {
				continue;
			}
			$id = (int)$args[1];
			$files[$id] = true;
			$date = $this->fs->getModificationTime(self::path() . $fileName);
			if (($dates[$id] ?? null) !== $date) {
				$changed[$id] = [$fileName, $date];
			}
		}
		$removed = array_keys(array_diff_key($dates, $files));
		if (!count($changed) && !count($removed)) {
			return;
		}

		$start = microtime(true);
		$this->logger->notice('Importing {count} new or changed recipes...', ['count' => count($changed)]);

		/** @var array<int,RecipeDefinition|MetaRecipeDefinition> the new and changed recipes that follow the format, by ID */
		$definitions = [];
		foreach ($changed as $id => [$fileName]) {
			try {
				$definitions[$id] = (new RecipeParser())->parse($this->fs->read(self::path() . $fileName));
			} catch (FilesystemException | InvalidRecipeException $e) {
				$this->logger->error('Recipe {file} could not be loaded: {error}', [
					'file' => $fileName,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
			}
		}
		$read = microtime(true);

		$items = $this->snapshot($definitions);
		$checker = new RecipeItemChecker($items->findByPair(...), $items->findById(...), $items->family(...));
		$recipes = [];
		$index = [];
		$terms = [];
		foreach ($definitions as $id => $definition) {
			[$fileName, $date] = $changed[$id];
			foreach ($checker->problems($definition) as $problem) {
				$this->logger->warning('Recipe {file}: {problem}', [
					'file' => $fileName,
					'problem' => $problem,
				]);
			}
			$recipes[] = [
				'id' => $id,
				'name' => $definition->name,
				'author' => $definition->author ?? '',
				'date' => $date,
				'meta' => !($definition instanceof RecipeDefinition),
				'complete' => !($definition instanceof RecipeDefinition) || RecipeCompleteness::of($definition)->isComplete(),
				'part_of' => $definition->partOf,
			];
			foreach (self::indexRows($id, $definition) as $row) {
				$index[] = [
					'recipe_id' => $row->recipe_id,
					'item_id' => $row->item_id,
					'role' => $row->role->value,
					'min_ql' => $row->min_ql,
					'max_ql' => $row->max_ql,
				];
			}
			foreach (self::terms($id, $definition) as $term) {
				$terms[] = ['recipe_id' => $term->recipe_id, 'term' => $term->term];
			}
		}
		$checked = microtime(true);

		$this->db->awaitBeginTransaction();
		try {
			foreach (array_chunk([...array_keys($definitions), ...$removed], 1_000) as $ids) {
				$this->db->table(Recipe::getTable())->whereIn('id', $ids)->delete();
				$this->db->table(RecipeItemIndex::getTable())->whereIn('recipe_id', $ids)->delete();
				$this->db->table(RecipeTerm::getTable())->whereIn('recipe_id', $ids)->delete();
			}
			$this->db->table(Recipe::getTable())->chunkInsert($recipes);
			$this->db->table(RecipeItemIndex::getTable())->chunkInsert($index);
			$this->db->table(RecipeTerm::getTable())->chunkInsert($terms);
		} catch (QueryException $e) {
			$this->db->rollback();
			$this->logger->error('The recipes could not be stored, keeping the ones stored before: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();
		$end = microtime(true);
		$this->logger->notice(
			'Imported {imported} of {count} new or changed recipes in {duration}s '.
			'(reading {reading}s, checking {checking}s, storing {storing}s), removed {removed} whose files are gone',
			[
				'imported' => count($definitions),
				'count' => count($changed),
				'duration' => number_format($end - $start, 1),
				'reading' => number_format($read - $start, 1),
				'checking' => number_format($checked - $read, 1),
				'storing' => number_format($end - $checked, 1),
				'removed' => count($removed),
			]
		);
		$this->checkParts();
	}

	/**
	 * The items of some recipes with all members of their families, in a few queries
	 *
	 * @param array<int,RecipeDefinition|MetaRecipeDefinition> $definitions
	 */
	private function snapshot(array $definitions): ItemSnapshot {
		$lowIds = [];
		foreach ($definitions as $definition) {
			foreach ($definition->items as $ref) {
				if ($ref instanceof ItemRef) {
					$lowIds[$ref->lowId] = $ref->lowId;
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
		return new ItemSnapshot($items, $groups, $members, $this->itemsController->findById(...));
	}
}
