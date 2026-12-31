<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	Markup\StoredText,
	ModuleInstance,
	Types\AccessLevel,
	Types\Playfield,
};
use Nadybot\Modules\WHEREIS_MODULE\{
	Whereis,
	WhereisController,
};
use Psr\Log\LoggerInterface;

/**
 * Boss loot Module
 * Originally written By Jaqueme for Budabot
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations('Migrations/Boss'),
	NCA\DefineCommand(
		command: 'boss',
		accessLevel: AccessLevel::Guest,
		description: 'Shows bosses and their loot',
	),
	NCA\DefineCommand(
		command: 'bossloot',
		accessLevel: AccessLevel::Guest,
		description: 'Finds which boss drops certain loot',
	)
]
class BosslootController extends ModuleInstance {
	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private WhereisController $whereisController;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ .'/boss_namedb.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ .'/boss_lootdb.csv');
	}

	/** See the drop table for a boss */
	#[NCA\HandlesCommand('boss')]
	public function bossCommand(CmdContext $context, string $bossName): void {
		$bossName = strtolower($bossName);

		$query = $this->db->table(BossNamedb::getTable());
		$this->db->addWhereFromParams($query, explode(' ', $bossName), 'bossname');

		$bosses = $query->asObj(BossNamedb::class);
		$count = $bosses->count();

		if ($count === 0) {
			$context->reply(B::format('No bosses found matching <kbd>{search}</kbd>.', search: $bossName));
			return;
		}
		if ($count > 1) {
			$window = B::window("Boss Search Results ({$count})");
			foreach ($bosses as $row) {
				$window->add(...$this->getBossLootOutput($row));
			}
			$context->reply($window->asDocument());
			return;
		}
		// If single match found, output full loot table
		$row = $bosses[0];
		$window = B::window($row->bossname);

		$locations = $this->getBossLocations($row->bossname);
		if (count($locations) > 0) {
			$window->add(B::section('Location')->add(B::p(B::join($locations, B::br()))));
		}

		$data = $this->db->table(BossLootdb::getTable())
			->where('bossid', $row->bossid)
			->asObj(BossLootdb::class);
		$this->addItemsToLoot($data);
		$loot = B::ul();
		foreach ($data as $row2) {
			if (!isset($row2->item)) {
				$this->logger->error('Missing item in AODB: {item_name}.', [
					'item_name' => $row2->itemname,
				]);
				continue;
			}
			$loot->add(B::li(
				B::p($row2->item->itemLink($row2->item->highql, $row2->itemname)),
				$row2->item->iconImage(),
			));
		}
		$context->reply($window->add(B::section('Loot')->add($loot))->asDocument());
	}

	/** Search for the boss dropping the item */
	#[NCA\HandlesCommand('bossloot')]
	public function bosslootCommand(CmdContext $context, string $item): void {
		$item = strtolower($item);

		$query = $this->db->table(BossLootdb::getTable(), 'b1')
			->join(BossNamedb::getTable() . ' AS b2', 'b2.bossid', 'b1.bossid')
			->select(['b2.bossid', 'b2.bossname'])->distinct();
		$this->db->addWhereFromParams($query, explode(' ', $item), 'b1.itemname');

		$loot = $query->asObj(BossNamedb::class);
		$count = $loot->count();

		if ($count === 0) {
			$context->reply(B::format('No bosses found that drop items matching <kbd>{search}</kbd>.', search: $item));
			return;
		}
		$window = B::window("Bossloot Search Results ({$count})")
			->add(B::p(B::format('Bosses that drop items matching <kbd>{search}</kbd>:', search: $item)));
		foreach ($loot as $row) {
			$window->add(...$this->getBossLootOutput($row, $item));
		}
		$context->reply($window->asDocument());
	}

	/**
	 * The heading of a boss with a link to the details, its locations and its loot
	 *
	 * With a search, only the matching loot is shown, one item per line
	 *
	 * @return list<Content>
	 */
	public function getBossLootOutput(BossNamedb $row, ?string $search=null): array {
		$query = $this->db->table(BossLootdb::getTable())
			->where('bossid', $row->bossid);
		if (isset($search)) {
			$this->db->addWhereFromParams($query, explode(' ', $search), 'itemname');
		}

		$data = $query->asObj(BossLootdb::class);
		$this->addItemsToLoot($data);

		$heading = B::h2($row->bossname, ' [', B::cmd("boss {$row->bossname}", 'details'), ']');
		$fields = B::dl();
		$locations = $this->getBossLocations($row->bossname);
		if (count($locations) > 0) {
			$fields->addField('Location', B::join($locations, ', '));
		}
		$lootItems = $data->filter(static fn (BossLootdb $loot): bool => isset($loot->item))
			->map(static function (BossLootdb $loot): InlineContent {
				if (isset($loot->item)) {
					return $loot->item->itemLink($loot->item->highql);
				}
				throw new \RuntimeException('Missing item in AODB: ' . $loot->itemname);
			})->toList();
		if (isset($search)) {
			$fields->addField('Loot', B::join($lootItems, B::br()));
		} else {
			$fields->addField('Loot', B::join($lootItems, ', '));
		}
		return [$heading, $fields];
	}

	/** @param Collection<int,BossLootdb> $data */
	private function addItemsToLoot(Collection $data): void {
		$itemsByName = $this->itemsController
			->getByNames(...$data->whereNull('aoid')->pluckStrings('itemname')->toList())
			->keyByString('name');
		$itemsByAoid = $this->itemsController
			->getByIDs(...$data->whereNotNull('aoid')->pluckInts('aoid')->toList())
			->keyByInt('aoid');
		$data->each(static function (BossLootdb $loot) use ($itemsByName, $itemsByAoid): void {
			if (isset($loot->aoid)) {
				$loot->item = $itemsByAoid->get($loot->aoid);
			} else {
				$loot->item = $itemsByName->get($loot->itemname);
			}
		});
	}

	/** @return list<InlineContent> */
	private function getBossLocations(string $bossName): array {
		return $this->whereisController->getByName($bossName)
			->map(function (Whereis $npc): InlineContent {
				if ($npc->playfield === Playfield::Unknown || ($npc->xcoord === 0 && $npc->ycoord === 0)) {
					return $this->whereisController->answer($npc);
				}
				return B::waypoint($npc->xcoord, $npc->ycoord, $npc->playfield->value, StoredText::plain($npc->answer));
			})->toList();
	}
}
