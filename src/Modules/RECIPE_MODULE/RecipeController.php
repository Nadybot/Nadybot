<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\WindowBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Events\ConnectEvent,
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
	RecipeDefinition,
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
	/** Always report and flag incomplete/missing data for recipes */
	#[NCA\Setting\Boolean]
	public bool $alwaysCheckRecipes = false;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private RecipeDataController $recipeDataController;

	#[NCA\Inject]
	private DiscController $discController;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private RecipeConfigController $recipeConfigController;

	#[NCA\Logger]
	private LoggerInterface $logger;

	/**
	 * Imports the recipes when the bot connects
	 *
	 * The import warns about items it does not know, so the recipe data is
	 * only imported once the item data is there: without it, the item import
	 * imports the recipes when it is done.
	 */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function connectEvent(ConnectEvent $event): void {
		if (!$this->db->table(AODBEntry::getTable())->exists()) {
			$this->logger->notice('No item data yet, the recipes load after the item import');
			return;
		}
		$this->recipeDataController->importIfEmpty();
	}

	/** Imports the recipes once the item data is imported */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function itemsImportedEvent(ItemsImportedEvent $event): void {
		$this->recipeDataController->importIfEmpty();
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
		$context->reply($this->atQl($row, $ql, $context->char->name));
	}

	/** Search for recipes with a dragged item; an Instruction Disc shows what it turns into, like !disc */
	#[NCA\HandlesCommand('recipe')]
	public function recipeItemCommand(CmdContext $context, PItem $item): void {
		$this->searchRecipe($context, $item);
	}

	/**
	 * Search for a recipe, optionally for a QL of its result; the full name of
	 * an Instruction Disc shows what it turns into, like !disc
	 */
	#[NCA\HandlesCommand('recipe')]
	#[NCA\Help\Example('recipe Jealousy Augmented')]
	#[NCA\Help\Example('recipe Jealousy Augmented 20')]
	public function recipeSearchCommand(
		CmdContext $context,
		#[NCA\Parameter\NonGreedy] string $search,
		?int $ql,
	): void {
		if (isset($ql)) {
			$text = "{$search} {$ql}";
			if ($this->discOf($text) !== null || self::isNumberOfName($search, $ql, $this->namesWithNumber($search, $ql))) {
				$search = $text;
				$ql = null;
			}
		}
		$this->searchRecipe($context, $search, $ql);
	}

	/**
	 * Whether the number at the end of a search is part of a name and not a QL
	 * (S7): in one of the names, it directly follows the last word before it
	 *
	 * @param string       $search The search without the number
	 * @param list<string> $names
	 */
	public static function isNumberOfName(string $search, int $number, array $names): bool {
		$regexp = '/(?<![\pL\pN])' . preg_quote(self::lastWord($search), '/') . "\\s+{$number}(?![\\pL\\pN])/iu";
		foreach ($names as $name) {
			if (Safe::pregMatch($regexp, $name) !== []) {
				return true;
			}
		}
		return false;
	}

	/** The QL-LIMIT of a hit of a search with a QL (S9): null if the recipe can be made in that QL */
	public static function qlLimit(RecipeDefinition $recipe, int $ql): ?string {
		$ref = $recipe->resultNotIn($ql);
		return isset($ref) ? " (only QL {$ref->qlRange()})" : null;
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
		$row = $this->find($id);
		return isset($row) ? $this->parse($row) : null;
	}

	/** The recipe of a row, null if it cannot be parsed */
	private function parse(Recipe $row): null|RecipeDefinition|MetaRecipeDefinition {
		try {
			return (new RecipeParser())->parse($row->definition);
		} catch (InvalidRecipeException $e) {
			$this->logger->error('Recipe {id} could not be read: {error}', [
				'id' => $row->id,
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return null;
		}
	}

	/** The last word of a text */
	private static function lastWord(string $text): string {
		$words = Safe::pregSplitNonEmpty('/\s+/', $text);
		return array_pop($words) ?? '';
	}

	/**
	 * All names a word search looks at that have the last word of $search
	 * followed by something that starts with $number
	 *
	 * @return list<string>
	 */
	private function namesWithNumber(string $search, int $number): array {
		$pattern = '%' . self::lastWord($search) . " {$number}%";
		$names = $this->db->table(Recipe::getTable())->whereIlike('name', $pattern)->pluckStrings('name')->toList();
		$names = [...$names, ...$this->termMatches($pattern)->select('term')->pluckStrings('term')->toList()];
		foreach (['a.name', 'a.high_name'] as $column) {
			$names = [...$names, ...$this->itemNameMatches($pattern)->select($column)->distinct()->pluckStrings($column)->toList()];
		}
		foreach (['a.name', 'a.high_name', 'n.name'] as $column) {
			$names = [...$names, ...$this->familyNameMatches($pattern)->select($column)->distinct()->pluckStrings($column)->toList()];
		}
		return array_values(array_unique($names));
	}

	/** The reply with a recipe for a QL of its result */
	private function atQl(Recipe $row, int $ql, string $character, ?InlineContent $results=null): Content {
		if ($row->meta) {
			return B::format('Recipe <strong>{id}</strong> cannot be shown for a QL.', id: $row->id);
		}
		$recipe = $this->parse($row);
		if (!($recipe instanceof RecipeDefinition)) {
			return self::unreadable($row->id);
		}
		return $this->renderer($character)
			->render($row->id, $recipe, $this->parentOf($row), QlResolver::resolve($recipe, $ql), results: $results);
	}

	/** @param ?int $ql The QL to show the recipes for, only for a search with words */
	private function searchRecipe(CmdContext $context, string|PItem $search, ?int $ql=null): void {
		$disc = $this->discOf($search);
		if (isset($disc)) {
			$this->discController->discCommand($context, $disc);
			return;
		}
		$query = $this->db->table(Recipe::getTable())->orderBy('name');

		/** @var array<int,string> */
		$notes = [];
		if ($search instanceof PItem) {
			$item = $search;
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
		$results = $this->resultLinks($data, $context->char->name, $ql);
		if ($count === 1) {
			$hit = $data[0];
			if (isset($ql)) {
				$context->reply($this->atQl($hit, $ql, $context->char->name, $results[$hit->id] ?? null));
				return;
			}
			$window = $this->window($hit, $context->char->name);
			$note = $notes[$hit->id] ?? null;
			$context->reply(isset($window) ? B::document($window->link(), $note, $results[$hit->id] ?? null) : self::unreadable($hit->id));
			return;
		}
		$list = B::ul();
		foreach ($data as $row) {
			$command = "recipe {$row->id}";
			$recipe = (isset($ql) && !$row->meta) ? $this->parse($row) : null;
			if (isset($ql) && ($recipe instanceof RecipeDefinition)) {
				$limit = self::qlLimit($recipe, $ql);
				if (isset($limit)) {
					$notes[$row->id] = $limit;
				} else {
					$command .= " {$ql}";
				}
			}
			$list->addItem(B::text(
				B::cmd($command, $row->name),
				$notes[$row->id] ?? null,
				$results[$row->id] ?? null,
				$this->isIncomplete($row) ? RecipeRenderer::incomplete() : null,
			));
		}
		$atQl = isset($ql) ? " in QL {$ql}" : '';
		$context->reply(
			B::window("Recipes matching '{$search}'{$atQl} ({$count})")
				->add(B::section("Recipes containing \"{$search}\"{$atQl}")->add($list))
				->asDocument()
		);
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
	private function discOf(string|PItem $search): ?Disc {
		if ($search instanceof PItem) {
			return $this->discController->getDiscById($search->lowID);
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
	 * @param ?int         $ql   The QL of the search, if any
	 *
	 * @return array<int,InlineContent> by recipe ID
	 */
	private function resultLinks(array $hits, string $character, ?int $ql=null): array {
		if (!$this->recipeConfigController->display($character)->searchResults) {
			return [];
		}
		$renderer = $this->renderer($character);
		$links = [];
		foreach ($hits as $hit) {
			$recipe = $hit->meta ? null : $this->parse($hit);
			$link = ($recipe instanceof RecipeDefinition) ? $renderer->resultLinks($recipe, $ql) : null;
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
		$recipe = $this->parse($row);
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

	private function parentOf(Recipe $row): ?Recipe {
		if ($row->part_of === null) {
			return null;
		}
		return $this->find($row->part_of);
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
}
