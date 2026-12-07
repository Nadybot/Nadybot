<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE;

use Amp\Http\Client\{HttpClientBuilder, Request};
use Amp\TimeoutCancellation;
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Node\Align;
use EventSauce\ObjectHydrator\UnableToHydrateObject;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	Attributes\Parameter\StrChoice,
	BotRunner,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	EventManager,
	Events\ConnectEvent,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	Nadybot,
	ParamClass\PDuration,
	ParamClass\PTowerSite,
	Routing\Source,
	Safe,
	Text,
	Types\AccessLevel,
	Types\Dimension,
	Types\Faction,
	Types\Playfield
};
use Nadybot\Core\Modules\PLAYER_LOOKUP\PlayerManager;
use Nadybot\Core\Types\{TemplateFormat, TitleLevel};
use Nadybot\Modules\LEVEL_MODULE\LevelController;
use Nadybot\Modules\PVP_MODULE\FeedMessage\{TowerAttack, TowerOutcome};
use Nadybot\Modules\TIMERS_MODULE\{Alert, Timer, TimerController};
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Safe\Exceptions\JsonException;

#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\EmitsMessages('pvp', 'gas-change-clan'),
	NCA\EmitsMessages('pvp', 'gas-change-neutral'),
	NCA\EmitsMessages('pvp', 'gas-change-omni'),
	NCA\EmitsMessages('pvp', 'site-planted-clan'),
	NCA\EmitsMessages('pvp', 'site-planted-neutral'),
	NCA\EmitsMessages('pvp', 'site-planted-omni'),
	NCA\EmitsMessages('pvp', 'site-destroyed-clan'),
	NCA\EmitsMessages('pvp', 'site-destroyed-neutral'),
	NCA\EmitsMessages('pvp', 'site-destroyed-omni'),
	NCA\EmitsMessages('pvp', 'tower-destroyed-clan'),
	NCA\EmitsMessages('pvp', 'tower-destroyed-neutral'),
	NCA\EmitsMessages('pvp', 'tower-destroyed-omni'),
	NCA\EmitsMessages('pvp', 'tower-planted-clan'),
	NCA\EmitsMessages('pvp', 'tower-planted-neutral'),
	NCA\EmitsMessages('pvp', 'tower-planted-omni'),
	NCA\EmitsMessages('pvp', 'site-hot-clan'),
	NCA\EmitsMessages('pvp', 'site-hot-neutral'),
	NCA\EmitsMessages('pvp', 'site-hot-omni'),
	NCA\EmitsMessages('pvp', 'site-cold-clan'),
	NCA\EmitsMessages('pvp', 'site-cold-neutral'),
	NCA\EmitsMessages('pvp', 'site-cold-omni'),
	NCA\EmitsMessages('pvp', 'unplanted-sites'),
	NCA\DefineCommand(
		command: 'nw',
		description: 'Perform Notum Wars commands',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'nw hot',
		alias: 'hot',
		description: 'Show sites which are hot',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'nw free',
		alias: 'unplanted',
		description: 'Show all unplanted sites',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'nw sites',
		alias: 'sites',
		description: 'Show all sites of an org',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'nw timer',
		description: 'Start a plant timer for a site',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'nw towerqty',
		alias: 'towerqty',
		description: 'Show how many towers each level is allowed to plant',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'nw types',
		alias: 'towertype',
		description: 'Show the level ranges for tower types',
		accessLevel: AccessLevel::Guest,
	),
]
/*#[
	NCA\DefineCommand(
		command: "nw test",
		description: "Run some sanity tests",
		accessLevel: "admin",
	),
]*/
class NotumWarsController extends ModuleInstance {
	public const string TOWER_API = 'https://towers.aobots.org/api/sites/';

	/**
	 * Breakpoints of QLs that start a new tower type
	 *
	 * @var array<int,int>
	 */
	public const array TOWER_TYPE_QLS = [
		34 => 2,
		82 => 3,
		129 => 4,
		177 => 5,
		201 => 6,
		226 => 7,
	];

	/** Fixed attack history for test runs, so the tests don't depend on the live tower wars */
	private const string TEST_ATTACKS_URL = 'https://confs.nadybot.org/attacks.json';

	/** Fixed victory history for test runs, so the tests don't depend on the live tower wars */
	private const string TEST_OUTCOMES_URL = 'https://confs.nadybot.org/outcomes.json';

	/** URL of the tower attack history API */
	#[NCA\Setting\Text(accessLevel: AccessLevel::Admin)]
	public string $towerAttacksApiUrl = 'https://towers.aobots.org/api/attacks/';

	/** URL of the tower victory history API */
	#[NCA\Setting\Text(accessLevel: AccessLevel::Admin)]
	public string $towerOutcomesApiUrl = 'https://towers.aobots.org/api/outcomes/';

	/** @var array<int,PlayfieldState> */
	public array $state = [];

	/** @var list<TowerAttack> */
	public array $attacks = [];

	/** @var list<TowerOutcome> */
	public array $outcomes = [];

	/** By what to group hot/penaltized sites */
	#[NCA\Setting\Options(options: [
		'Playfield' => 1,
		'Title level' => 2,
		'Org' => 3,
		'Faction' => 4,
	])]
	public int $groupHotTowers = 1;

	/** Where to display tower plant timers */
	#[NCA\Setting\Options(options: [
		'priv' => 1,
		'org' => 2,
		'priv+org' => 3,
	])]
	public int $plantTimerChannel = 3;

	/** Automatically start a plant-timer when a site goes down */
	#[NCA\Setting\Boolean]
	public bool $autoPlantTimer = false;

	/** Show hot sites in the future as if it was that time */
	#[NCA\Setting\Boolean]
	public bool $hotFutureSitesAssume = true;

	/** Automatically fetch breed and gender of attackers from PORK (slow) */
	#[NCA\Setting\Boolean]
	public bool $towerAttackExtraInfo = false;

	/** Limit "Most Recent Attacks" to this duration */
	#[NCA\Setting\TimeOrOff(options: [
		'off', '1d', '3d', '7d', '14d', '31d',
	])]
	public int $mostRecentAttacksAge = 7 * 24 * 3_600;

	/** Limit "Most Recent Victories" to this duration */
	#[NCA\Setting\TimeOrOff(options: [
		'off', '1d', '3d', '7d', '14d', '31d',
	])]
	public int $mostRecentOutcomesAge = 14 * 24 * 3_600;

	/** Format of gas-change-messages */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		exampleValues: [
			...FeedMessage\SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,

			'gas-old' => '5%',
			'c-gas-old' => '<green>5%</green>',
			'gas-new' => '75%',
			'c-gas-new' => '<red>75%</red>',
			'details' => '<item id="301560" ql="30">details</item>',
			'site-short' => 'WW 6',
			'c-site-short' => '<neutral>WW 6</neutral>',
		],
		options: [
			'{c-site-short} {?gas-old:{c-gas-old} -> }{c-gas-new} [{details}]',
			'{c-site-short} {?gas-old:{c-gas-old} -> }{c-gas-new}',
			'{c-site-short} {site-min-ql}{?site-ct-ql:/<strong>{site-ct-ql}</strong>}/{site-max-ql} {?gas-old:{c-gas-old} -> }{c-gas-new}',
			'{c-site-short} {?site-org-name:({c-site-org-name}, QL <strong>{site-ct-ql}</strong>) }{?gas-old:{c-gas-old} -> }{c-gas-new}',
			'<strong>{site-short}</strong> {?gas-old:{c-gas-old} -> }{c-gas-new}{?site-org-name: ({c-site-org-name}, QL <strong>{site-ct-ql}</strong>)}',
			'{c-site-short} went {?gas-old:from {c-gas-old} }to {c-gas-new} [{details}]',
			'{c-site-short} went {?gas-old:from {c-gas-old} }to {c-gas-new}',
		],
		help: 'gas_change_format.aoxml',
	)]
	public string $gasChangeFormat = '{c-site-short} {?gas-old:{c-gas-old} -> }{c-gas-new}';

	/** Format of site-cold messages */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		exampleValues: [
			...FeedMessage\SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,

			'gas-old' => '5%',
			'c-gas-old' => '<green>5%</green>',
			'gas-new' => '75%',
			'c-gas-new' => '<red>75%</red>',
			'details' => '<item id="301560" ql="30">details</item>',
			'site-short' => 'WW 6',
			'c-site-short' => '<neutral>WW 6</neutral>',
		],
		options: [
			'{c-site-short} {?gas-old:{c-gas-old} -> }{c-gas-new}',
			'{c-site-short} {?gas-old:{c-gas-old} -> }{c-gas-new} [{details}]',
			'{c-site-short} is now <red>cold</red>',
			'{c-site-short} is now <red>cold</red> [{details}]',
			'{c-site-short} went {?gas-old:from {c-gas-old} }to {c-gas-new}',
			'{c-site-short} went {?gas-old:from {c-gas-old} }to {c-gas-new} [{details}]',
		],
		help: 'site_goes_cold_format.aoxml',
	)]
	public string $siteGoesColdFormat = '{c-site-short} is now <red>cold</red> [{details}]';

	/** Format of site-hot messages */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		exampleValues: [
			...FeedMessage\SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,

			'gas-old' => '75%',
			'c-gas-old' => '<red>75%</red>',
			'gas-new' => '25%',
			'c-gas-new' => '<green>25%</green>',
			'details' => '<item id="301560" ql="30">details</item>',
			'site-short' => 'WW 6',
			'c-site-short' => '<neutral>WW 6</neutral>',
		],
		options: [
			'{c-site-short} {?gas-old:{c-gas-old} -> }{c-gas-new}',
			'{c-site-short} {?gas-old:{c-gas-old} -> }{c-gas-new} [{details}]',
			'{c-site-short} is now <green>hot</green>',
			'{c-site-short} is now <green>hot</green> [{details}]',
			'{c-site-short} {?site-org-name:({c-site-org-name}, QL <strong>{site-ct-ql}</strong>) }is now <green>hot</green>',
			'{c-site-short} {?site-org-name:({c-site-org-name}, QL <strong>{site-ct-ql}</strong>) }is now <green>hot</green> [{details}]',
			'{c-site-short} {site-min-ql}{?site-ct-ql:/<strong>{site-ct-ql}</strong>}/{site-max-ql} is now <green>hot</green>',
			'{c-site-short} {site-min-ql}{?site-ct-ql:/<strong>{site-ct-ql}</strong>}/{site-max-ql} is now <green>hot</green> [{details}]',
			'{c-site-short} went {?gas-old:from {c-gas-old} }to {c-gas-new}',
			'{c-site-short} went {?gas-old:from {c-gas-old} }to {c-gas-new} [{details}]',
		],
		help: 'site_goes_cold_format.aoxml',
	)]
	public string $siteGoesHotFormat = '{c-site-short} is now <green>hot</green> [{details}]';

	/** Format of site-planted messages */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		exampleValues: [
			...FeedMessage\SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,

			'details' => '<item id="301560" ql="30">details</item>',
			'site-short' => 'WW 6',
			'c-site-short' => '<neutral>WW 6</neutral>',
		],
		options: [
			'{c-site-short} (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) planted [{details}]',
			'<strong>{site-short}</strong> (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) planted [{details}]',
			'{c-site-short} (QL {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql}, {c-site-org-name}) planted [{details}]',
			'<strong>{site-short}</strong> (QL {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql}, {c-site-org-name}) planted [{details}]',
			'{c-site-short} @ QL <strong>{site-ct-ql}</strong> planted by {c-site-org-name} [{details}]',
			'<strong>{site-short}</strong> @ QL <strong>{site-ct-ql}</strong> planted by {c-site-org-name} [{details}]',
			'{c-site-short} {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql} planted by {c-site-org-name} [{details}]',
			'<strong>{site-short}</strong> {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql} planted by {c-site-org-name} [{details}]',
		],
		help: 'site_planted_format.aoxml',
	)]
	public string $sitePlantedFormat = '{c-site-short} (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) planted [{details}]';

	/** Format of site-destroyed messages */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		exampleValues: [
			...FeedMessage\SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,

			'details' => '<item id="301560" ql="30">details</item>',
			'site-short' => 'WW 6',
			'c-site-short' => '<neutral>WW 6</neutral>',
		],
		options: [
			'{c-site-short} (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) destroyed [{details}]',
			'<strong>{site-short}</strong> (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) destroyed [{details}]',
			'{c-site-short} @ QL <strong>{site-ct-ql}</strong> destroyed [{details}]',
			'<strong>{site-short}</strong> @ QL <strong>{site-ct-ql}</strong> destroyed [{details}]',
			'{c-site-short} {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql} destroyed [{details}]',
			'<strong>{site-short}</strong> {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql} destroyed [{details}]',
			'{c-site-short} (QL {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql}, {c-site-org-name}) was destroyed [{details}]',
			'<strong>{site-short}</strong> (QL {site-min-ql}/<strong>{site-ct-ql}</strong>/{site-max-ql}, {c-site-org-name}) was destroyed [{details}]',
		],
		help: 'site_destroyed_format.aoxml',
	)]
	public string $siteDestroyedFormat = '{c-site-short} (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) destroyed [{details}]';

	/** Format of tower-destroyed/tower-planted messages */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		exampleValues: [
			...FeedMessage\SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,

			'details' => '<item id="301560" ql="30">details</item>',
			'site-short' => 'WW 6',
			'c-site-short' => '<neutral>WW 6</neutral>',
			'tower-action' => 'plant',
			'tower-type' => 'turret',
			'tower-delta' => '+1',
			'c-tower-delta' => '<green>+1</green>',
			'c-site-num-turrets' => '<green>5 turrets</green>',
			'c-site-num-conductors' => '0 conductors',
		],
		options: [
			'{c-site-short} {tower-type}s {c-tower-delta} [{details}]',
			'{c-site-short} (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) {tower-action}ed 1 {tower-type}',
			'{c-site-short} (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) {c-tower-delta} {tower-type}',
			'{c-site-short} (QL <strong>{site-ct-ql}</strong>, {c-site-org-name}) {c-site-num-turrets}, {c-site-num-conductors}',
		],
		help: 'site_tower_change_format.aoxml',
	)]
	public string $siteTowerChangeFormat = '{c-site-short} {tower-type}s {c-tower-delta} [{details}]';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private HttpClientBuilder $http;

	#[NCA\Inject]
	private SiteTrackerController $siteTracker;

	#[NCA\Inject]
	private MessageHub $msgHub;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private LevelController $lvlCtrl;

	#[NCA\Inject]
	private TimerController $timerController;

	#[NCA\Inject]
	private DB $db;

	/** Announce unplanted sites via pvp(unplanted-sites) */
	#[NCA\Timer(interval: '1h')]
	public function announceUnplantedSites(): void {
		$unplantedSites = $this->getUnplantedSites();
		if (!count($unplantedSites)) {
			return;
		}
		$label = B::count(count($unplantedSites), 'unplanted site');
		$msg = B::document(B::p(
			(count($unplantedSites) > 1) ? 'There are ' : 'There is ',
			B::window($label)->add(...$unplantedSites)->link($label),
			' for grab',
		));
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->prependPath(new Source('pvp', 'unplanted-sites'));
		$this->msgHub->handle($rMsg);
	}

	/** Check if there is a Tower-API for the given dimension */
	public function supportsTowerAPI(int $dimension): bool {
		return $dimension === Dimension::RK5->value;
	}

	/** Load all towers from the API */
	#[NCA\HandlesEvent]
	public function initTowersFromApi(?ConnectEvent $event=null): void {
		if (!$this->supportsTowerAPI($this->config->main->dimension)) {
			return;
		}
		$client = $this->http->build();

		$response = $client->request(new Request(self::TOWER_API));
		if ($response->getStatus() !== 200) {
			$this->logger->error('Error calling the tower-api: HTTP-code {code}', [
				'code' => $response->getStatus(),
			]);
			return;
		}
		$body = $response->getBody()->buffer(new TimeoutCancellation(60, 'Parsing towers was too slow'));
		try {
			$json = Safe::jsonDecode($body, Type\vec(Type\dict(Type\string(), Type\mixed())));

			$sites = Hydrator::hydrateObjects(FeedMessage\SiteUpdate::class, $json)->getIterator();
			foreach ($sites as $site) {
				$this->updateSiteInfo($site);
			}
		} catch (JsonException $e) {
			$this->logger->error('Invalid tower-data received: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		} catch (UnableToHydrateObject | Type\Exception\AssertException $e) {
			$this->logger->error('Unable to parse tower-api: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		}
	}

	#[NCA\Setup]
	public function setup(): void {
		$this->attacks = $this->db->table(DBTowerAttack::getTable())
			->where('timestamp', '>=', time() - 6 * 3_600)
			->orderByDesc('timestamp')
			->asObj(DBTowerAttack::class)
			->map(static function (DBTowerAttack $attack): FeedMessage\TowerAttack {
				return $attack->toTowerAttack();
			})
			->toList();

		$this->outcomes = $this->db->table(DBOutcome::getTable())
			->where('timestamp', '>=', time() - 7_200)
			->orderByDesc('timestamp')
			->asObj(DBOutcome::class)
			->map(static function (DBOutcome $outcome): TowerOutcome {
				return $outcome->toTowerOutcome();
			})
			->toList();
	}

	/** Load all attacks from the API */
	#[NCA\HandlesEvent]
	public function initAttacksFromApi(?ConnectEvent $event=null): void {
		$testRun = BotRunner::getArguments()->testRun;
		if (!$testRun && !$this->supportsTowerAPI($this->config->main->dimension)) {
			return;
		}
		$client = $this->http->build();
		if ($testRun) {
			$uri = self::TEST_ATTACKS_URL;
		} else {
			/** @var ?int */
			$maxTS = $this->db->table(DBTowerAttack::getTable())->max('timestamp');
			$maxTS ??= time() - 31*3_600*24;
			$uri = $this->towerAttacksApiUrl . '?' . http_build_query(['since' => $maxTS+1]);
		}

		$response = $client->request(new Request($uri));
		if ($response->getStatus() !== 200) {
			$this->logger->error('Error calling the attacks-api: HTTP-code {code}', [
				'code' => $response->getStatus(),
			]);
			return;
		}
		$body = $response->getBody()->buffer();
		try {
			$json = Safe::jsonDecode($body, Type\vec(Type\dict(Type\string(), Type\mixed())));

			$attacks = Hydrator::hydrateObjects(FeedMessage\TowerAttack::class, $json)->getIterator();

			foreach ($attacks as $attack) {
				$breedRequired = !isset($attack->attacker->breed)
					&& $this->towerAttackExtraInfo;
				$infoMissing = !isset($attack->attacker->level)
					|| !isset($attack->attacker->faction);
				if (
					isset($attack->attacker->character_id)
					&& ($breedRequired || $infoMissing)
				) {
					$player = $this->playerManager->byName($attack->attacker->name);
					$attack->addLookups($player);
				}
				$attInfo = DBTowerAttack::fromTowerAttack($attack);
				$this->db->insert($attInfo);
			}

			$this->attacks = [];
			// All attacks from up to 6h ago that penalize can influence the current hot-duration
			$this->db->table(DBTowerAttack::getTable())
				->where('timestamp', '>=', time() - 6 * 3_600)
				->asObj(DBTowerAttack::class)
				->each(function (DBTowerAttack $attack): void {
					$this->registerAttack($attack->toTowerAttack());
				});
		} catch (JsonException $e) {
			$this->logger->error('Invalid attack-data received: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		} catch (UnableToHydrateObject | Type\Exception\AssertException $e) {
			$this->logger->error('Unable to parse attack-api: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		}
	}

	/** Load all tower outcomes from the API */
	#[NCA\HandlesEvent]
	public function initOutcomesFromApi(?ConnectEvent $event=null): void {
		$testRun = BotRunner::getArguments()->testRun;
		if (!$testRun && !$this->supportsTowerAPI($this->config->main->dimension)) {
			return;
		}
		$client = $this->http->build();
		if ($testRun) {
			$uri = self::TEST_OUTCOMES_URL;
		} else {
			/** @var ?int */
			$maxTS = $this->db->table(DBOutcome::getTable())->max('timestamp');
			$maxTS ??= time() - 31*3_600*24;
			$uri = $this->towerOutcomesApiUrl . '?' . http_build_query(['since' => $maxTS+1]);
		}

		$response = $client->request(new Request($uri));
		if ($response->getStatus() !== 200) {
			$this->logger->error('Error calling the outcome-api: HTTP-code {code}', [
				'code' => $response->getStatus(),
			]);
			return;
		}
		$body = $response->getBody()->buffer();
		try {
			$json = Safe::jsonDecode($body, Type\vec(Type\dict(Type\string(), Type\mixed())));

			$outcomes = Hydrator::hydrateObjects(FeedMessage\TowerOutcome::class, $json)->getIterator();

			foreach ($outcomes as $outcome) {
				$this->db->insert(DBOutcome::fromTowerOutcome($outcome));
				$this->outcomes []= $outcome;
			}
			$this->outcomes = $this->db->table(DBOutcome::getTable())
				->where('timestamp', '>=', time() - 7_200)
				->orderByDesc('timestamp')
				->asObj(DBOutcome::class)
				->map(static function (DBOutcome $outcome): TowerOutcome {
					return $outcome->toTowerOutcome();
				})
				->toList();
		} catch (JsonException $e) {
			$this->logger->error('Invalid outcome-data received: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		} catch (UnableToHydrateObject | Type\Exception\AssertException $e) {
			$this->logger->error('Unable to parse outcome-api: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		}
	}

	/**
	 * Get a flat collection of all enabled tower sites
	 *
	 * @return Collection<int,FeedMessage\SiteUpdate>
	 */
	public function getEnabledSites(): Collection {
		/** @var Collection<int,FeedMessage\SiteUpdate> */
		$result = new Collection();
		foreach ($this->state as $pfId => $sites) {
			foreach ($sites as $siteId => $site) {
				if ($site->enabled) {
					$result->push($site);
				}
			}
		}
		return $result;
	}

	/** Update the state of a site with the data given */
	public function updateSiteInfo(FeedMessage\SiteUpdate $site): void {
		$playfield = $site->playfield;
		$pfState = $this->state[$playfield->value] ?? new PlayfieldState($playfield);
		$pfState[$site->site_id] = clone $site;
		$this->state[$playfield->value] = $pfState;
	}

	/** Add the given attack to the attack cache */
	public function registerAttack(FeedMessage\TowerAttack $attack): void {
		$this->attacks = (new Collection([$attack, ...$this->attacks]))
			->where('timestamp', '>=', time() - 6 * 3_600)
			->toList();
	}

	/** Update tower information from the API */
	#[NCA\HandlesEvent]
	public function updateSiteInfoFromFeed(Event\SiteUpdateEvent $event): void {
		$oldSite = $this->state[$event->site->playfield->value][$event->site->site_id] ?? null;
		$this->updateSiteInfo($event->site);
		$site = $event->site;
		$pf = $site->playfield;
		if (!isset($oldSite->ct_pos) && isset($site->ct_pos)) {
			$this->handleSitePlanted($site);
		} elseif (isset($oldSite->ct_pos) && !isset($site->ct_pos)) {
			$this->handleSiteDestroyed($oldSite, $site);
		} elseif (isset($oldSite)) {
			$this->handleSiteTowerChange($oldSite, $site);
		}
	}

	/** Update tower outcomes from the API */
	#[NCA\HandlesEvent]
	public function updateTowerOutcomeInfoFromFeed(Event\TowerOutcomeEvent $event): void {
		$dbOutcome = DBOutcome::fromTowerOutcome($event->outcome);
		$this->db->insert($dbOutcome);
		$this->outcomes = (new Collection([$event->outcome, ...$this->outcomes]))
			->where('timestamp', '>=', time() - 3_600)
			->toList();
	}

	/** Update tower attacks from the API */
	#[NCA\HandlesEvent]
	public function updateTowerAttackInfoFromFeed(Event\TowerAttackEvent $event): void {
		$attack = $event->attack;
		$attacker = $attack->attacker;
		$this->registerAttack($attack);
		$breedRequired = !isset($attacker->breed) && $this->towerAttackExtraInfo;
		$infoMissing = !isset($attacker->level) || !isset($attacker->faction);
		$player = $this->playerManager->findInDb($attacker->name, $this->config->main->dimension);
		if (isset($player)) {
			$attack->addLookups($player);
		} elseif (isset($attacker->character_id) && ($breedRequired || $infoMissing)) {
			$player = $this->playerManager->byName($attacker->name);
			$attack->addLookups($player);
		}
		$site = $this->state[$attack->playfield->value][$attack->site_id]??null;
		if (isset($site)) {
			$attack->ql ??= $site->ql;
		}
		$attInfo = DBTowerAttack::fromTowerAttack($attack);
		$this->db->insert($attInfo);
		$infoEvent = new Event\TowerAttackInfoEvent($attack, $site);
		$this->eventManager->dispatch($infoEvent);
		if (isset($player)) {
			return;
		}
		// If we're still missing whois-data, fill it in 1s-30s later
		// so we don't flood PORK
		EventLoop::delay(random_int(1, 30), function () use ($attack): void {
			$player = $this->playerManager->byName($attack->attacker->name);
			$attack->addLookups($player);
			$attInfo = DBTowerAttack::fromTowerAttack($attack);
			$this->db->update(
				$attInfo,
				['playfield_id', 'site_id', 'timestamp', 'def_org', 'att_name'],
			);
		});
	}

	/** Update gas information from the API */
	#[NCA\HandlesEvent]
	public function updateGasInfoFromFeed(Event\GasUpdateEvent $event): void {
		$site = $this->state[$event->gas->playfield->value][$event->gas->site_id] ?? null;
		if (!isset($site)) {
			return;
		}
		$pf = $site->playfield;
		if ($site->gas === $event->gas->gas) {
			return;
		}
		$oldGas = isset($site->gas) ? new Gas($site->gas) : null;
		$newGas = new Gas($event->gas->gas);
		$site->gas = $event->gas->gas;
		$this->unpenalizeAttacksFromSiteOwner($site);
		$tokens = array_merge(
			$site->getTokens(),
			$pf->getTokens(),
			[
				'gas-old' => isset($oldGas) ? "{$oldGas->gas}%" : null,
				'gas-new' => "{$event->gas->gas}%",
				'c-gas-new' => $newGas->styled(),
				'c-gas-old' => isset($oldGas) ? $oldGas->styled() : null,
				'site-short' => "{$pf->short()} {$site->site_id}",
				'c-site-short' => isset($site->org_faction)
					? $site->org_faction->styled("{$pf->short()} {$site->site_id}")
					: B::strong("{$pf->short()} {$site->site_id}"),
			]
		);
		$tokens['details'] = $this->detailsLink($site, $pf);
		$color = ($site->org_faction ?? Faction::Neutral)->lower();
		$msg = $this->markup->renderTemplate($this->gasChangeFormat, TemplateFormat::AoXml, $tokens);
		$rMessage = $this->markup->routableMessage($msg);
		$rMessage->prependPath(new Source('pvp', "gas-change-{$color}"));
		$this->msgHub->handle($rMessage);
		$this->siteTracker->fireEvent($this->markup->routableMessage($msg), $site, 'gas-change');

		if ($newGas->gas === 75 && $oldGas?->gas !== 75 && isset($site->org_faction)) {
			$source = "site-cold-{$site->org_faction->lower()}";
			$trackerSource = 'site-cold';
			$msg = $this->markup->renderTemplate($this->siteGoesColdFormat, TemplateFormat::AoXml, $tokens);
		} elseif ($newGas->gas !== 75 && $oldGas?->gas === 75 && isset($site->org_faction)) {
			$source = "site-hot-{$site->org_faction->lower()}";
			$trackerSource = 'site-hot';
			$msg = $this->markup->renderTemplate($this->siteGoesHotFormat, TemplateFormat::AoXml, $tokens);
		} else {
			return;
		}
		$rMessage = $this->markup->routableMessage($msg);
		$rMessage->prependPath(new Source('pvp', $source));
		$this->msgHub->handle($rMessage);
		$this->siteTracker->fireEvent($this->markup->routableMessage($msg), $site, $trackerSource);
	}

	/** Get the current gas for a site and information */
	public function getSiteGasInfo(FeedMessage\SiteUpdate $site, ?int $time=null): GasInfo {
		$lastAttack = $this->getLastAttackFrom($site);
		return new GasInfo($site, $lastAttack, $time);
	}

	/** Get the Tower Site Type (1-7) for a given CT-QL */
	public function qlToSiteType(int $qlCT): int {
		foreach (static::TOWER_TYPE_QLS as $ql => $level) {
			if ($qlCT < $ql) {
				return $level - 1;
			}
		}
		return 7;
	}

	/** Render the popup section for a single given site */
	public function renderSite(
		FeedMessage\SiteUpdate $site,
		bool $showOrgLinks=true,
		bool $showPlantInfo=true,
		?FeedMessage\TowerOutcome $outcome=null,
	): Content {
		$pf = $site->playfield;
		$lastOutcome = $outcome ?? $this->getLastSiteOutcome($site);
		$title = "{$pf->short()} {$site->site_id} ({$site->name})";
		if ($site->enabled === false) {
			return B::section($title, B::p(B::grey(B::i('disabled'))));
		}
		$fields = B::dl()
			->addField('Level range', B::text(B::strong($site->min_ql), '-', B::strong($site->max_ql)));
		if (isset($site->plant_time, $site->ql, $site->org_faction, $site->org_name, $site->org_id)) {
			$fields->addField('Planted', B::strong(B::datetime($site->plant_time)));
		}
		if (isset($site->ql, $site->org_faction, $site->org_name, $site->org_id)) {
			// If the site is planted, show gas information
			$fields->addField('CT', B::text(
				'QL ',
				B::strong($site->ql),
				', Type ',
				$this->qlToSiteType($site->ql),
				' (',
				$site->org_faction->styled($site->org_name),
				')',
				$showOrgLinks ? B::text(' [', B::cmd("nw sites {$site->org_id}", 'show sites'), ']') : null,
			));
			$gasInfo = $this->getSiteGasInfo($site);
			$gas = $gasInfo->currentGas();
			if (isset($gas) && $gas->gas === 75) {
				$gasText = B::text($gas->styled(), ', opens in ', B::duration(($gasInfo->goesHot() ?? time()) - time()));
			} elseif (isset($gas)) {
				$secsToCold = ($gasInfo->goesCold() ?? time()) - time();
				$gasText = B::text(
					$gas->styled(),
					', closes ',
					($secsToCold > 0) ? B::text('in ', B::duration($secsToCold)) : 'any time now',
				);
			} else {
				$gasText = 'N/A';
			}
			$fields->addField('Gas', $gasText);
			$fields->addField(
				'Towers',
				'1 CT, ' . B::count($site->num_turrets, 'turret') . ', ' . B::count($site->num_conductors, 'conductor'),
			);
		} else {
			// If the site is unplanted, show destruction information and links to plant
			$fields->addField('Planted', B::strong('No'));
			// If the site was destroyed less than 1 hour ago, show by who
			if (isset($lastOutcome) && $lastOutcome->timestamp + 3_600 > time()) {
				$when = $showPlantInfo
					? B::text(' ', B::duration(time() - $lastOutcome->timestamp), ' ago')
					: B::text(' on ', B::datetime($lastOutcome->timestamp));
				if (isset($lastOutcome->attacker_org, $lastOutcome->attacker_faction)) {
					$fields->addField('Destroyed by', B::text($lastOutcome->attacker_faction->styled($lastOutcome->attacker_org), $when));
				} else {
					$fields->addField('Abandoned by', B::text($lastOutcome->losing_faction->styled($lastOutcome->losing_org), $when));
				}
				if ($showPlantInfo) {
					$plantTs = $lastOutcome->timestamp + 20 * 60;
					$fields->addField('Plantable', B::text(
						B::strong(($plantTs <= time()) ? 'Now' : B::duration($plantTs - time())),
						(!$this->autoPlantTimer && $plantTs > time())
							? B::text(' [', B::cmd("nw timer {$pf->short()} {$site->site_id} {$plantTs}", 'timer'), ']')
							: null,
					));
				}
			} elseif ($showPlantInfo) {
				$fields->addField('Plantable', B::strong('Now'));
			}
		}
		$coordinates = [B::text('[', B::waypoint($site->center->x, $site->center->y, $pf->value, 'Center'), ']')];
		if (isset($site->ct_pos)) {
			$coordinates []= B::text('[', B::waypoint($site->ct_pos->x, $site->ct_pos->y, $pf->value, 'CT'), ']');
		}
		$fields->addField('Coordinates', B::join($coordinates, ' '));

		$links = [];
		$numRecentAttacks = $this->countRecentAttacks($site);
		if ($numRecentAttacks > 0) {
			$label = ($this->mostRecentAttacksAge > 0) ? 'recent attack' : 'attack';
			$links []= B::text('[', B::cmd(
				"nw attacks {$pf->short()} {$site->site_id}",
				B::count($numRecentAttacks, $label),
			), ']');
		}
		$numRecentOutcomes = $this->countRecentOutcomes($site);
		if ($numRecentOutcomes > 0) {
			$label = ($this->mostRecentOutcomesAge > 0) ? 'recent victory' : 'victory';
			$plural = ($this->mostRecentOutcomesAge > 0) ? 'recent victories' : 'victories';
			$links []= B::text('[', B::cmd(
				"nw victory {$pf->short()} {$site->site_id}",
				B::count($numRecentOutcomes, $label, $plural),
			), ']');
		}
		if (count($links) > 0) {
			$fields->addField('Stats', B::join($links, ' '));
		}
		return B::section($title, $fields);
	}

	#[NCA\HandlesCommand('nw')]
	public function overviewCommand(CmdContext $context): void {
		$context->reply(B::text('Try ', B::strong(B::symbol(), 'help nw'), ' for a list of commands.'));
	}

	/** Start a plant timer for a given site */
	#[NCA\Help\Hide]
	#[NCA\HandlesCommand('nw timer')]
	public function plantTimerCommand(
		CmdContext $context,
		#[Str('timer')] string $action,
		PTowerSite $site,
		int $timestamp,
	): void {
		$towerSite = $this->state[$site->pf->value][$site->site] ?? null;
		if (!isset($towerSite)) {
			$context->reply(B::formatError('No tower field <strong>{site}</strong> found.', site: "{$site->pf->short()} {$site->site}"));
			return;
		}
		if ($timestamp <= time()) {
			$context->reply(B::text("Plant {$site->pf->short()} {$site->site} ", B::strong('NOW'), '!'));
			return;
		}
		$timer = $this->getPlantTimer($towerSite, $timestamp);

		// Sometimes, they overlap, so make sure any previous timer
		// is removed first
		$this->timerController->remove($timer->name);

		$this->timerController->add(
			name: $timer->name,
			owner: $context->char->name,
			mode: $timer->mode,
			alerts: $timer->alerts,
			callback: 'timercontroller.timerCallback',
		);
	}

	/** See which sites are currently unplanted. */
	#[NCA\HandlesCommand('nw free')]
	public function unplantedSitesCommand(
		CmdContext $context,
		#[StrChoice('unplanted', 'free')] string $action,
	): void {
		$unplantedSites = $this->getUnplantedSites();
		if (!count($unplantedSites)) {
			$context->reply(B::text('No unplanted sites.'));
			return;
		}
		$context->reply(
			B::window('Unplanted sites (' . count($unplantedSites) . ')')
				->add(...$unplantedSites)
				->asDocument()
		);
	}

	/** See which orgs have the highest contract points. */
	#[NCA\HandlesCommand('nw')]
	public function highContractsCommand(
		CmdContext $context,
		#[Str('top', 'highcontracts', 'highcontract')] string $action,
	): void {
		/** @var array<string,int> */
		$orgQls = [];

		/** @var array<string,Faction> */
		$orgFaction = [];
		$this->getEnabledSites()
			->whereNotNull('org_name')
			->each(static function (FeedMessage\SiteUpdate $site) use (&$orgQls, &$orgFaction): void {
				assert(isset($site->ql));
				assert(isset($site->org_faction));
				assert(isset($site->org_name));
				$orgQls[$site->org_name] ??= 0;
				$orgQls[$site->org_name] += $site->ql * 2;
				$orgFaction[$site->org_name] = $site->org_faction;
			});
		uasort($orgQls, static fn (int $a, int $b): int => $b <=> $a);
		$top = array_slice($orgQls, 0, 20, true);
		$table = B::table();
		$rank = 1;
		foreach ($top as $orgName => $points) {
			$faction = $orgFaction[$orgName] ?? Faction::Unknown;
			$table->addRow(
				B::td("{$rank}.", align: Align::Right),
				B::td(B::strong($points), align: Align::Right),
				B::td(B::text($faction->styled($orgName), ' [', B::cmd("nw sites {$orgName}", 'sites'), ']')),
			);
			$rank++;
		}
		$context->reply(
			B::window('Top ' . count($top) . ' contracts')
				->add(B::section('Top contract points', $table))
				->asDocument()
		);
	}

	/**
	 * See which sites are currently hot.
	 * You can limit this by any combination of
	 * faction, playfield, ql, penalty, level range and "soon"
	 */
	#[NCA\HandlesCommand('nw hot')]
	#[NCA\Help\Example('nw hot clan')]
	#[NCA\Help\Example('nw hot pw')]
	#[NCA\Help\Example('nw hot 60', 'Only those in PvP-range for a level 60 char')]
	#[NCA\Help\Example('nw hot 99-110', 'Only where the CT is between QL 99 and 110')]
	#[NCA\Help\Example('nw hot omni pw 180-300')]
	#[NCA\Help\Example('nw hot soon')]
	#[NCA\Help\Example('nw hot penalty')]
	public function hotSitesCommand(
		CmdContext $context,
		#[Str('hot')] string $action,
		?string $search
	): void {
		$search ??= '';
		$faction = null;
		if (substr($search, 0, 1) !== ' ') {
			$search = " {$search}";
		}
		$hotSites = $this->getEnabledSites()
			->whereNotNull('gas')
			->whereNotNull('ql');
		$soon = 0;
		$search = Safe::pregReplace("/\s+soon\b/i", '', $search, -1, $soon);
		$time = null;
		if ($soon > 0) {
			$this->logger->info('Found <soon> keyword');
			$hotSites = $hotSites->filter(
				function (FeedMessage\SiteUpdate $site): bool {
					if ($site->gas !== 75) {
						return false;
					}
					return $this->getSiteGasInfo($site)->gasAt(time() + 3_600)?->gas === 25;
				}
			);
		} else {
			$durationRegexp = PDuration::getStrictRegexp();
			if (
				count($future = Safe::pregMatch(chr(1) . '\s+' . $durationRegexp . '\b' . chr(1), $search))
			) {
				$search = Safe::pregReplace('/\s+' . preg_quote($future[0], '/') . '\b/', '', $search, -1);
				$this->logger->info('Found duration <{duration}>', [
					'duration' => trim($future[0]),
				]);
				$time = time() + (new PDuration($future[0]))->toSecs();
				$hotSites = $hotSites->filter(
					function (FeedMessage\SiteUpdate $site) use ($time): bool {
						$gas = $this->getSiteGasInfo($site)->gasAt($time)?->gas;
						return isset($gas) && $gas < 75;
					}
				);
				if (!$this->hotFutureSitesAssume) {
					$time = null;
				}
			} else {
				$hotSites = $hotSites->where('gas', '<', 75);
			}
		}
		$penalty = 0;
		$search = Safe::pregReplace("/\s+penalty\b/i", '', $search, -1, $penalty);
		if ($penalty > 0) {
			$this->logger->info('Found <penalty> keyword');
			$hotSites = $hotSites->filter(function (FeedMessage\SiteUpdate $site): bool {
				$gas = $this->getSiteGasInfo($site);
				return $gas->inPenalty();
			});
		}
		if (count($matches = Safe::pregMatch("/\s+(" . Faction::getParamRegexp() . ")\b/i", $search)) === 2) {
			$this->logger->info('Found <{side}> keyword', [
				'side' => $matches[1],
			]);
			$faction = Faction::fromName($matches[1]);
			$search = Safe::pregReplace("/\s+(" . Faction::getParamRegexp() . ")\b/i", '', $search);
			$hotSites = $hotSites->where('org_faction', $faction);
		}
		if (count($matches = Safe::pregMatch("/\s+(\d+)\s*-\s*(\d+)\b/", $search)) === 3) {
			$this->logger->info('Found level range <{from}>-<{to}>', [
				'from' => $matches[1],
				'to' => $matches[2],
			]);
			$hotSites = $hotSites->where('ql', '>=', (int)$matches[1])
				->where('ql', '<=', (int)$matches[2]);
			$search = Safe::pregReplace("/\s+(\d+)\s*-\s*(\d+)\b/", '', $search);
		}
		if (count($matches = Safe::pregMatch("/\s+(\d+)\b/", $search)) === 2) {
			$this->logger->info('Found level <{level}>', [
				'level' => $matches[1],
			]);
			$lvlInfo = $this->lvlCtrl->getLevelInfo((int)$matches[1]);
			if (!isset($lvlInfo)) {
				$context->reply(B::formatError('<kbd>{level}</kbd> is an invalid level.', level: $matches[1]));
				return;
			}
			$hotSites = $hotSites->where('ql', '>=', $lvlInfo->pvpMin);
			$hotSites = $hotSites->where('ql', '<=', ($lvlInfo->pvpMax === 220) ? 300 : $lvlInfo->pvpMax);
			$search = Safe::pregReplace("/\s+(\d+)\b/", '', $search);
		}
		if (count($matches = Safe::pregMatch("/\s+([a-z]{2,}|\d[a-z]{2,})\b/i", $search)) >= 2) {
			$this->logger->info('Found playfield search for <{pf}>', [
				'pf' => $matches[1],
			]);
			$pf = Playfield::tryFromName($matches[1]);
			if (!isset($pf)) {
				$context->reply(B::formatError('Unable to find playfield <kbd>{playfield}</kbd>.', playfield: $matches[1]));
				return;
			}
			$hotSites = $hotSites->where('playfield', $pf);
			$search = Safe::pregReplace("/\s+([a-z]{2,}|\d[a-z]{2,})\b/i", '', $search);
		}
		$search = trim($search);
		if ($hotSites->isEmpty()) {
			if ($soon > 0) {
				$context->reply(B::text('No sites are going hot soon.'));
			} elseif ($penalty > 0) {
				$context->reply(B::text('No sites are currently in penalty.'));
			} else {
				$context->reply(B::text('No sites are currently hot.'));
			}
			return;
		}
		if ($soon > 0) {
			$sitesLabel = isset($faction) ? $faction->value . ' sites' : 'Sites';
			$title = "{$sitesLabel} going hot soon ({$hotSites->count()})";
		} else {
			$faction = isset($faction) ? ' ' . strtolower($faction->value) : '';
			$inPenalty = ($penalty > 0) ? ' in penalty' : '';
			$title = "Hot{$faction} sites{$inPenalty} ({$hotSites->count()})";
		}
		$context->reply(
			B::window($title)
				->add(...$this->renderHotSites($time, ...$hotSites->toArray()))
				->asDocument()
		);
	}

	/** List all your org's tower sites */
	#[NCA\HandlesCommand('nw sites')]
	public function listMyOrgsSitesCommand(
		CmdContext $context,
		#[Str('sites')] string $action,
	): void {
		$player = $this->playerManager->byName($context->char->name);
		if (!isset($player) || !isset($player->guild_id)) {
			$context->reply(B::error('You are currently not in an org.'));
			return;
		}
		assert(isset($player->guild));
		$matches = $this->getEnabledSites()->whereStrict('org_id', $player->guild_id);
		if ($matches->isEmpty()) {
			$context->reply(B::text($player->faction->styled($player->guild), " currently don't have any tower fields."));
			return;
		}
		$context->reply(
			B::window("All tower sites of {$player->guild}")
				->add(...$this->renderOrgSites(...$matches->toArray()))
				->asDocument()
		);
	}

	/** List all tower sites matching an org ID */
	#[NCA\HandlesCommand('nw sites')]
	public function listOrgSitesByIDCommand(
		CmdContext $context,
		#[Str('sites')] string $action,
		int $orgID
	): void {
		$matches = $this->getEnabledSites()->whereStrict('org_id', $orgID);
		if ($matches->isEmpty()) {
			$context->reply(B::error('No tower sites match your search criteria.'));
			return;
		}
		$context->reply(
			B::window('All tower sites of ' . ($matches->firstOrFail()->org_name ?? 'Unknown Org'))
				->add(...$this->renderOrgSites(...$matches->toArray()))
				->asDocument()
		);
	}

	/**
	 * List all tower sites matching an org name or a character's org
	 *
	 * You can use * as a wildcard match for the org name
	 * You can put "org" in front of an org name to search in org names only
	 */
	#[NCA\HandlesCommand('nw sites')]
	#[NCA\Help\Example('nw sites troet')]
	#[NCA\Help\Example('nw sites org goblinz')]
	#[NCA\Help\Example('nw sites angel*')]
	#[NCA\Help\Example('nw sites nady')]
	public function listOrgSitesCommand(
		CmdContext $context,
		#[Str('sites')] string $action,
		#[Str('org')] ?string $forceOrg,
		string $search
	): void {
		$searchTerm = $search;
		$player = null;
		if (!isset($forceOrg)) {
			$uid = $this->chatBot->getUid($search);
			if (isset($uid)) {
				$player = $this->playerManager->byName($search);
				if (isset($player->guild_id)) {
					$searchTerm = "{$search}/{$player->guild}";
				}
			}
		}
		$matches = $this->getEnabledSites()
			->filter(static function (FeedMessage\SiteUpdate $site) use ($search, $player): bool {
				if (!isset($site->org_name)) {
					return false;
				}
				if (isset($player->guild_id)   && $player->guild_id === $site->org_id) {
					return true;
				}
				return fnmatch($search, $site->org_name, \FNM_CASEFOLD);
			});
		if ($matches->isEmpty()) {
			$context->reply(B::error('No tower sites match your search criteria.'));
			return;
		}
		$context->reply(
			B::window("All tower sites of '{$searchTerm}'")
				->add(...$this->renderOrgSites(...$matches->toArray()))
				->asDocument()
		);
	}

	/** Show how many towers you are allowed to plant. Add 'all' to show it generally */
	#[NCA\HandlesCommand('nw towerqty')]
	public function towerQtyCommand(
		CmdContext $context,
		#[Str('towerqty')] string $action,
		#[Str('all')] ?string $all,
	): void {
		$quantities = $this->towerQuantities();
		$player = isset($all) ? null : $this->playerManager->byName($context->char->name);
		if (!isset($player)) {
			$context->reply(B::window('Allowed number of towers')->add($quantities)->asDocument());
			return;
		}
		$level = $player->level ?? 0;
		$towers = match (true) {
			$level < 15 => 0,
			$level < 75 => 1,
			$level < 150 => 2,
			$level < 200 => 3,
			default => 4,
		};
		$msg = ($towers === 0)
			? B::text('Your level is too low to have any towers.')
			: B::text("Your level ({$level}) allows you to have ", B::strong($towers), ($towers === 1) ? ' tower.' : ' towers.');
		$context->reply(B::document(B::p(
			$msg,
			' ',
			B::window('Towers by level')->add($quantities)->link('See full list'),
		)));
	}

	/** Show the tower types by QL of the tower */
	#[NCA\HandlesCommand('nw types')]
	public function towerTypeCommand(
		CmdContext $context,
		#[Str('types', 'towertype', 'towertypes', 'towers')] string $action,
	): void {
		$table = B::table();
		$minQL = 1;
		$roman = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII'];
		$qls = static::TOWER_TYPE_QLS;
		$qls[301] = 8;
		foreach ($qls as $ql => $type) {
			$table->addRow(
				B::td($minQL, align: Align::Right),
				B::td('-'),
				B::td($ql - 1, align: Align::Right),
				B::td('Type ' . $roman[$type-2]),
			);
			$minQL = $ql;
		}
		$context->reply(
			B::window('Tower types by QL')
				->add(B::section('Tower types by QL', $table))
				->asDocument()
		);
	}

	/** Run some tests to test the hot/cold/penalty logic */
	/*
		#[NCA\HandlesCommand("nw test")]
		public function towerTestCommand(
			CmdContext $context,
			#[Str("test", "tests")] string $action,
		): void {
			$blobs = [];
			$site = new FeedMessage\SiteUpdate(
				playfield_id: 585,
				site_id: 6,
				enabled: true,
				min_ql: 30,
				max_ql: 45,
				name: "Giant Green River Bank South",
				timing: FeedMessage\SiteUpdate::TIMING_US,
				center: new FeedMessage\Coordinates(x: 2100, y: 1340),
				num_conductors: 1,
				ct_pos: new FeedMessage\Coordinates(x: 2099, y: 1330),
				num_turrets: 10,
				gas: 25,
				org_id: 1329153,
				org_name: "Team Rainbow",
				plant_time: 1679782200 - 50 * 3600,
				ql: 45
			);
			// Case 1: Going hot too early
			$gasTest1 = new GasInfo(
				site: $site,
				lastAttack: null,
				time: 1679782194,
			);
			$blobs []= "<highlight>Going hot too early<end>".
				$gasTest1->dump();

			// Case 2: Going hot 2s too late
			$gasTest2 = new GasInfo(
				site: $site,
				lastAttack: null,
				time: 1679782202,
			);
			$blobs []= "<highlight>Going hot 2s too late<end>".
				$gasTest2->dump();

			$attack = new TowerAttack(
				playfield_id: 110,
				site_id: 1,
				ql: null,
				attacker: new FeedMessage\Attacker(
					name: "Nady",
					character_id: 1082663656,
					level: 220,
					ai_level: 30,
					profession: "Bureaucrat",
					org_rank: "Advisor",
					gender: "Female",
					breed: "Nano",
					faction: "Clan",
					org: new FeedMessage\AttackerOrg(
						name: "Team Rainbow",
						faction: "Clan",
						id: 1329153,
					),
				),
				location: new FeedMessage\Coordinates(100, 100),
				defender: new FeedMessage\DefenderOrg(
					name: "Troet",
					faction: "Neutral",
				),
				timestamp: 1679782200 - 3600*4 + 15,
				penalizing_ended: null,
			);

			// Case 3: Site 25% in penalty
			$gasTest3 = new GasInfo(
				site: $site,
				time: 1679782200 - 3600*3,
				lastAttack: $attack,
			);
			$blobs []= "<highlight>Site in 25% because of penalty<end>".
				$gasTest3->dump();

			// Case 4: Site 25% in penalty which needs to be prolonged
			$gasTest4 = new GasInfo(
				site: $site,
				time: 1679782200 - 15,
				lastAttack: $attack,
			);
			$blobs []= "<highlight>Site in 25% and penalty needs to be prolonged<end>".
				$gasTest4->dump();

			$attack->timestamp -= 3600;
			$attack->penalizing_ended = $attack->timestamp + 3900;
			// Case 5: Site 25% but penalty not affecting the site anymore
			$gasTest5 = new GasInfo(
				site: $site,
				time: 1679782200 + 14,
				lastAttack: $attack,
			);
			$blobs []= "<highlight>Site in 25%, but penalty not affecting site anymore<end>".
				$gasTest5->dump();

			$site->gas = 75;
			// Case 6: Site at 75%, all in time
			$gasTest6 = new GasInfo(
				site: $site,
				time: 1679782200 + 8*3600,
				lastAttack: null,
			);
			$blobs []= "<highlight>Site at 75%, all in time<end>".
				$gasTest6->dump();

			// Case 7: Site at 75%, too early
			$gasTest7 = new GasInfo(
				site: $site,
				time: 1679782200 + 6*3600-1000,
				lastAttack: null,
			);
			$blobs []= "<highlight>Site at 75%, too early<end>".
				$gasTest7->dump();

			$msg = Text::makeBlob("Test results", join("\n\n", $blobs));
			$context->reply($msg);
		}
	*/

	/**
	 * Render a bunch of sites, all hot, for the !hot-command
	 *
	 * @return list<Content> One section per group
	 */
	public function renderHotSites(?int $time, FeedMessage\SiteUpdate ...$sites): array {
		$hotSites = new Collection($sites);

		$grouping = $this->groupHotTowers;
		if ($grouping === 1) {
			$hotSites = $hotSites->sortBy('site_id');
			$grouped = $hotSites->groupByString(static function (FeedMessage\SiteUpdate $site): string {
				return $site->playfield->long();
			});
		} elseif ($grouping === 2) {
			$hotSites = $hotSites->sortBy('ql');
			$grouped = $hotSites->groupByString(static function (FeedMessage\SiteUpdate $site): string {
				return 'TL' . TitleLevel::fromLevel($site->ql??1)->value;
			});
		} elseif ($grouping === 3) {
			$hotSites = $hotSites->sortBy('ql');
			$grouped = $hotSites->groupByString('org_name');
		} elseif ($grouping === 4) {
			$hotSites = $hotSites->sortBy('ql');
			$grouped = $hotSites->groupByString('org_faction');
		} else {
			throw new Exception('Invalid grouping found');
		}

		$grouped = $grouped->ksort();

		$blocks = [];

		/** @var Collection<int,FeedMessage\SiteUpdate> $groupSites */
		foreach ($grouped as $short => $groupSites) {
			$list = B::ul();
			foreach ($groupSites as $site) {
				$list->addItem($this->renderHotSite($site, $time));
			}
			if (count($blocks) > 0) {
				$blocks []= B::pagebreak();
			}
			$blocks []= B::section($short, $list);
		}
		return $blocks;
	}

	/**
	 * If gas goes to 75%, all attacks from the org who owns that
	 * site are now definitely over
	 */
	private function unpenalizeAttacksFromSiteOwner(FeedMessage\SiteUpdate $site): void {
		if ($site->gas !== 75 || !isset($site->org_id, $site->org_name)) {
			return;
		}
		(new Collection($this->attacks))
			->whereNull('penalizing_ended')
			->where('att_org_id', $site->org_id)
			->each(function (FeedMessage\TowerAttack &$attack): void {
				$pf = $attack->playfield;
				$this->logger->notice('Unpenalizing attack {from} -> {site}', [
					'from' => $attack->attacker->org?->name,
					'site' => "{$pf->short()} {$attack->site_id}",
				]);
				$attack->penalizing_ended = time();
			});
		$this->db->table(DBTowerAttack::getTable())
			->whereNull('penalizing_ended')
			->where('att_org_id', $site->org_id)
			->update(['penalizing_ended' => time()]);
	}

	/** A full overview, how many towers you can have at which level */
	private function towerQuantities(): Content {
		$table = B::table();
		foreach ([[1, 14, 0], [15, 74, 1], [75, 149, 2], [150, 199, 3], [200, 220, 4]] as [$from, $to, $towers]) {
			$table->addRow(
				B::td('Level'),
				B::td($from, align: Align::Right),
				B::td('-'),
				B::td($to, align: Align::Right),
				B::td(B::text(B::strong($towers), ($towers === 1) ? ' tower' : ' towers')),
			);
		}
		return B::section('Number of towers by level', $table);
	}

	/** @return list<Content> */
	private function getUnplantedSites(): array {
		$unplantedSites = [];
		foreach ($this->state as $pfId => $sites) {
			foreach ($sites as $siteId => $site) {
				/** @var FeedMessage\SiteUpdate $site */
				if ($site->enabled && !isset($site->ct_pos)) {
					$unplantedSites []= $this->renderSite($site);
				}
			}
		}
		return $unplantedSites;
	}

	/** Count how many attacks on a field occurred in the recent past */
	private function countRecentAttacks(FeedMessage\SiteUpdate $site): int {
		$query = $this->db->table(DBTowerAttack::getTable())
			->where('playfield_id', $site->playfield)
			->where('site_id', $site->site_id);
		if ($this->mostRecentAttacksAge > 0) {
			$query =$query
				->where('timestamp', '>', time() - $this->mostRecentAttacksAge);
		}
		return $query->count();
	}

	/** Count how many victories/abandonments on a field occurred in the recent past */
	private function countRecentOutcomes(FeedMessage\SiteUpdate $site): int {
		$query = $this->db->table(DBOutcome::getTable())
			->where('playfield_id', $site->playfield)
			->where('site_id', $site->site_id);
		if ($this->mostRecentOutcomesAge > 0) {
			$query =$query
				->where('timestamp', '>', time() - $this->mostRecentOutcomesAge);
		}
		return $query->count();
	}

	/** Handle whatever is necessary when a site gets newly planted */
	private function handleSitePlanted(FeedMessage\SiteUpdate $site): void {
		$pf = $site->playfield;
		// Remove any plant timers for this site
		$timerName = $this->getPlantTimerName($site, $pf);
		$this->timerController->remove($timerName);
		// Send "WW 6 @ QL 112 planted by Orgname [details]"-message
		$tokens = array_merge(
			$site->getTokens(),
			$pf->getTokens(),
			[
				'site-short' => "{$pf->short()} {$site->site_id}",
				'c-site-short' => isset($site->org_faction)
					? $site->org_faction->styled("{$pf->short()} {$site->site_id}")
					: B::strong("{$pf->short()} {$site->site_id}"),
			]
		);
		$tokens['details'] = $this->detailsLink($site, $pf);
		$color = ($site->org_faction ?? Faction::Neutral)->lower();
		$msg = $this->markup->renderTemplate($this->sitePlantedFormat, TemplateFormat::AoXml, $tokens);
		$rMessage = $this->markup->routableMessage($msg);
		$rMessage->prependPath(new Source('pvp', "site-planted-{$color}"));
		$this->msgHub->handle($rMessage);
		$this->siteTracker->fireEvent($this->markup->routableMessage($msg), $site, 'site-planted');
	}

	/** Handle whatever is necessary when a site gets destroyed */
	private function handleSiteDestroyed(FeedMessage\SiteUpdate $oldSite, FeedMessage\SiteUpdate $site): void {
		$pf = $site->playfield;
		// If automatic plan timers are enabled,
		// remove old one and set a new one for this site
		if ($this->autoPlantTimer) {
			$timer = $this->getPlantTimer($site, time() + 20 * 60);

			$this->timerController->remove($timer->name);

			$this->timerController->add(
				name: $timer->name,
				owner: $this->config->main->character,
				mode: $timer->mode,
				alerts: $timer->alerts,
				callback: 'timercontroller.timerCallback',
			);
		}
		// Send "WW 6 @ QL 112 destroyed [details]"-message
		$tokens = array_merge(
			$oldSite->getTokens(),
			$pf->getTokens(),
			[
				'site-short' => "{$pf->short()} {$site->site_id}",
				'c-site-short' => isset($oldSite->org_faction)
					? $oldSite->org_faction->styled("{$pf->short()} {$site->site_id}")
					: B::strong("{$pf->short()} {$site->site_id}"),
			]
		);
		$tokens['details'] = $this->detailsLink($site, $pf);
		$color = ($oldSite->org_faction ?? Faction::Neutral)->lower();
		$msg = $this->markup->renderTemplate($this->siteDestroyedFormat, TemplateFormat::AoXml, $tokens);
		$rMessage = $this->markup->routableMessage($msg);
		$rMessage->prependPath(new Source('pvp', "site-destroyed-{$color}"));
		$this->msgHub->handle($rMessage);
		$this->siteTracker->fireEvent($this->markup->routableMessage($msg), $site, 'site-destroyed');
	}

	/** Handle whatever is necessary when a site gets or loses a non-CT-tower */
	private function handleSiteTowerChange(FeedMessage\SiteUpdate $oldSite, FeedMessage\SiteUpdate $site): void {
		$pf = $site->playfield;
		$tokens = array_merge(
			$site->getTokens(),
			$pf->getTokens(),
			[
				'site-short' => "{$pf->short()} {$site->site_id}",
				'c-site-short' => isset($site->org_faction)
					? $site->org_faction->styled("{$pf->short()} {$site->site_id}")
					: B::strong("{$pf->short()} {$site->site_id}"),
			]
		);
		$tokens['details'] = $this->detailsLink($site, $pf);
		$turrets = B::count($site->num_turrets, 'turret');
		$conductors = B::count($site->num_conductors, 'conductor');
		$tokens['c-site-num-turrets'] = B::text($turrets);
		$tokens['c-site-num-conductors'] = B::text($conductors);
		if ($oldSite->num_conductors < $site->num_conductors) {
			$tokens['tower-delta'] = '+1';
			$tokens['c-tower-delta'] = B::green('+1');
			$tokens['tower-action'] = 'plant';
			$tokens['tower-type'] = 'conductor';
			$tokens['c-site-num-conductors'] = B::green($conductors);
		} elseif ($oldSite->num_turrets < $site->num_turrets) {
			$tokens['tower-delta'] = '+1';
			$tokens['c-tower-delta'] = B::green('+1');
			$tokens['tower-action'] = 'plant';
			$tokens['tower-type'] = 'turret';
			$tokens['c-site-num-turrets'] = B::green($turrets);
		} elseif ($oldSite->num_conductors > $site->num_conductors) {
			$tokens['tower-delta'] = '-1';
			$tokens['c-tower-delta'] = B::red('-1');
			$tokens['tower-action'] = 'destroy';
			$tokens['tower-type'] = 'conductor';
			$tokens['c-site-num-conductors'] = B::red($conductors);
		} elseif ($oldSite->num_turrets > $site->num_turrets) {
			$tokens['tower-delta'] = '-1';
			$tokens['c-tower-delta'] = B::red('-1');
			$tokens['tower-action'] = 'destroy';
			$tokens['tower-type'] = 'turret';
			$tokens['c-site-num-turrets'] = B::red($turrets);
		} else {
			return;
		}

		$subType = $tokens['tower-action'] . 'ed';
		// Send "WW 6 conductors ±1 [details]"-message
		$color = ($site->org_faction ?? Faction::Neutral)->lower();
		$msg = $this->markup->renderTemplate($this->siteTowerChangeFormat, TemplateFormat::AoXml, $tokens);
		$rMessage = $this->markup->routableMessage($msg);
		$rMessage->prependPath(new Source('pvp', "tower-{$subType}-{$color}"));
		$this->msgHub->handle($rMessage);
		$this->siteTracker->fireEvent($this->markup->routableMessage($msg), $site, "tower-{$subType}");
	}

	/** Get the name of the plant timer for the given site */
	private function getPlantTimerName(FeedMessage\SiteUpdate $site, Playfield $pf): string {
		$siteShort = "{$pf->short()} {$site->site_id}";
		return 'plant_' . strtolower(str_replace(' ', '_', $siteShort));
	}

	/** Get the plant timer for a given site and time */
	private function getPlantTimer(FeedMessage\SiteUpdate $site, int $timestamp): Timer {
		$pf = $site->playfield;
		$aoxml = fn (null|string|int|float|\Stringable|InlineContent ...$parts): string => $this->markup->aoxml(B::p(...$parts));

		/** @var list<Alert> */
		$alerts = [];

		$siteShort = "{$pf->short()} {$site->site_id}";
		$siteLink = B::window("{$siteShort} ({$site->name})")
			->add($this->renderSite($site, false, false))
			->link($siteShort);
		$alerts []= new Alert(
			message: $aoxml('Started ', B::duration($timestamp - time()), ' countdown for planting ', $siteLink),
			time: time(),
		);

		if ($timestamp - 60 > time()) {
			$alerts []= new Alert(
				time: $timestamp - 60,
				message: $aoxml(B::strong('1 minute'), ' remaining to plant ', $siteLink),
			);
		}

		$countdown = [3, 2, 1];
		foreach ($countdown as $remaining) {
			$alerts []= new Alert(
				time: $timestamp - $remaining,
				message: $aoxml("Plant {$siteShort} in ", B::strong("{$remaining}s")),
			);
		}

		$alerts []= new Alert(
			time: $timestamp,
			message: $aoxml("Plant {$siteShort} ", B::strong('NOW'), '!'),
		);

		$modes = [];
		if ($this->plantTimerChannel & 1) {
			$modes []= 'priv';
		}
		if ($this->plantTimerChannel & 2) {
			$modes []= 'org';
		}

		$timer = new Timer(
			owner: $this->config->main->character,
			alerts: $alerts,
			endtime: $timestamp,
			name: $this->getPlantTimerName($site, $pf),
			mode: implode(',', $modes),
		);

		return $timer;
	}

	/**
	 * Get the last registered victory/abandoning of a field from the cache
	 *
	 * @return ?FeedMessage\TowerOutcome outcome or null if none, or none recently
	 */
	private function getLastSiteOutcome(FeedMessage\SiteUpdate $site): ?FeedMessage\TowerOutcome {
		foreach ($this->outcomes as $outcome) {
			if ($outcome->playfield !== $site->playfield
				|| $outcome->site_id !== $site->site_id) {
				continue;
			}
			return $outcome;
		}
		return null;
	}

	/**
	 * Render a list of tower sites and group by owning org name
	 *
	 * @return list<Content> Per org a line with its contract points, then its sites
	 */
	private function renderOrgSites(FeedMessage\SiteUpdate ...$sites): array {
		$matches = (new Collection($sites))
			->sortBy('ql')
			->sortBy('org_name')
			->groupByString('org_name');

		$blocks = [];
		foreach ($matches as $orgName => $orgSites) {
			/** @var int */
			$ctPts = $orgSites->pluckInts('ql')->sum();
			$ctPts *= 2;
			$faction = $orgSites->first()->org_faction ?? Faction::Unknown;
			$blocks []= B::p($faction->styled($orgName), " (QL {$ctPts} contracts)");
			foreach ($orgSites as $site) {
				$blocks []= $this->renderSite($site, false);
			}
		}
		return $blocks;
	}

	/** Render the line of a single site for the !hot-command */
	private function renderHotSite(FeedMessage\SiteUpdate $site, ?int $time=null): InlineContent {
		$pf = $site->playfield;
		assert(isset($site->gas));
		$shortName = "{$pf->short()} {$site->site_id}";
		$parts = [
			B::cmd("nw lc {$shortName}", $shortName),
			" QL {$site->min_ql}/",
			B::strong($site->ql),
			"/{$site->max_ql} - ",
			isset($site->org_faction) ? $site->org_faction->styled($site->org_name) : '<Free or unknown planter>',
		];
		$gas = $this->getSiteGasInfo($site, $time);
		if (isset($time)) {
			$currentGas = $gas->gasAt($time);
		} else {
			$currentGas = $gas->currentGas();
		}
		assert(isset($currentGas));
		$parts []= ' ';
		$parts []= $currentGas->styled();
		if (isset($site->ct_pos)) {
			$parts []= ', ' . B::count($site->num_conductors + $site->num_turrets + 1, 'tower');
		}
		$goesHot = $gas->goesHot($time);
		$goesCold = $gas->goesCold($time);
		$note = '';
		if ($gas->inPenalty()) {
			$note = ' or later';
		}
		if (isset($goesHot)) {
			if (!isset($time)) {
				$parts []= B::text(', opens in ', B::duration($goesHot - time()));
			} elseif ($time > $goesHot) {
				$parts []= B::text(', opens in ', B::duration($goesHot - $time));
			}
		} elseif (isset($goesCold)) {
			if (!isset($time)) {
				$parts []= B::text(
					', closes ',
					($goesCold <= time()) ? 'any time now' : B::text('in ', B::duration($goesCold - time())),
					$note,
				);
			} elseif ($goesCold && $goesCold > $time) {
				$parts []= B::text(', closes in ', B::duration($goesCold - $time), $note);
			}
		}
		return B::text(...$parts);
	}

	/** Get the last attack that was made from the org owning this site */
	private function getLastAttackFrom(FeedMessage\SiteUpdate $site): ?FeedMessage\TowerAttack {
		if (!isset($site->ct_pos)) {
			return null;
		}

		/** @var ?FeedMessage\TowerAttack */
		$lastAttack = null;
		foreach ($this->attacks as $attack) {
			if ($attack->timestamp < (int)$site->plant_time?->getTimestamp()) {
				continue;
			}
			if (!isset($attack->attacker->org)) {
				continue;
			}
			$orgDiffers = $attack->attacker->org->name !== $site->org_name;
			if (isset($attack->attacker->org->id, $site->org_id)) {
				$orgDiffers = $attack->attacker->org->id !== $site->org_id;
			}
			$factionDiffers = $attack->attacker->org->faction !== $site->org_faction;
			if ($orgDiffers || $factionDiffers) {
				continue;
			}
			if (!isset($lastAttack) || $lastAttack->timestamp < $attack->timestamp) {
				$lastAttack = $attack;
			}
		}
		return $lastAttack;
	}

	/** A link "details" to a window with the details of a site */
	private function detailsLink(FeedMessage\SiteUpdate $site, Playfield $pf): InlineContent {
		return B::window("{$pf->short()} {$site->site_id} ({$site->name})")
			->add($this->renderSite($site))
			->link('details');
	}
}
