<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\InlineBlockBuilder;
use AO\Markup\Node\Align;
use BackedEnum;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	QueryBuilder,
	Safe,
	Types\AccessLevel,
	Types\Bitfield,
	Types\Skill,
};
use Psr\Log\LoggerInterface;

#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Items'),
	NCA\DefineCommand(
		command: 'items',
		accessLevel: AccessLevel::Guest,
		description: 'Searches for an item using the default items db',
		alias: 'i'
	),
	NCA\DefineCommand(
		command: 'itemid',
		accessLevel: AccessLevel::Guest,
		description: 'Searches for an item by id',
	),
	NCA\DefineCommand(
		command: 'id',
		accessLevel: AccessLevel::Guest,
		description: 'Searches for an itemid by name',
	),
]
class ItemsController extends ModuleInstance {
	/** Number of items shown on the list */
	#[NCA\Setting\Number(options: [30, 40, 50, 60])]
	public int $maxitems = 40;

	/** Exclude GM-only items and items which are not in the game */
	#[NCA\Setting\Boolean]
	public bool $onlyItemsInGame = true;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemDataController $itemDataController;

	/**
	 * Search for an item by name, optionally in a specific QL.
	 * You can also use '-&lt;search&gt;' to exclude those matching the term
	 * and prefix your search with * to include items not in game/gm-only.
	 */
	#[NCA\HandlesCommand('items')]
	#[NCA\Help\Example('items first tier nano')]
	#[NCA\Help\Example('items 133 first tier nano')]
	#[NCA\Help\Example('items panther -ofab')]
	#[NCA\Help\Example('items *ebony figurine')]
	public function itemsCommand(CmdContext $context, ?int $ql, string $search): void {
		$msg = $this->findItems($ql, $search);
		$context->reply($msg);
	}

	/** Show information about an item id */
	#[NCA\HandlesCommand('itemid')]
	#[NCA\Help\Example('itemid 244718', 'Show Burden of Competence')]
	public function itemIdCommand(CmdContext $context, int $id): void {
		$row = $this->findById($id);
		if ($row === null) {
			$context->reply(B::formatError('No item found with id <strong>{id}</strong>.', id: $id));
			return;
		}
		$fields = B::dl();
		foreach (get_object_vars($row) as $key => $value) {
			// @phpstan-ignore-next-line
			if (!is_string($key) || $key === 'numExactMatches') {
				continue;
			}
			$key = str_replace('_', ' ', $key);
			if ($value instanceof BackedEnum) {
				$fields->addField($key, $value->name);
			} elseif ($value instanceof Bitfield) {
				$fields->addField($key, $value->toInt() === 0 ? '<none>' : (string)$value);
			} elseif ($key === 'icon' && is_int($value) && $value > 0) {
				$fields->addField($key, B::text($value, ' (', $row->iconImage(), ')'));
			} elseif (is_bool($value)) {
				$fields->addField($key, $value ? 'yes' : 'no');
			} else {
				$fields->addField($key, is_scalar($value) ? (string)$value : '<empty>');
			}
		}
		$ql = $row->highql;
		if ($row->lowid === $id) {
			$ql = $row->lowql;
		}
		$row = ItemSearchResult::fromItem($row->atQL($ql));
		$window = B::window("Details about item ID {$id}")
			->add($fields, ...$this->formatSearchResults([$row], null, true));
		$context->reply(B::document(B::format(
			'Details about item ID {id} ({name})',
			id: $window->link((string)$id),
			name: $row->name,
		)));
	}

	/**
	 * Find an item by a single ID, which can be its low or high ID
	 *
	 * Two rows of the item database can match: one with the ID as its low ID,
	 * one with it as the high ID. The low ID wins, as an arbitrary order over
	 * their union returns an unpredictable one.
	 */
	public function findById(int $id): ?AODBEntry {
		$entry = $this->db->table(AODBEntry::getTable())
			->where('lowid', $id)
			->firstObj(AODBEntry::class);
		if ($entry !== null) {
			return $entry;
		}
		return $this->db->table(AODBEntry::getTable())
			->where('highid', $id)
			->firstObj(AODBEntry::class);
	}

	/** Find the item that exists in exactly this low and high ID, e.g. an item of a recipe */
	public function findByPair(int $lowId, int $highId): ?AODBEntry {
		return $this->db->table(AODBEntry::getTable())
			->where('lowid', $lowId)
			->where('highid', $highId)
			->firstObj(AODBEntry::class);
	}

	/**
	 * Get 1 or more items by their IDs
	 *
	 * @return Collection<int,AODBEntry>
	 */
	public function getByIDs(int ...$ids): Collection {
		return $this->db->table(AODBEntry::getTable())
			->whereIn('lowid', $ids)
			->union(
				$this->db->table(AODBEntry::getTable())
					->whereIn('highid', $ids)
			)
			->asObj(AODBEntry::class);
	}

	/**
	 * Get 1 or more items by their names
	 *
	 * @return Collection<int,AODBEntry>
	 */
	public function getByNames(string ...$names): Collection {
		return $this->db->table(AODBEntry::getTable())
			->whereIn('name', $names)
			->asObj(AODBEntry::class);
	}

	/**
	 * Get 1 or more items by a name search
	 *
	 * @return Collection<int,AODBEntry>
	 */
	public function getBySearch(string $search, ?int $ql=null): Collection {
		$query = $this->db->table(AODBEntry::getTable());
		$tmp = explode(' ', $search);
		$this->db->addWhereFromParams($query, $tmp, 'name');

		if ($ql !== null) {
			$query->where('a.lowql', '<=', $ql)
				->where('a.highql', '>=', $ql);
		}
		return $query->asObj(AODBEntry::class);
	}

	/** Search the item id of an item */
	#[NCA\HandlesCommand('id')]
	public function idCommand(CmdContext $context, string $search): void {
		$query = $this->db->table(AODBEntry::getTable(), 'a')
			->leftJoin(ItemGroup::getTable(as: 'g'), 'g.item_id', 'a.lowid')
			->leftJoin(ItemGroupName::getTable(as: 'gn'), 'g.group_id', 'gn.group_id')
			->orderByColFunc('COALESCE', ['gn.name', 'a.name'])
			->orderBy('a.lowql')
			->select('a.*')
			->limit($this->maxitems);
		$tmp = explode(' ', $search);
		$this->db->addWhereFromParams($query, $tmp, 'a.name');

		$items = $query->asObj(AODBEntry::class);
		if ($items->isEmpty()) {
			$context->reply(B::format('No items found matching <kbd>{search}</kbd>.', search: $search));
			return;
		}
		$table = B::table()->addHeaderRow(
			B::th('Low ID', align: Align::Right),
			B::th('Low QL', align: Align::Right),
			B::th('High ID', align: Align::Right),
			B::th('High QL', align: Align::Right),
			'Name',
		);
		foreach ($items as $item) {
			$single = $item->highid === $item->lowid;
			$table->addRow(
				$item->itemLink(ql: $item->lowql, label: (string)$item->lowid),
				$item->lowql,
				$single ? null : $item->itemLink(ql: $item->highql, label: (string)$item->highid),
				$single ? null : $item->highql,
				$item->name,
			);
		}
		$window = B::window('Items matching "' . $search . '" (' . count($items) . ')')->add($table);
		if (count($items) >= $this->maxitems) {
			$window->add(B::strong('*Results have been limited to the first ' . count($items) . ' results.'));
		}
		$context->reply($window->asDocument());
	}

	public function findItems(?int $ql, string $search): Content {
		if (isset($ql)) {
			if ($ql < 1 || $ql > 500) {
				return B::error('QL must be between 1 and 500.');
			}
		}

		$search = htmlspecialchars_decode($search);

		$numReplaces = 0;
		$search = Safe::pregReplace("/\s*\*\s*/", '', $search, 1, $numReplaces);
		$dontExclude = $numReplaces > 0;

		// local database
		$data = $this->findItemsFromLocal($search, $ql, $dontExclude);

		$footer = [B::format('QLs between <red>[</red>brackets<red>]</red> denote items matching your name search')];
		if (count(array_filter($data, static fn (ItemSearchResult $i): bool => !$i->in_game))) {
			$footer []= B::format('<red>(!)</red> means: This item is GM/ARK-only, not in the game, or unavailable');
		}
		$footer []= B::format(
			'Item DB rips created using the {aoia} tool.',
			aoia: B::client('/start https://sourceforge.net/projects/aoiaplus', 'AOIA+'),
		);

		return $this->createItemsBlob(
			$data,
			$search,
			$ql,
			$this->itemDataController->itemDataVersion !== '' ? $this->itemDataController->itemDataVersion : 'unknown',
			B::footer(B::join($footer, B::br())),
		);
	}

	/**
	 * Search for items in the local database
	 *
	 * @param string   $search The searchterm
	 * @param null|int $ql     The QL to return the results in
	 *
	 * @return list<ItemSearchResult>
	 */
	public function findItemsFromLocal(string $search, ?int $ql, bool $dontExclude=false): array {
		$innerQuery = $this->db->table(AODBEntry::getTable(), 'a')
			->leftJoin(ItemGroup::getTable(as: 'g'), 'g.item_id', 'a.lowid');
		$tmp = explode(' ', $search);
		$this->db->addWhereFromParams($innerQuery, $tmp, 'name');

		if ($ql !== null) {
			$innerQuery->where('a.lowql', '<=', $ql)
				->where('a.highql', '>=', $ql);
		}
		$innerQuery->groupByRaw($innerQuery->colFunc('COALESCE', ['g.group_id', 'a.lowid']))
			->groupBy(
				'a.lowid',
				'a.highid',
				'a.lowql',
				'a.highql',
				'a.name',
				'a.icon',
				'a.froob_friendly',
				'a.slot',
				'a.flags',
				'a.properties',
				'g.group_id',
				'a.in_game',
				'a.type',
				'a.high_name',
				'a.low_ref_ql',
				'a.high_ref_ql',
			)->orderBy('a.name')
			->orderByDesc('a.highql')
			->limit($this->maxitems)
			->select(['a.*', 'g.group_id']);
		if ($this->onlyItemsInGame && !$dontExclude) {
			$innerQuery->where('a.in_game', true);
		}
		$query = $this->db->fromSub($innerQuery, 'foo')
			->leftJoin(ItemGroup::getTable(as: 'g'), 'foo.group_id', 'g.group_id')
			->leftJoin(ItemGroupName::getTable(as: 'n'), 'foo.group_id', 'n.group_id')
			->leftJoin(AODBEntry::getTable(as: 'a1'), 'g.item_id', 'a1.lowid')
			->leftJoin(AODBEntry::getTable(as: 'a2'), 'g.item_id', 'a2.highid')
			->orderBy('g.id');
		$query->selectRaw($query->colFunc('COALESCE', ['a2.name', 'a1.name', 'foo.name'], 'name'))
			->addSelect('n.name AS group_name')
			->addSelect('foo.icon')
			->addSelect('foo.in_game')
			->addSelect('foo.slot')
			->addSelect('foo.type')
			->addSelect('g.group_id')
			->addSelect('foo.flags')
			->selectRaw($query->colFunc('COALESCE', ['a1.lowid', 'a2.lowid', 'foo.lowid'], 'lowid'))
			->selectRaw($query->colFunc('COALESCE', ['a1.highid', 'a2.highid', 'foo.highid'], 'highid'))
			->selectRaw($query->colFunc('COALESCE', ['a1.lowql', 'a2.highql', 'foo.highql'], 'ql'))
			->selectRaw($query->colFunc('COALESCE', ['a1.lowql', 'a2.lowql', 'foo.lowql'], 'lowql'))
			->selectRaw($query->colFunc('COALESCE', ['a1.highql', 'a2.highql', 'foo.highql'], 'highql'))
			->selectRaw($this->fromSameRow($query, 'high_name'))
			->selectRaw($this->fromSameRow($query, 'low_ref_ql'))
			->selectRaw($this->fromSameRow($query, 'high_ref_ql'));
		$data = $query->asObj(ItemSearchResult::class);
		$data = $data->filter(static function (ItemSearchResult $item): bool {
			/** @var array<string,true> */
			static $found = [];
			if (isset($found[$item->lowid . '-' . $item->highid . ':' . $item->ql])) {
				return false;
			}
			$found[$item->lowid . '-' . $item->highid . ':' . $item->ql] = true;
			return true;
		});

		$groups = $data
			->filter(static fn (ItemSearchResult $item): bool => isset($item->group_id))
			->groupByInt('group_id');

		/** @var array<int,bool> */
		$groupsProcessed = [];

		/** @var Collection<int,ItemSearchResult> */
		$result = new Collection();
		while (count($result) < $this->maxitems && $data->count() > 0) {
			/** @var ItemSearchResult */
			$nextItem = $data->shift();
			$groupId = $nextItem->group_id;
			if (!isset($groupId) || !isset($groupsProcessed[$groupId])) {
				if (isset($groupId)) {
					/** @var Collection<int,ItemSearchResult> */
					$empty = new Collection();
					$result->push(...$groups->get($groupId, $empty)->toArray());
					$groupsProcessed[$groupId] = true;
				} else {
					$result->push($nextItem);
				}
			}
		}
		return $result->toList();
	}

	/** @param iterable<array-key,ItemSearchResult> $data */
	public function createItemsBlob(iterable $data, string $search, ?int $ql, string $version, ?Content $footer=null, mixed $elapsed=null): Content {
		/** @var Collection<int,ItemSearchResult> */
		$data = new Collection($data);
		$numItems = count($data);
		$groups = $data->map(static fn (ItemSearchResult $row): ?int => $row->group_id)
			->filterNull()->unique()->count()
			+
			$data->whereNull('group_id')->count();

		if ($numItems === 0) {
			if ($ql !== null) {
				return B::format('No QL <strong>{ql}</strong> items found matching <kbd>{search}</kbd>.', ql: $ql, search: $search);
			}
			return B::format('No items found matching <kbd>{search}</kbd>.', search: $search);
		} elseif ($groups < 4) {
			return B::join($this->formatSearchResults($data, $ql, false, $search), B::br());
		}
		$info = B::dl()
			->addField('Version', $version)
			->addField('Search', ($ql !== null) ? "QL {$ql} {$search}" : $search);
		if ($elapsed !== null && (is_int($elapsed) || is_float($elapsed))) {
			$info->addField('Time', round($elapsed, 2) . 's');
		}
		$window = B::window("Item Search Results ({$numItems})")
			->add($info, ...$this->formatSearchResults($data, $ql, true, $search));
		if ($numItems >= $this->maxitems) {
			$window->add(B::strong("*Results have been limited to the first {$numItems} results."));
		}
		$window->add($footer);
		return $window->asDocument();
	}

	/**
	 * Format item search results, one line for each item or group of items
	 *
	 * With images, each result is a paragraph with the item's icon (pages end
	 * between them), otherwise the line itself.
	 *
	 * @param iterable<int,ItemSearchResult> $data
	 *
	 * @return ($showImages is true ? list<InlineBlockBuilder> : list<InlineContent>)
	 */
	public function formatSearchResults(iterable $data, ?int $ql, bool $showImages, ?string $search=null): array {
		$data = array_values((new Collection($data))->toArray());
		$results = [];
		$numRows = count($data);
		for ($i = 0; $i < $numRows;) {
			$row = $data[$i];
			if (!isset($row->group_id)) {
				$i++;
				if (isset($ql) && $ql !== $row->ql) {
					continue;
				}
				$line = B::text(
					$row->itemLink(),
					$row->in_game ? null : B::text(' ', B::red('(!)')),
					" (QL {$row->ql})",
				);
				$name = null;
			} else {
				$group = [$row];
				$i++;
				while ($i < $numRows && $data[$i]->group_id === $row->group_id) {
					$group []= $data[$i++];
				}
				$name = $this->groupName($group);
				$line = $this->groupQLs($group, $ql, $search);
			}
			if (!$showImages) {
				$results []= isset($name) ? B::text($name, ' - ', $line) : $line;
				continue;
			}
			$results []= B::p(
				$row->iconImage(),
				B::br(),
				isset($name) ? B::text($name, B::br()) : null,
				$line,
			);
		}
		return $results;
	}

	public function itemNameMatchesSearch(string $itemName, ?string $search): bool {
		if (!isset($search)) {
			return false;
		}
		$tokens = Safe::pregSplit("/\s+/", $search);
		foreach ($tokens as $token) {
			if (substr($token, 0, 1) === '-'
				&& stripos($itemName, substr($token, 1)) !== false) {
				return false;
			}
			if (substr($token, 0, 1) !== '-'
				&& stripos($itemName, $token) === false) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @template T of null|int
	 *
	 * @param T $ql
	 *
	 * @psalm-return (T is null ? null|AODBEntry : null|AODBItem)
	 *
	 * @phpstan-ignore-next-line
	 */
	public function findByName(string $name, ?int $ql=null): null|AODBEntry|AODBItem {
		$query = $this->db->table(AODBEntry::getTable())
			->where('name', $name)
			->orderByDesc('highql')
			->orderByDesc('highid');
		if ($ql !== null) {
			$query->where('lowql', '<=', $ql)->where('highql', '>=', $ql);
			$query->select('aodb.*');
			$query->selectRaw("{$ql} " . $query->as('ql'));
			return $query->firstObj(AODBItem::class);
		}
		return $query->firstObj(AODBEntry::class);
	}

	/** A link to the item called $name, at $ql or its highest QL; null if there is none */
	public function itemByName(string $name, ?int $ql=null): ?InlineContent {
		$row = $this->findByName($name, $ql);
		if ($row === null) {
			$this->logger->warning("Could not find item '{item_name}' at QL '{ql}'", [
				'item_name' => $name,
				'ql' => $ql,
			]);
			return null;
		}
		return $row->itemLink($ql ?? $row->highql);
	}

	/** The icon and below it the link of the item called $name; just the name if there is none */
	public function itemWithIconByName(string $name, ?int $ql=null): InlineContent {
		$row = $this->findByName($name, $ql);
		if ($row === null) {
			$this->logger->warning("Could not find item '{item_name}' at QL '{ql}'", [
				'item_name' => $name,
				'ql' => $ql,
			]);
			return B::text(isset($ql) ? "{$name}@{$ql}" : $name);
		}
		return B::text($row->iconImage(), B::br(), $row->itemLink($ql ?? $row->highql));
	}

	/**
	 * Get the longest common string of 2 strings
	 * The LCS of "Cheap Caterwaul X-17" and "Exceptional Caterwaul X-17"
	 * would be " Caterwaul X-17", so mind the included space!
	 *
	 * @param string $first  The first word to compare
	 * @param string $second The second word to compare
	 *
	 * @return string The longest common string of $first and $second
	 */
	public function getLongestCommonString(string $first, string $second): string {
		$first = explode(' ', $first);
		$second = explode(' ', $second);
		$longestCommonSubstringIndexInFirst = 0;

		/** @var array<int,array<int,int>> */
		$table = [];
		$largestFound = 0;

		$firstLength = count($first);
		$secondLength = count($second);
		for ($i = 0; $i < $firstLength; $i++) {
			for ($j = 0; $j < $secondLength; $j++) {
				if ($first[$i] === $second[$j]) {
					if (!isset($table[$i])) {
						$table[$i] = [];
					}

					$table[$i][$j] = 1;
					if ($i > 0 && $j > 0 && isset($table[$i-1][$j-1])) {
						$table[$i][$j] = $table[$i-1][$j-1] + 1;
					}

					if ($table[$i][$j] > $largestFound) {
						$largestFound = $table[$i][$j];
						$longestCommonSubstringIndexInFirst = $i - $largestFound + 1;
					}
				}
			}
		}
		if ($largestFound === 0) {
			return '';
		}
		return implode(' ', array_slice($first, $longestCommonSubstringIndexInFirst, $largestFound));
	}

	/**
	 * Get the longest common string of X words
	 * The LCS of
	 *  "Cheap Caterwaul X-17"
	 *  "Exceptional Caterwaul X-17"
	 *  and "Crappy Caterwaul"
	 * would be "Caterwaul", without the leading space!
	 *
	 * @param iterable<int,string> $words The words to compare
	 *
	 * @return string The longest common string of all given words
	 */
	public function getLongestCommonStringOfWords(iterable $words): string {
		$words = new Collection($words);
		if ($words->isEmpty()) {
			return '';
		}

		/** @var string */
		$firstWord = $words->shift();
		return trim($words->reduce($this->getLongestCommonString(...), $firstWord));
	}

	/** @return Collection<int,ItemWithBuffs> */
	public function addBuffs(AODBEntry ...$items): Collection {
		$buffs = $this->db->table(ItemBuff::getTable())
			->whereIn('item_id', array_unique([...array_column($items, 'highid'), ...array_column($items, 'lowid')]))
			->asObj(ItemBuff::class);

		$groupedBuffs = $buffs->groupByInt('item_id');

		/** @var Collection<int,array<int,ExtBuff>> */
		$buffs = $groupedBuffs->map(
			/**
			 * @param Collection<int,ItemBuff> $iBuffs
			 *
			 * @return array<int,ExtBuff>
			 */
			static function (Collection $iBuffs): array {
				return $iBuffs->map(
					static function (ItemBuff $buff): ExtBuff {
						if (null === ($skill = Skill::tryFrom($buff->attribute_id))) {
							throw new \Exception("Unknown skill {$buff->attribute_id} encountered");
						}
						return new ExtBuff(
							skill: $skill,
							amount: $buff->amount,
						);
					}
				)->toArray();
			}
		);

		/** @var Collection<int,ItemWithBuffs> */
		$result = new Collection();
		foreach ($items as $item) {
			$new = ItemWithBuffs::fromEntry($item);

			/** @var array<int,ExtBuff> */
			$noBuffs = [];
			$new->buffs = $buffs->get($new->lowid, $noBuffs);
			if ($new->lowid !== $new->highid) {
				$new->buffs = array_merge($new->buffs, $buffs->get($new->highid, []));
			}
			$result->push($new);
		}
		return $result;
	}

	/** Check if an aoid is part of an item group */
	public function hasItemGroup(int $aoid): bool {
		return $this->db->table(ItemGroup::getTable())
			->where('item_id', $aoid)
			->exists();
	}

	/**
	 * The name of a group of items: the group's name, or the longest common
	 * name of its items, marked if none of them is in the game
	 *
	 * @param non-empty-list<ItemSearchResult> $group
	 */
	private function groupName(array $group): InlineContent {
		$name = $group[0]->group_name
			?? $this->getLongestCommonStringOfWords(array_map(static fn (ItemSearchResult $item): string => $item->name, $group));
		$inGame = count(array_filter($group, static fn (ItemSearchResult $item): bool => $item->in_game)) > 0;
		return B::text($name, $inGame ? null : B::text(' ', B::red('(!)')));
	}

	/**
	 * The QLs of a group of items, each a link to the item in that QL
	 *
	 * The QL that was searched for is in yellow brackets, items whose name matches
	 * the search in red brackets, unless all of them do.
	 *
	 * @param non-empty-list<ItemSearchResult> $group
	 */
	private function groupQLs(array $group, ?int $ql, ?string $search): InlineContent {
		/** @var list<array{InlineContent,bool}> */
		$entries = [];
		$lastQL = null;
		foreach ($group as $num => $row) {
			if ($lastQL === $row->ql) {
				continue;
			}
			$lastQL = $row->ql;
			$link = $row->itemLink(label: (string)$row->ql);
			$next = $group[$num + 1] ?? null;
			if ($ql === $row->ql) {
				$entry = B::text(B::yellow('['), $link, B::yellow(']'));
			} elseif (isset($ql) && $ql > $row->lowql && $ql < $row->highql && $ql < $row->ql) {
				$entry = B::text(B::yellow('['), $row->itemLink(ql: $ql, label: (string)$ql), B::yellow(']'), ', ', $link);
			} elseif (
				isset($ql, $next)
				&& $ql > $row->lowql && $ql < $row->highql && $ql > $row->ql
				&& $next->lowql > $ql
			) {
				$entry = B::text($link, ', ', B::yellow('['), $row->itemLink(ql: $ql, label: (string)$ql), B::yellow(']'));
			} else {
				$entry = $link;
			}
			$entries []= [$entry, $this->itemNameMatchesSearch($row->name, $search)];
		}
		$allMatch = count(array_filter($entries, static fn (array $entry): bool => $entry[1])) === count($entries);
		$parts = ['QL '];
		$open = false;
		foreach ($entries as $num => [$entry, $matches]) {
			$matches = $matches && !$allMatch;
			if ($num > 0) {
				if ($open && !$matches) {
					$parts []= B::red(']');
					$open = false;
				}
				$parts []= ', ';
			}
			if ($matches && !$open) {
				$parts []= B::red('[');
				$open = true;
			}
			$parts []= $entry;
		}
		if ($open) {
			$parts []= B::red(']');
		}
		return B::text(...$parts);
	}

	/**
	 * Select a nullable column of the group member query from the row the IDs come from
	 *
	 * COALESCE() would fall back to the next row for NULL values and thereby
	 * mix data of different rows.
	 */
	private function fromSameRow(QueryBuilder $query, string $column): string {
		$wrap = $query->grammar->wrap(...);
		return 'CASE'.
			' WHEN ' . $wrap('a1.lowid') . ' IS NOT NULL THEN ' . $wrap("a1.{$column}").
			' WHEN ' . $wrap('a2.lowid') . ' IS NOT NULL THEN ' . $wrap("a2.{$column}").
			' ELSE ' . $wrap("foo.{$column}").
			' END AS ' . $wrap($column);
	}
}
