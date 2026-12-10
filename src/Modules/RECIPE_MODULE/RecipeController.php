<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Amp\File\FilesystemException;
use AO\Markup\{Build as B, Document};
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Events\ConnectEvent,
	Exceptions\UserException,
	Filesystem,
	Markup,
	ModuleInstance,
	ParamClass\PItem,
	QueryBuilder,
	Safe,
	Text,
	Types\AccessLevel,
	Types\Status,
};
use Nadybot\Modules\ITEMS_MODULE\{
	AODBEntry,
	ItemsController,
	ItemsImportedEvent,
};
use Nadybot\Modules\RECIPE_MODULE\Format\{
	InvalidRecipeException,
	ItemRef,
	ItemSources,
	MetaRecipeDefinition,
	NpcRef,
	QlResolver,
	RecipeDefinition,
	RecipeItemChecker,
	RecipeParser,
	WorldObjectRef,
};
use Psr\Log\LoggerInterface;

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
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Logger]
	private LoggerInterface $logger;

	private string $path;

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
		/** @var ?Recipe */
		$row = $this->db->table(Recipe::getTable())->where('id', $id)->firstObj(Recipe::class);

		if ($row === null) {
			$context->reply(B::format('Could not find recipe with id <strong>{id}</strong>.', id: $id));
			return;
		}
		$context->reply($this->createRecipeBlob($row));
	}

	/** Show a recipe for a QL of its result, with the QLs and skill values that follow */
	#[NCA\HandlesCommand('recipe')]
	public function recipeShowQlCommand(CmdContext $context, int $id, int $ql): void {
		/** @var ?Recipe */
		$row = $this->db->table(Recipe::getTable())->where('id', $id)->firstObj(Recipe::class);

		if ($row === null) {
			$context->reply(B::format('Could not find recipe with id <strong>{id}</strong>.', id: $id));
			return;
		}
		if ($row->format !== RecipeFileFormat::Json) {
			$context->reply(B::format('Recipe <strong>{id}</strong> cannot be shown for a QL.', id: $id));
			return;
		}
		$recipe = (new RecipeParser())->parseRecipe($row->recipe);
		foreach ($recipe->itemRoles() as $alias => $role) {
			$ref = $recipe->items[$alias];
			if ($role !== RecipeItemRole::Result || !($ref instanceof ItemRef)) {
				continue;
			}
			if ($ql < $ref->lowestQl() || $ql > $ref->highestQl()) {
				$context->reply(B::format(
					'{name} exists in QL <strong>{low}</strong>-<strong>{high}</strong>, not in QL <strong>{ql}</strong>.',
					name: $row->name,
					low: $ref->lowestQl(),
					high: $ref->highestQl(),
					ql: $ql,
				));
				return;
			}
		}
		$qls = QlResolver::resolve($recipe, $ql);
		$context->reply($this->renderer()->render($row->id, $recipe, $this->parentOf($row), $qls)->asDocument());
	}

	/** Search for a recipe */
	#[NCA\HandlesCommand('recipe')]
	public function recipeSearchCommand(CmdContext $context, string $search): void {
		$query = $this->db->table(Recipe::getTable())
			->orderBy('name');
		if (PItem::matches($search)) {
			$item = new PItem($search);
			$search = $item->name;
			$this->addItemSearch($query, $item);
		} else {
			$this->db->addWhereFromParams($query, explode(' ', $search), 'search');
		}

		$data = $query->asObjArr(Recipe::class);

		$count = count($data);

		if ($count === 0) {
			$context->reply(B::text('Could not find any recipes matching your search criteria.'));
			return;
		}
		if ($count === 1) {
			$context->reply($this->createRecipeBlob($data[0]));
			return;
		}
		$blob = "<header2>Recipes containing \"{$search}\"<end>\n";
		foreach ($data as $row) {
			$blob .= '<tab>' . Text::makeChatcmd($row->name, "/tell <myname> recipe {$row->id}") . "\n";
		}

		$msg = Text::makeBlob("Recipes matching '{$search}' ({$count})", $blob);

		$context->reply($msg);
	}

	public function formatRecipeText(string $input): string {
		$input = str_replace('\\n', "\n", $input);
		$input = Safe::pregReplaceCallback('/#L "([^"]+)" "([0-9]+)"/', $this->replaceItem(...), $input);
		$input = Safe::pregReplace('/#L "([^"]+)" "([^"]+)"/', "<a href='chatcmd://\\2'>\\1</a>", $input);

		// we can't use <myname> in the SQL since that will get converted on load,
		// and we need to wait to convert until display time due to the possibility
		// of several bots sharing the same db
		$input = str_replace('{myname}', '<myname>', $input);

		return $input;
	}

	public function createRecipeBlob(Recipe $row): string|Document {
		if ($row->format === RecipeFileFormat::Json) {
			$recipe = (new RecipeParser())->parseRecipe($row->recipe);
			return $this->renderer()->render($row->id, $recipe, $this->parentOf($row))->asDocument();
		}
		if ($row->format === RecipeFileFormat::Meta) {
			$meta = (new RecipeParser())->parse($row->recipe);
			assert($meta instanceof MetaRecipeDefinition);
			$parts = $this->db->table(Recipe::getTable())
				->where('part_of', $row->id)
				->orderBy('name')
				->asObjArr(Recipe::class);
			return $this->renderer()->renderMeta($row->id, $meta, $this->parentOf($row), $parts)->asDocument();
		}
		$recipeName = $row->name;
		$author = ($row->author === '') ? 'Unknown' : $row->author;

		$recipeText = "Recipe Id: <highlight>{$row->id}<end>\n";
		$recipeText .= "Author: <highlight>{$author}<end>\n\n";
		$recipeText .= $this->formatRecipeText($row->recipe);

		return Text::makeBlob("Recipe for {$recipeName}", $recipeText);
	}

	/**
	 * The lower-case text that a word search looks in: the recipe's name, the names of
	 * its items and the names of its objects and NPCs
	 *
	 * @param callable(int):?AODBEntry $findItem
	 */
	public static function searchText(RecipeDefinition|MetaRecipeDefinition $recipe, callable $findItem): string {
		$names = [$recipe->name];
		foreach ($recipe->items as $ref) {
			if (!($ref instanceof ItemRef)) {
				$names[] = $ref->name;
				continue;
			}
			$entry = $findItem($ref->lowId);
			if ($entry === null || $entry->lowid !== $ref->lowId) {
				continue;
			}
			$names[] = $entry->name;
			if (isset($entry->high_name) && $entry->high_name !== $entry->name) {
				$names[] = $entry->high_name;
			}
		}
		return mb_strtolower(implode("\n", array_unique($names)));
	}

	/**
	 * The rows of the item index for a recipe: its low and high IDs with their role
	 *
	 * @return list<RecipeItemIndex>
	 */
	public static function indexRows(int $id, RecipeDefinition|MetaRecipeDefinition $recipe): array {
		$rows = [];
		$roles = ($recipe instanceof RecipeDefinition)
			? $recipe->itemRoles()
			: array_map(
				static fn (ItemRef $ref): RecipeItemRole => RecipeItemRole::Related,
				array_filter($recipe->items, static fn (ItemRef|WorldObjectRef|NpcRef $ref): bool => $ref instanceof ItemRef),
			);
		foreach ($roles as $alias => $role) {
			$ref = $recipe->items[$alias];
			assert($ref instanceof ItemRef);
			foreach (array_unique([$ref->lowId, $ref->highId]) as $itemId) {
				$rows["{$itemId}/{$role->value}"] = new RecipeItemIndex(recipe_id: $id, item_id: $itemId, role: $role);
			}
		}
		return array_values($rows);
	}

	/**
	 * Find recipes with a dragged item: JSON recipes through the item index,
	 * text recipes by the item's ID or name in their text
	 */
	private function addItemSearch(QueryBuilder $query, PItem $item): void {
		$recipeIds = $this->db->table(RecipeItemIndex::getTable())
			->whereIn('item_id', array_values(array_unique([$item->lowID, $item->highID])))
			->select('recipe_id');
		$query->where(static function (QueryBuilder $query) use ($recipeIds, $item): void {
			$query->where(static function (QueryBuilder $query) use ($recipeIds): void {
				$query->whereIn('format', [RecipeFileFormat::Json->value, RecipeFileFormat::Meta->value])
					->whereIn('id', $recipeIds);
			})->orWhere(static function (QueryBuilder $query) use ($item): void {
				$query->where('format', RecipeFileFormat::Text->value)
					->where(static function (QueryBuilder $query) use ($item): void {
						$query->whereIlike('recipe', "%{$item->lowID}%")
							->orWhereIlike('recipe', "%{$item->name}%");
					});
			});
		});
	}

	private function parentOf(Recipe $row): ?Recipe {
		if ($row->part_of === null) {
			return null;
		}
		return $this->db->table(Recipe::getTable())->where('id', $row->part_of)->firstObj(Recipe::class);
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
			if ($parent === null || $parent->format !== RecipeFileFormat::Meta) {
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
			if ($recipe->format === RecipeFileFormat::Meta && !isset($hasParts[$id]) && !isset($hasItems[$id])) {
				$this->logger->error('Meta recipe {id} has no parts', ['id' => $id]);
			}
		}
	}

	private function renderer(): RecipeRenderer {
		return new RecipeRenderer(
			$this->itemsController->findById(...),
			$this->markup->parse(...),
			$this->findSources(...),
			$this->markup->inlineAoXml(...),
			$this->findMakers(...),
		);
	}

	/**
	 * The IDs of the recipes that make the item with this low ID as what they make
	 *
	 * @return list<int>
	 */
	private function findMakers(int $lowId): array {
		return $this->db->table(RecipeItemIndex::getTable())
			->where('item_id', $lowId)
			->where('role', RecipeItemRole::Result->value)
			->orderBy('recipe_id')
			->pluckInts('recipe_id')
			->toList();
	}

	/** Where to get the item with this low ID, null if the item sources do not say */
	private function findSources(int $lowId): ?ItemSources {
		$row = $this->db->table(RecipeItemSources::getTable())
			->where('low_id', $lowId)
			->firstObj(RecipeItemSources::class);
		if ($row === null) {
			return null;
		}
		try {
			return (new RecipeParser())->parseItemSourcesEntry($row->sources);
		} catch (InvalidRecipeException) {
			return null;
		}
	}

	/**
	 * Load item_sources.json into its table, replacing what was there
	 *
	 * A file that does not follow the format is logged as an error and the
	 * table is kept as it is; items that are not in the item database are
	 * logged as a warning and stored anyway.
	 */
	private function loadItemSources(): void {
		$file = __DIR__ . '/item_sources.json';
		try {
			$json = $this->fs->read($file);
			$entries = (new RecipeParser())->parseItemSources($json);
		} catch (FilesystemException | InvalidRecipeException $e) {
			$this->logger->error('The item sources could not be loaded: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		}

		/** @var list<mixed> the entries as they are in the file, parsed above */
		$raw = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
		$checker = new RecipeItemChecker($this->itemsController->findById(...));
		$this->db->table(RecipeItemSources::getTable())->truncate();
		foreach ($entries as $i => $entry) {
			foreach ($checker->sourceProblems($entry) as $problem) {
				$this->logger->warning('Item sources [{index}]: {problem}', ['index' => $i, 'problem' => $problem]);
			}
			$this->db->insert(new RecipeItemSources(
				low_id: $entry->lowId,
				high_id: $entry->highId,
				sources: json_encode($raw[$i], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
			));
		}
	}

	/**
	 * Load the recipe files that are new or changed since they were loaded
	 *
	 * A text recipe whose file is broken is skipped and logged, as is a JSON
	 * recipe that does not follow the format. A JSON recipe whose items are not
	 * in the item database is stored with a warning. Recipes whose file is
	 * gone are removed.
	 */
	private function loadRecipes(): void {
		$this->loadItemSources();
		$this->path = __DIR__ . '/recipes/';
		try {
			$fileNames = $this->fs->listFiles($this->path);
		} catch (FilesystemException $e) {
			throw new Exception("Could not open '{$this->path}' for loading recipes: " . $e->getMessage(), 0, $e);
		}

		$recipes = $this->db->table(Recipe::getTable())->asObj(Recipe::class)->keyByInt('id')->toArray();
		$files = [];
		foreach ($fileNames as $fileName) {
			if (!count($args = Safe::pregMatch("/^(\d+)\.(txt|json)$/", $fileName))) {
				continue;
			}
			$id = (int)$args[1];
			$files[$id] = true;
			if (isset($recipes[$id])) {
				if (($this->fs->getModificationTime($this->path . $fileName)) === $recipes[$id]->date) {
					continue;
				}
			}
			try {
				$recipe = ($args[2] === 'txt')
					? $this->parseTextFile($id, $fileName)
					: $this->parseJSONFile($id, $fileName);
			} catch (UserException | InvalidRecipeException $e) {
				$this->logger->error('Recipe {file} could not be loaded: {error}', [
					'file' => $fileName,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
				continue;
			}
			if (isset($recipes[$id])) {
				$this->db->update($recipe);
			} else {
				$this->db->insert($recipe);
			}
			$recipes[$id] = $recipe;
		}
		$removed = array_keys(array_diff_key($recipes, $files));
		if (count($removed)) {
			$this->db->table(Recipe::getTable())->whereIn('id', $removed)->delete();
			$this->db->table(RecipeItemIndex::getTable())->whereIn('recipe_id', $removed)->delete();
			$this->logger->notice('Removed {count} recipes whose files are gone', ['count' => count($removed)]);
		}
		$this->checkParts();
	}

	/** @throws UserException */
	private function parseTextFile(int $id, string $fileName): Recipe {
		/** @psalm-var non-empty-list<string> */
		$lines = explode("\n", $this->fs->read($this->path . $fileName));
		$nameLine = trim(array_shift($lines));
		if (!count($lines)) {
			throw new UserException('Broken recipe data');
		}
		$authorLine = trim(array_shift($lines));
		$name = (strlen($nameLine) > 6) ? substr($nameLine, 6) : 'Unknown';
		$text = implode("\n", $lines);
		return new Recipe(
			id: $id,
			name: $name,
			author: (strlen($authorLine) > 8) ? substr($authorLine, 8) : 'Unknown',
			recipe: $text,
			date: $this->fs->getModificationTime($this->path . $fileName),
			format: RecipeFileFormat::Text,
			search: mb_strtolower($name . "\n" . strip_tags($text)),
		);
	}

	/** @throws InvalidRecipeException */
	private function parseJSONFile(int $id, string $fileName): Recipe {
		$json = $this->fs->read($this->path . $fileName);
		$definition = (new RecipeParser())->parse($json);
		$findItem = $this->itemsController->findById(...);
		foreach ((new RecipeItemChecker($findItem))->problems($definition) as $problem) {
			$this->logger->warning('Recipe {file}: {problem}', [
				'file' => $fileName,
				'problem' => $problem,
			]);
		}

		$this->db->table(RecipeItemIndex::getTable())->where('recipe_id', $id)->delete();
		foreach (self::indexRows($id, $definition) as $row) {
			$this->db->insert($row);
		}
		return new Recipe(
			id: $id,
			name: $definition->name,
			author: $definition->author ?? '',
			recipe: $json,
			date: $this->fs->getModificationTime($this->path . $fileName),
			format: ($definition instanceof MetaRecipeDefinition) ? RecipeFileFormat::Meta : RecipeFileFormat::Json,
			search: self::searchText($definition, $findItem),
			part_of: $definition->partOf,
		);
	}

	/**
	 * @param string[] $arr
	 *
	 * @psalm-assert list{string,numeric-string,string} $arr
	 */
	private function replaceItem(array $arr): string {
		$id = (int)$arr[2];
		$row = $this->itemsController->findById($id);
		if ($row !== null) {
			$output = $row->getLink(ql: $row->highql);
		} else {
			$output = "#L \"{$arr[1]}\" \"/tell <myname> itemid {$arr[2]}\"";
		}
		return $output;
	}
}
