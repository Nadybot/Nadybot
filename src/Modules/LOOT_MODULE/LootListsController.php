<?php declare(strict_types=1);

namespace Nadybot\Modules\LOOT_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	Attributes\Parameter\StrChoice,
	CmdContext,
	CommandAlias,
	CommandManager,
	DB,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Nadybot,
	Types\AccessLevel,
};
use Nadybot\Modules\{
	BASIC_CHAT_MODULE\ChatLeaderController,
	ITEMS_MODULE\ItemsController,
};
use Nadybot\Modules\RAFFLE_MODULE\RaffleController;

use Nadybot\Modules\RAID_MODULE\AuctionController;

/**
 * @author Marinerecon (RK2)
 * @author Derroylo (RK2)
 * @author Tyrence (RK2)
 * @author Morgo (RK2)
 * @author Chachy (RK2)
 * @author Dare2005 (RK2)
 * @author Nadyita (RK5)
 * based on code for dbloot module by Chachy (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'alb',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible Albtraum loots',
	),
	NCA\DefineCommand(
		command: 'db1',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible DB1 Armor/NCUs/Programs',
	),
	NCA\DefineCommand(
		command: 'db2',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible DB2 Armor',
	),
	NCA\DefineCommand(
		command: 'db3',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible DB3 Loot',
	),
	NCA\DefineCommand(
		command: '7',
		accessLevel: AccessLevel::Guest,
		description: 'Shows the Sector 7 loot list',
	),
	NCA\DefineCommand(
		command: '13',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Adds APF 13 loot to the loot list',
	),
	NCA\DefineCommand(
		command: '28',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Adds APF 28 loot to the loot list',
	),
	NCA\DefineCommand(
		command: '35',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Adds APF 35 loot to the loot list',
	),
	NCA\DefineCommand(
		command: '42',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Adds APF 42 loot to the loot list',
	),
	NCA\DefineCommand(
		command: 'apf',
		accessLevel: AccessLevel::Guest,
		description: 'Shows what drops off APF Bosses',
	),
	NCA\DefineCommand(
		command: 'beast',
		accessLevel: AccessLevel::Guest,
		description: 'Shows Beast loot',
	),
	NCA\DefineCommand(
		command: 'pande',
		accessLevel: AccessLevel::Guest,
		description: 'Shows Pandemonium bosses and loot categories',
	),
	NCA\DefineCommand(
		command: 'vortexx',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible Vortexx Loot',
	),
	NCA\DefineCommand(
		command: 'mitaar',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible Mitaar Hero Loot',
	),
	NCA\DefineCommand(
		command: '12m',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible 12 man Loot',
		alias: ['12man', '12-man'],
	),
	NCA\DefineCommand(
		command: 'poh',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible Pyramid of Home loot',
	),
	NCA\DefineCommand(
		command: 'totw',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible TOTW 201+ loot',
	),
	NCA\DefineCommand(
		command: 'halloween',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible Halloween loot',
	),
	NCA\DefineCommand(
		command: 'subway',
		accessLevel: AccessLevel::Guest,
		description: 'Shows possible Subway 201+ loot',
	),
	NCA\DefineCommand(
		command: 'lox',
		accessLevel: AccessLevel::Guest,
		description: 'Shows Legacy of the Xan loot categories',
		alias: 'xan',
	),
]
class LootListsController extends ModuleInstance {
	/** Show pictures in loot lists */
	#[NCA\Setting\Boolean]
	public bool $showRaidLootPics = false;

	/** Show "loot add" links */
	#[NCA\Setting\Boolean]
	public bool $showLootLootLinks = true;

	/** Show auction links */
	#[NCA\Setting\Boolean]
	public bool $showLootAuctionLinks = true;

	/** Show raffle links */
	#[NCA\Setting\Boolean]
	public bool $showLootRaffleLinks = true;
	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private LootController $lootController;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private ChatLeaderController $chatLeaderController;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/raid_loot.csv');
		$aliases = [
			'beastarmor' => 'pande Beast Armor',
			'beastweaps' => 'pande Beast Weapons',
			'beastweapons' => 'pande Beast Weapons',
			'beaststars' => 'pande Stars',
			'tnh' => 'pande The Night Heart',
			'sb' => 'pande Shadowbreeds',
			'aries' => 'pande Aries',
			'leo' => 'pande Leo',
			'virgo' => 'pande Virgo',
			'aquarius' => 'pande Aquarius',
			'cancer' => 'pande Cancer',
			'gemini' => 'pande Gemini',
			'libra' => 'pande Libra',
			'pisces' => 'pande Pisces',
			'taurus' => 'pande Taurus',
			'capricorn' => 'pande Capricorn',
			'sagittarius' => 'pande Sagittarius',
			'scorpio' => 'pande Scorpio',
			'bastion' => 'pande Bastion',
		];
		foreach ($aliases as $alias => $command) {
			$this->commandAlias->register($this->moduleName, $command, $alias);
		}
	}

	/**
	 * View the Albtraum loot list
	 *
	 * @author Dare2005 (RK2), based on code for dbloot module by
	 * @author Chachy (RK2)
	 */
	#[NCA\HandlesCommand('alb')]
	public function albCommand(CmdContext $context): void {
		$window = B::window('Albtraum Loot')->add(
			$this->findRaidLoot('Albtraum', 'Crystals & Crystalised Memories', $context),
			$this->findRaidLoot('Albtraum', 'Ancients', $context),
			$this->findRaidLoot('Albtraum', 'Samples', $context),
			$this->findRaidLoot('Albtraum', 'Rings and Preservation Units', $context),
			$this->findRaidLoot('Albtraum', 'Pocket Boss Crystals', $context),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * View the Dust Brigade 1 (Old DB/Twister) loot list
	 *
	 * @author Chachy (RK2), based on code for Pande Loot Bot by Marinerecon (RK2)
	 */
	#[NCA\HandlesCommand('db1')]
	#[NCA\Help\Group('loot-db')]
	public function db1Command(CmdContext $context): void {
		$window = B::window('DB1 Loot')->add(
			$this->findRaidLoot('DustBrigade', 'Armor', $context),
			$this->findRaidLoot('DustBrigade', 'DB1', $context),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * View the Dust Brigade 2 (New DB/Inside the Machine) loot list
	 *
	 * @author Chachy (RK2), based on code for Pande Loot Bot by Marinerecon (RK2)
	 */
	#[NCA\HandlesCommand('db2')]
	#[NCA\Help\Group('loot-db')]
	public function db2Command(CmdContext $context): void {
		$window = B::window('DB2 Loot')->add(
			$this->findRaidLoot('DustBrigade', 'Armor', $context),
			$this->findRaidLoot('DustBrigade', 'DB2', $context),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * View the Dust Brigade 3 (The Facility) loot lists
	 *
	 * @author Nadyita (RK5)
	 */
	#[NCA\HandlesCommand('db3')]
	#[NCA\Help\Group('loot-db')]
	public function db3Command(CmdContext $context): void {
		$window = B::window('DB3 Loot')->add(
			$this->findRaidLoot('DustBrigade', 'DB3', $context),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for Sector 7 */
	#[NCA\HandlesCommand('7')]
	#[NCA\Help\Group('loot-apf')]
	public function apf7Command(CmdContext $context): void {
		$raid = 'Sector 7';
		$window = B::window("{$raid} Loot")->add(
			$this->findRaidLoot($raid, 'Misc', $context),
			$this->findRaidLoot($raid, 'NCU', $context),
			$this->findRaidLoot($raid, 'Weapons', $context),
			$this->findRaidLoot($raid, 'Viralbots', $context),
		);
		$context->reply($window->asDocument());
	}

	/** Add all loot from Sector 13 to the loot list */
	#[NCA\HandlesCommand('13')]
	#[NCA\Help\Group('loot-apf')]
	public function apf13Command(CmdContext $context): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->addAPFLootToList($context->char->name, 13);
	}

	/** Add all loot from Sector 28 to the loot list */
	#[NCA\HandlesCommand('28')]
	#[NCA\Help\Group('loot-apf')]
	public function apf28Command(CmdContext $context): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->addAPFLootToList($context->char->name, 28);
	}

	/** Add all loot from Sector 35 to the loot list */
	#[NCA\HandlesCommand('35')]
	#[NCA\Help\Group('loot-apf')]
	public function apf35Command(CmdContext $context): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->addAPFLootToList($context->char->name, 35);
	}

	/** Add all loot from Sector 42 to the loot list */
	#[NCA\HandlesCommand('42')]
	#[NCA\Help\Group('loot-apf')]
	public function apf42Command(
		CmdContext $context,
		#[StrChoice('west', 'north', 'east', 'boss')] string $side,
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->addAPFLootToList($context->char->name, 42, ucfirst(strtolower($side)));
	}

	public function addAPFLootToList(string $addedBy, int $sector, ?string $side=null): void {
		$sectorKey = "Sector {$sector}";
		if (isset($side)) {
			$sectorKey .= " {$side}";
		}
		// adding apf stuff
		$this->lootController->addRaidToLootList($addedBy, 'APF', $sectorKey);
		$msg = B::text("{$sectorKey} loot table was added to the loot list.");
		$this->chatBot->sendPrivate($msg);

		$msg = $this->lootController->getCurrentLootList();
		$this->chatBot->sendPrivate($msg);
	}

	/** Show the loot list for Sector 7 */
	#[NCA\HandlesCommand('apf')]
	#[NCA\Help\Group('loot-apf')]
	public function apfSevenCommand(CmdContext $context, #[Str('7')] string $sector): void {
		$this->apf7Command($context);
	}

	/** Show the loot list for Sector 13 */
	#[NCA\HandlesCommand('apf')]
	#[NCA\Help\Group('loot-apf')]
	public function apfThirteenCommand(CmdContext $context, #[Str('13')] string $sector): void {
		$itemlink = $this->getApfItems();
		$window = B::window("Loot table for sector {$sector}")->add(
			$this->apfCommonItems('Drops on all Alien Playfield from the Boss (one from each type).'),
			// Action Probability Estimator
			B::p(B::img('rdb:203502'), B::br(), 'Name: ', $itemlink['APE'], B::br(), 'Purpose:'),
			B::ul()
				->addItem($itemlink['EMCH'])
				->addItem($itemlink['CKCNH'])
				->addItem($itemlink['SKCGH'])
				->addItem($itemlink['BCOH'])
				->addItem($itemlink['GCCH'])
				->addItem($itemlink['HCSH'])
				->addItem($itemlink['OCPH'])
				->addItem($itemlink['SCMH'])
				->addItem($itemlink['YCSH']),
			// Dynamic Gas Redistribution Valves
			B::p(B::img('rdb:205508'), B::br(), 'Name: ', $itemlink['DGRV'], B::br(), 'Purpose:'),
			B::ul()
				->addItem($itemlink['HLOA'])
				->addItem($itemlink['SKR2'])
				->addItem($itemlink['SKR3'])
				->addItem($itemlink['ASC']),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for Sector 28 */
	#[NCA\HandlesCommand('apf')]
	#[NCA\Help\Group('loot-apf')]
	public function apfTwentyEightCommand(CmdContext $context, #[Str('28')] string $sector): void {
		$itemlink = $this->getApfItems();
		$window = B::window("Loot table for sector {$sector}")->add(
			$this->apfCommonItems('Drops on all Alien Playfields from the Boss (one from each type).'),
			// APF Belt
			B::p(B::img('rdb:11618'), B::br(), 'Name: ', $itemlink['IAPU'], B::br(), 'Purpose: - ', $itemlink['HVBCP']),
			// Notum coil
			B::p(B::img('rdb:257195'), B::br(), 'Name: ', $itemlink['NAC'], B::br(), 'Purpose:'),
			B::ul()
				->addItem($itemlink['TAHSC'])
				->addItem($itemlink['ONC'])
				->addItem($itemlink['AKC12'])
				->addItem($itemlink['AKC13'])
				->addItem($itemlink['AKC5']),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for Sector 35 */
	#[NCA\HandlesCommand('apf')]
	#[NCA\Help\Group('loot-apf')]
	public function apfThirtyFiveCommand(CmdContext $context, #[Str('35')] string $sector): void {
		$itemlink = $this->getApfItems();
		$window = B::window("Loot table for sector {$sector}")->add(
			$this->apfCommonItems('Drops on all Alien Playfield from the Boss (one from each type).'),
			// Energy Redistribution Unit
			B::p(B::img('rdb:257197'), B::br(), 'Name: ', $itemlink['ERU'], B::br(), 'Purpose:'),
			B::ul()
				->addItem($itemlink['BOB'])
				->addItem($itemlink['DVLPR'])
				->addItem($itemlink['VNGW']),
			// Visible Light Remodulation Device
			B::p(B::img('rdb:235270'), B::br(), 'Name: ', $itemlink['VLRD'], B::br(), 'Purpose:'),
			B::ul()
				->addItem($itemlink['DVRPR'])
				->addItem($itemlink['SSSS'])
				->addItem($itemlink['EPP']),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for Sector 42 */
	#[NCA\HandlesCommand('apf')]
	#[NCA\Help\Group('loot-apf')]
	public function apfFortyTwoCommand(
		CmdContext $context,
		#[Str('42')] string $sector,
		#[StrChoice('west', 'north', 'east', 'boss')] string $side,
	): void {
		$key = 'Sector 42 ' . ucfirst(strtolower($side));
		$window = B::window("{$key} Loot")->add(
			$this->findRaidLoot('APF', $key, $context),
		);
		$context->reply($window->asDocument());
	}

	/** Show the full Beast loot */
	#[NCA\HandlesCommand('beast')]
	#[NCA\Help\Group('loot-pande')]
	public function beastCommand(CmdContext $context): void {
		$window = B::window('Beast Loot')->add(
			$this->findRaidLoot('Pande', 'Beast Armor', $context),
			$this->findRaidLoot('Pande', 'Beast Weapons', $context),
			$this->findRaidLoot('Pande', 'Stars', $context),
			$this->findRaidLoot('Pande', 'Shadowbreeds', $context),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * Show the loot of a specific boss/zod in Pandemonium
	 *
	 * There are aliases for every &lt;mob&gt;, so '<symbol>cancer' works
	 * the same as '<symbol>pande cancer'
	 *
	 * @author Nadyita (RK5)
	 */
	#[NCA\HandlesCommand('pande')]
	#[NCA\Help\Group('loot-pande')]
	#[NCA\Help\Example('pande cancer')]
	#[NCA\Help\Example('cancer')]
	#[NCA\Help\Example('tnh')]
	public function pandeSubCommand(CmdContext $context, string $mob): void {
		$msg = $this->getPandemoniumLoot('Pande', $mob, $context);
		if (!isset($msg)) {
			$context->reply(B::formatError('No loot found for <kbd>{mob}</kbd>.', mob: $mob));
			return;
		}
		$context->reply($msg);
	}

	public function getPandemoniumLoot(string $raid, string $category, CmdContext $context): ?Document {
		$category = ucwords(strtolower($category));
		try {
			$loot = $this->findRaidLoot($raid, $category, $context);
		} catch (Exception) {
			return null;
		}
		return B::window("{$raid} \"{$category}\" Loot")
			->add($loot, B::footer('Pande Loot By Marinerecon (RK2)'))
			->asDocument();
	}

	/**
	 * Show a list of all bosses and zods in Pandemonium
	 *
	 * @author Marinerecon (RK2)
	 */
	#[NCA\HandlesCommand('pande')]
	#[NCA\Help\Group('loot-pande')]
	public function pandeCommand(CmdContext $context): void {
		$window = B::window('Pandemonium Loot')->add(
			B::section('The Beast', B::p(B::join([
				B::cmd('beast', 'All Beast Loot (long)'),
				B::cmd('beastarmor', 'Beast Armor'),
				B::cmd('beastweaps', 'Beast Weapons'),
				B::cmd('beaststars', 'Beast Stars'),
			], B::br()))),
			B::section('The Night Heart', B::p(B::cmd('tnh', 'TNH'))),
			B::section('West Zodiacs', B::p(B::join([
				B::cmd('aries', 'Aries'),
				B::cmd('leo', 'Leo'),
				B::cmd('virgo', 'Virgo'),
			], B::br()))),
			B::section('East Zodiacs', B::p(B::join([
				B::cmd('aquarius', 'Aquarius'),
				B::cmd('cancer', 'Cancer'),
				B::cmd('gemini', 'Gemini'),
			], B::br()))),
			B::section('Middle Zodiacs', B::p(B::join([
				B::cmd('libra', 'Libra'),
				B::cmd('pisces', 'Pisces'),
				B::cmd('taurus', 'Taurus'),
			], B::br()))),
			B::section('North Zodiacs', B::p(B::join([
				B::cmd('capricorn', 'Capricorn'),
				B::cmd('sagittarius', 'Sagittarius'),
				B::cmd('scorpio', 'Scorpio'),
			], B::br()))),
			B::section('Other', B::p(B::join([
				B::cmd('sb', 'Shadowbreeds'),
				B::cmd('bastion', 'Bastion'),
			], B::br()))),
			B::footer('Pandemonium Loot By Marinerecon (RK2)'),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * Show the loot list for Vortexx
	 *
	 * @author Morgo (RK2)
	 */
	#[NCA\HandlesCommand('vortexx')]
	#[NCA\Help\Group('loot-lox')]
	public function xanVortexxCommand(CmdContext $context): void {
		$window = B::window('Vortexx loot')->add(
			$this->findRaidLoot('Vortexx', 'General', $context),
			$this->findRaidLoot('Vortexx', 'Symbiants', $context),
			$this->findRaidLoot('Vortexx', 'Spirits', $context),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * Show the loot list for Technomaster Sinuh (Mitaar)
	 *
	 * @author Morgo (RK2)
	 */
	#[NCA\HandlesCommand('mitaar')]
	#[NCA\Help\Group('loot-lox')]
	public function xanMitaarCommand(CmdContext $context): void {
		$window = B::window('Mitaar loot')->add(
			$this->findRaidLoot('Mitaar', 'General', $context),
			$this->findRaidLoot('Mitaar', 'Symbiants', $context),
			$this->findRaidLoot('Mitaar', 'Spirits', $context),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * Show the loot list for 12 Man
	 *
	 * @author Morgo (RK2)
	 */
	#[NCA\HandlesCommand('12m')]
	#[NCA\Help\Group('loot-lox')]
	public function xan12mCommand(CmdContext $context): void {
		$window = B::window('12-Man loot')->add(
			$this->findRaidLoot('12Man', 'General', $context),
			$this->findRaidLoot('12Man', 'Symbiants', $context),
			$this->findRaidLoot('12Man', 'Spirits', $context),
			$this->findRaidLoot('12Man', 'Profession Gems', $context),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for the Pyramid of Home */
	#[NCA\HandlesCommand('poh')]
	public function pohCommand(CmdContext $context): void {
		$window = B::window('Pyramid of Home Loot')->add(
			$this->findRaidLoot('Pyramid of Home', 'General', $context),
			$this->findRaidLoot('Pyramid of Home', 'HUD/NCU', $context),
			$this->findRaidLoot('Pyramid of Home', 'Weapons', $context),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for the 201+ Temple of Three Winds */
	#[NCA\HandlesCommand('totw')]
	public function totwCommand(CmdContext $context): void {
		$window = B::window('Temple of the Three Winds Loot')->add(
			$this->findRaidLoot('Temple of the Three Winds', 'Armor', $context),
			$this->findRaidLoot('Temple of the Three Winds', 'Symbiants', $context),
			$this->findRaidLoot('Temple of the Three Winds', 'Misc', $context),
			$this->findRaidLoot('Temple of the Three Winds', 'NCU', $context),
			$this->findRaidLoot('Temple of the Three Winds', 'Weapons', $context),
			$this->findRaidLoot('Temple of the Three Winds', 'Rings', $context),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for the 201+ Condemned Subway */
	#[NCA\HandlesCommand('subway')]
	public function subwayCommand(CmdContext $context): void {
		$window = B::window('Subway Loot')->add(
			$this->findRaidLoot('Subway', 'Armor', $context),
			$this->findRaidLoot('Subway', 'Weapons', $context),
			$this->findRaidLoot('Subway', 'Belt', $context),
			$this->findRaidLoot('Subway', 'Rings', $context),
			$this->findRaidLoot('Subway', 'HUD/Utils', $context),
		);
		$context->reply($window->asDocument());
	}

	/** Show the loot list for Halloween */
	#[NCA\HandlesCommand('halloween')]
	public function halloweenCommand(CmdContext $context): void {
		$blocks = [
			B::pagebreak(),
			B::h2('Griefing Uncle Pumpkin-Head'),
			B::p('Griefing Uncle Pumpkin-Heads can be found at the following locations:'),
			$this->guphLocations(),
		];
		array_push($blocks, ...$this->getLootLines('Halloween', 'Griefing Uncle Pumpkin-Head', $context));
		array_push(
			$blocks,
			B::pagebreak(),
			B::h2('Ganking Uncle Pumpkin-Head'),
			B::p('They drop the same loot as the GUPHs, but have a higher chance to drop the rare items.'),
			B::pagebreak(),
			B::h2('Harvesting Uncle Pumpkin-Head'),
			B::p('They are only spawned by ARKs on Halloween events and cannot be found anywhere else.'),
		);
		array_push($blocks, ...$this->getLootLines('Halloween', 'Harvesting Uncle Pumpkin-Head', $context));
		$blocks []= $this->findRaidLoot('Halloween', 'Solo Instance', $context);
		$window = B::window('Halloween loot')->add(...$blocks);
		$context->reply($window->asDocument());
	}

	/**
	 * Show the LoX bosses and what symbiants they drop
	 *
	 * @author Nadyita
	 */
	#[NCA\HandlesCommand('lox')]
	#[NCA\Help\Group('loot-lox')]
	public function loxCommand(CmdContext $context): void {
		$window = B::window('LoX Hub Loot')->add(
			B::section(B::cmd('vortexx', 'Ground Chief Vortexx'), B::ul()
				->addItem('Eye')
				->addItem('Left Arm')
				->addItem('Right Wrist')
				->addItem('Waist')),
			B::section(B::cmd('12m', 'The Xan (aka 12-man)'), B::ul()
				->addItem('Ear')
				->addItem('Right Arm')
				->addItem('Right Hand')
				->addItem('Thigh')
				->addItem('Feet')),
			B::section(B::cmd('mitaar', 'The Alien Threat (aka Mitaar)'), B::ul()
				->addItem('Brain')
				->addItem('Chest')
				->addItem('Left Wrist')
				->addItem('Left Hand')),
		);
		$context->reply($window->asDocument());
	}

	/** The loot of one raid category: pagebreak, heading and one paragraph per item */
	public function findRaidLoot(string $raid, string $category, CmdContext $context): Document {
		return B::document(
			B::pagebreak(),
			B::h2($category),
			...$this->getLootLines($raid, $category, $context),
		);
	}

	/** @return array<string,InlineContent> */
	protected function getApfItems(): array {
		$itemlink = [];
		$itemlink['ICE'] = B::item(257_968, 257_968, 1, 'Hacker ICE-Breaker Source');
		$itemlink['BOARD'] = B::item(257_706, 257_706, 1, "Kyr'Ozch Helmet");
		$itemlink['APE'] = B::item(257_960, 257_960, 250, 'Action Probability Estimator');
		$itemlink['DGRV'] = B::item(257_962, 257_962, 250, 'Dynamic Gas Redistribution Valves');
		$itemlink['KBAP'] = B::item(257_529, 257_529, 1, "Kyr'Ozch Battlesuit Audio Processor");
		$itemlink['KVPU'] = B::item(257_533, 257_533, 1, "Kyr'Ozch Video Processing Unit");
		$itemlink['KRI'] = B::item(257_531, 257_531, 1, "Kyr'Ozch Rank Identification");
		$itemlink['ICEU'] = B::item(257_110, 257_110, 1, 'Intrusion Countermeasure Electronics Upgrade');
		$itemlink['OTAE'] = B::item(257_112, 257_112, 1, 'Omni-Tek Award - Exemplar');
		$itemlink['CMP'] = B::item(257_113, 257_113, 1, 'Clan Merits - Paragon');
		$itemlink['EMCH'] = B::item(257_379, 257_379, 200, "Extruder's Molybdenum Crash Helmet");
		$itemlink['CKCNH'] = B::item(257_115, 257_115, 200, "Conscientious Knight Commander Nizno's Helmet");
		$itemlink['SKCGH'] = B::item(257_114, 257_114, 200, "Sworn Knight Commander Genevra's Helmet");
		$itemlink['BCOH'] = B::item(257_383, 257_383, 300, "Blackmane's Combined Officer's Headwear");
		$itemlink['GCCH'] = B::item(257_381, 257_381, 300, "Gannondorf's Combined Commando's Headwear");
		$itemlink['HCSH'] = B::item(257_384, 257_384, 300, "Haitte's Combined Sharpshooter's Headwear");
		$itemlink['OCPH'] = B::item(257_377, 257_377, 300, "Odum's Combined Paramedic's Headwear");
		$itemlink['SCMH'] = B::item(257_380, 257_380, 300, "Sillum's Combined Mercenary's Headwear");
		$itemlink['YCSH'] = B::item(257_382, 257_382, 300, "Yakomo's Combined Scout's Headwear");
		$itemlink['HLOA'] = B::item(257_128, 257_128, 300, 'High Lord of Angst');
		$itemlink['SKR2'] = B::item(257_967, 257_967, 300, "Silenced Kyr'Ozch Rifle - Type 2");
		$itemlink['SKR3'] = B::item(257_131, 257_131, 300, "Silenced Kyr'Ozch Rifle - Type 3");
		$itemlink['ASC'] = B::item(257_126, 257_126, 300, 'Amplified Sleek Cannon');
		$itemlink['IAPU'] = B::item(257_959, 257_959, 1, 'Inertial Adjustment Processing Unit');
		$itemlink['HVBCP'] = B::item(257_119, 257_119, 300, "Hadrulf's Viral Belt Component Platform");
		$itemlink['NAC'] = B::item(257_963, 257_963, 250, 'Notum Amplification Coil');
		$itemlink['TAHSC'] = B::item(257_124, 257_124, 300, 'Twice Augmented Hellspinner Shock Cannon');
		$itemlink['ONC'] = B::item(257_118, 257_118, 250, "ObiTom's Nano Calculator");
		$itemlink['AKC12'] = B::item(257_143, 257_143, 300, "Amplified Kyr'Ozch Carbine - Type 12");
		$itemlink['AKC13'] = B::item(257_142, 257_142, 300, "Amplified Kyr'Ozch Carbine - Type 13");
		$itemlink['AKC5'] = B::item(257_144, 257_144, 300, "Amplified Kyr'Ozch Carbine - Type 5");
		$itemlink['ERU'] = B::item(257_961, 257_961, 250, 'Energy Redistribution Unit');
		$itemlink['BOB'] = B::item(257_147, 257_147, 300, 'Blades of Boltar');
		$itemlink['DVLPR'] = B::item(257_116, 257_116, 1, "De'Valos Lava Protection Ring");
		$itemlink['VLRD'] = B::item(257_964, 257_964, 250, 'Visible Light Remodulation Device');
		$itemlink['DVRPR'] = B::item(257_117, 257_117, 1, "De'Valos Radiation Protection Ring");
		$itemlink['SSSS'] = B::item(257_141, 257_141, 300, 'Scoped Salabim Shotgun Supremo');
		$itemlink['EPP'] = B::item(258_345, 258_345, 300, "Explosif's Polychromatic Pillows");
		$itemlink['VNGW'] = B::item(257_123, 257_123, 300, 'Vektor ND Grand Wyrm');
		return $itemlink;
	}

	/** The loot blocks all Alien Playfield sectors share: CRU, token/credit items and token board */
	private function apfCommonItems(string $tokenItemsNote): Document {
		$itemlink = $this->getApfItems();
		return B::document(
			B::p(
				B::img('rdb:257196'),
				B::br(),
				'Name: ',
				$itemlink['ICE'],
				B::br(),
				'Purpose: ',
				$itemlink['ICEU'],
				B::br(),
				'Note: ',
				B::strong('Drops on all Alien Playfield 5 times from the Boss.'),
			),
			B::p(
				B::img('rdb:218775'),
				B::br(),
				'Name: ',
				$itemlink['KBAP'],
				B::br(),
				B::img('rdb:218758'),
				B::br(),
				'Name: ',
				$itemlink['KVPU'],
				B::br(),
				B::img('rdb:218768'),
				B::br(),
				'Name: ',
				$itemlink['KRI'],
				B::br(),
				'Purpose: ',
				B::strong(
					"Kyr'Ozch Rank Identification, ".
					"Kyr'Ozch Video Processing Unit ".
					'and Kyr\'Ozch Battlesuit Audio Processor '.
					'can be traded at your faction vendor at the Alien Playfield Bar '.
					'for Tokens or Credits.'
				),
				B::br(),
				'Note: ',
				B::strong($tokenItemsNote),
			),
			B::p(B::img('rdb:230855'), B::br(), 'Name: ', $itemlink['BOARD'], B::br(), 'Purpose:'),
			B::ul()
				->addItem($itemlink['OTAE'])
				->addItem($itemlink['CMP']),
			B::p('Note: ', B::strong('Drops on all Alien Playfield from the Boss.')),
		);
	}

	/** Where the GUPHs spawn on Halloween */
	private function guphLocations(): Content {
		return B::ul()
			->addItem(B::text('Level 10-50: ', B::waypoint(x: 504, y: 306, pf: 791, label: 'Holes in the Wall')))
			->addItem(B::text('Level 50-100: ', B::waypoint(x: 1_411, y: 1_428, pf: 790, label: 'Stret West Bank')))
			->addItem(B::text('Level 100-150: ', B::waypoint(x: 850, y: 1_460, pf: 635, label: '2HO east of the grid')))
			->addItem(B::text('Level 125-180: ', B::waypoint(x: 1_960, y: 942, pf: 760, label: '4 Holes at the ferry')))
			->addItem(B::text('Level 150-200: ', B::waypoint(x: 1_770, y: 2_391, pf: 650, label: 'Upper Stret East Bank')))
			->addItem(B::text('Level 200-250: ', B::waypoint(x: 1_266, y: 1_889, pf: 665, label: 'Broken Shores along the river')))
			->addItem('Level 1-300: Notum Mining Area');
	}

	/**
	 * The loot items with their action links, icons and comments: one line per
	 * item, or one paragraph per item when the pictures are shown
	 *
	 * @return list<Content>
	 */
	private function getLootLines(string $raid, string $category, CmdContext $context): array {
		$sender = $context->char->name;

		$loot = $this->db->table(RaidLoot::getTable(), 'r')
					->whereIlike('r.raid', $raid)
					->whereIlike('r.category', $category)
					->asObj(RaidLoot::class);
		$aoids = $loot->whereNotNull('aoid')->pluckInts('aoid')->toList();
		$itemsByID = $this->itemsController->getByIDs(...$aoids)->keyByInt('highid');
		$names = $loot->whereNull('aoid')->pluckStrings('name')->toList();
		$itemsByName = $this->itemsController->getByNames(...$names)->keyByString('name');
		foreach ($loot as $item) {
			if (isset($item->aoid)) {
				$item->item = $itemsByID->get($item->aoid);
			} else {
				$item->item = $itemsByName->get($item->name);
			}
		}

		if ($loot->isEmpty()) {
			throw new Exception("No loot for type {$raid} found in the database");
		}
		$auctionsEnabled = false;
		$rafflesEnabled = false;
		$lootEnabled = false;
		if (isset($context->permissionSet)) {
			$auctionsEnabled = $this->commandManager->cmdExecutable(AuctionController::CMD_BID_AUCTION, $sender, $context->permissionSet);
			$rafflesEnabled = $this->commandManager->cmdExecutable(RaffleController::CMD_RAFFLE_MANAGE, $sender, $context->permissionSet);
			$lootEnabled = $this->commandManager->cmdExecutable(LootController::CMD_LOOT_MANAGE, $sender, $context->permissionSet);
		}

		$lines = [];
		$showLootPics = $this->showRaidLootPics;
		foreach ($loot as $row) {
			$actions = [];
			if ($lootEnabled && $this->showLootLootLinks) {
				$actions []= B::cmd("loot add {$row->id}", 'loot');
			}
			if ($lootEnabled && $auctionsEnabled && $this->showLootAuctionLinks) {
				$actions []= B::cmd("loot auction {$row->id}", 'auction');
			}
			if ($lootEnabled && $rafflesEnabled && $this->showLootRaffleLinks) {
				$actions []= B::cmd("loot raffle {$row->id}", 'raffle');
			}

			$line = [];
			if (isset($row->item) && $showLootPics) {
				$line []= $row->item->itemLink(null, $row->item->iconImage());
			} else {
				if (count($actions)) {
					$line []= B::text('[', B::join($actions, '] ['), '] - ');
				}
				$line []= isset($row->item)
					? $row->item->itemLink(null, $row->name)
					: B::strong($row->name);
			}
			if ($showLootPics && isset($row->item)) {
				$line []= B::br();
				$line []= B::strong($row->name);
			}
			if ($row->multiloot > 1) {
				$line []= ' x' . $row->multiloot;
			}
			if (strlen($row->comment) > 0) {
				$line []= ' (';
				$line []= StoredText::display($this->markup, $row->comment);
				$line []= ')';
			}
			if ($showLootPics) {
				$line []= B::br();
				$line []= B::cmd("loot add {$row->id}", 'To Loot');
			}
			$lines []= B::text(...$line);
		}
		if ($showLootPics) {
			// With pictures, every item is a paragraph of its own
			return array_map(static fn (InlineContent $line): Content => B::p($line), $lines);
		}
		if (!count($lines)) {
			return [];
		}
		return [B::p(B::join($lines, B::br()))];
	}
}
