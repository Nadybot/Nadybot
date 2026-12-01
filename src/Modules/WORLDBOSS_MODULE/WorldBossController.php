<?php declare(strict_types=1);

namespace Nadybot\Modules\WORLDBOSS_MODULE;

use function Amp\delay;
use function Safe\array_flip;
use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{Build as B, InlineContent};
use DateTimeZone;
use EventSauce\ObjectHydrator\UnableToHydrateObject;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandAlias,
	Config\BotConfig,
	DB,
	EventManager,
	Events\ConnectEvent,
	Events\Event,
	Events\TimerEvent,
	Exceptions\UserException,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	ParamClass\PDuration,
	Routing\Character,
	Routing\Source,
	Safe,
	Text,
	Types\AccessLevel,
	Types\Playfield,
	Util,
};
use Nadybot\Core\Types\TemplateFormat;
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Safe\DateTimeImmutable;
use Safe\Exceptions\JsonException;
use Throwable;

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'wb',
		accessLevel: AccessLevel::Guest,
		description: 'Show next spawntime(s)',
	),
	NCA\DefineCommand(
		command: 'tara',
		accessLevel: AccessLevel::Guest,
		description: 'Show next Tarasque spawntime(s)',
	),
	NCA\DefineCommand(
		command: WorldBossController::CMD_TARA_UPDATE,
		accessLevel: AccessLevel::Member,
		description: 'Update, set or delete Tarasque killtimer',
	),
	NCA\DefineCommand(
		command: 'reaper',
		accessLevel: AccessLevel::Guest,
		description: 'Show next Reaper spawntime(s)',
	),
	NCA\DefineCommand(
		command: WorldBossController::CMD_REAPER_UPDATE,
		accessLevel: AccessLevel::Member,
		description: 'Update, set or delete Reaper killtimer',
	),
	NCA\DefineCommand(
		command: 'loren',
		accessLevel: AccessLevel::Guest,
		description: 'Show next Loren Warr spawntime(s)',
	),
	NCA\DefineCommand(
		command: WorldBossController::CMD_LOREN_UPDATE,
		accessLevel: AccessLevel::Member,
		description: 'Update, set or delete Loren Warr killtimer',
	),
	NCA\DefineCommand(
		command: 'gauntlet',
		accessLevel: AccessLevel::Guest,
		description: 'shows timer of Gauntlet',
	),
	NCA\DefineCommand(
		command: WorldBossController::CMD_GAUNTLET_UPDATE,
		accessLevel: AccessLevel::Member,
		description: 'Update or set Gaunlet timer',
	),
	NCA\DefineCommand(
		command: 'father',
		accessLevel: AccessLevel::Guest,
		description: 'shows timer of Father Time',
	),
	NCA\DefineCommand(
		command: WorldBossController::CMD_FATHER_UPDATE,
		accessLevel: AccessLevel::Member,
		description: 'Update or set Father Time timer',
	),
	NCA\DefineCommand(
		command: 'updatewb',
		accessLevel: AccessLevel::Mod,
		description: '(re)-fetch current worldboss-timers from the API',
	),
	NCA\DefineCommand(
		command: 'wbdebug',
		accessLevel: AccessLevel::Mod,
		description: 'Show low-level information about WorldBoss-timers',
	),
]
class WorldBossController extends ModuleInstance {
	public const string CMD_TARA_UPDATE = 'tara set/delete';
	public const string CMD_FATHER_UPDATE = 'father set/delete';
	public const string CMD_GAUNTLET_UPDATE = 'gauntlet set/delete';
	public const string CMD_LOREN_UPDATE = 'loren set/delete';
	public const string CMD_REAPER_UPDATE = 'reaper set/delete';

	/** @var string */
	public const string WORLDBOSS_API = 'https://timers.aobots.org/api/v1.1/bosses';

	/** @var "interval" */
	public const string INTERVAL = 'interval';

	/** @var "immortal" */
	public const string IMMORTAL = 'immortal';

	/** @var "coordinates" */
	public const string COORDS = 'coordinates';

	/** @var "usual_interval" */
	public const string INTERVAL2 = 'usual_interval';

	/** @var "spawn_chance" */
	public const string CHANCE = 'spawn_chance';

	/** @var "aou_link" */
	public const string AOU = 'aou_link';

	/** @var string */
	public const string TARA = 'Tarasque';

	/** @var string */
	public const string REAPER = 'The Hollow Reaper';

	/** @var string */
	public const string LOREN = 'Loren Warr';

	/** @var string */
	public const string VIZARESH = 'Vizaresh';

	/** @var string */
	public const string FATHER_TIME = 'Father Time';

	/** @var string */
	public const string DESERT_RIDER = 'The Desert Rider';

	/** @var string */
	public const string ZAAL = 'Zaal The Immortal';

	/** @var string */
	public const string CERUBIN = 'Cerubin The Reborn';

	/** @var string */
	public const string TAM = 'T.A.M.';

	/** @var string */
	public const string ATMA = 'Atma';

	/** @var string */
	public const string ABMOUTH = 'Abmouth Indomitus';

	/** @psalm-var array<string,string> */
	public const array BOSS_MAP = [
		self::TARA => 'tara',
		self::REAPER => 'reaper',
		self::LOREN => 'loren',
		self::VIZARESH => 'vizaresh',
		self::FATHER_TIME => 'father-time',
		self::ZAAL => 'zaal',
		self::DESERT_RIDER => 'desert-rider',
		self::CERUBIN => 'cerubin',
		self::TAM => 'tam',
		self::ATMA => 'atma',
		self::ABMOUTH => 'abmouth',
	];

	/** @var array<string,array{interval?:int,usual_interval?:int,immortal:int,coordinates?:list{int,int,int},aou_link:int,spawn_chance?:int}> */
	public const array BOSS_DATA = [
		self::TARA => [
			self::INTERVAL => 9*3_600,
			self::IMMORTAL => 30*60,
			self::COORDS => [2_092, 3_822, 505],
			self::AOU => 148,
		],
		self::REAPER => [
			self::INTERVAL => 9*3_600,
			self::IMMORTAL => 15*60,
			self::COORDS => [1_760, 2_840, 595],
			self::AOU => 746,
		],
		self::LOREN => [
			self::INTERVAL => 9*3_600,
			self::IMMORTAL => 15*60,
			self::COORDS => [350, 500, 567],
			self::AOU => 743,
		],
		self::VIZARESH => [
			self::INTERVAL => 17*3_600,
			self::IMMORTAL => 420,
			self::COORDS => [299, 28, 4_328],
			self::AOU => 615,
		],
		self::FATHER_TIME => [
			self::INTERVAL => 9*3_600,
			self::IMMORTAL => 15*60,
			self::AOU => 791,
		],
		self::ZAAL => [
			self::IMMORTAL => 15*60,
			self::INTERVAL2 => 6*3_600,
			self::CHANCE => 75,
			self::COORDS => [1_730, 1_200, 610],
			self::AOU => 730,
		],
		self::CERUBIN => [
			self::IMMORTAL => 15*60,
			self::INTERVAL2 => 9*3_600,
			self::CHANCE => 85,
			self::COORDS => [2_100, 280, 505],
			self::AOU => 730,
		],
		self::TAM => [
			self::IMMORTAL => 15*60,
			self::INTERVAL2 => 6*3_600,
			self::CHANCE => 60,
			self::COORDS => [1_130, 1_530, 795],
			self::AOU => 730,
		],
		self::ATMA => [
			self::IMMORTAL => 15*60,
			self::INTERVAL2 => 3*3_600,
			self::CHANCE => 30,
			self::COORDS => [1_900, 3_000, 650],
			self::AOU => 730,
		],
		self::ABMOUTH => [
			self::IMMORTAL => 15*60,
			self::COORDS => [3_150, 1_550, 556],
			self::AOU => 730,
		],
		self::DESERT_RIDER => [
			self::IMMORTAL => 15*60,
			self::COORDS => [2_230, 1_580, 565],
			self::AOU => 769,
		],
	];

	public const int SPAWN_SHOW = 1;
	public const int SPAWN_SHOULD = 2;
	public const int SPAWN_EVENT = 3;

	public HttpClientBuilder $http;


	/** How to show spawn and vulnerability events */
	#[NCA\Setting\Options(options: [
		'Show as if the worldboss had actually spawned' => self::SPAWN_SHOW,
		"Show 'should have' messages" => self::SPAWN_SHOULD,
		'Only show spawn and vulnerability events if set by global events and '.
		"don't repeat the timer unless set by a global event" => self::SPAWN_EVENT,
	])]
	public int $worldbossShowSpawn = self::SPAWN_EVENT;

	/** Message to send to inform about upcoming spawn */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-mob-name} will spawn in {c-next-spawn}.',
			'{c-mob-name} will spawn in {c-next-spawn}{?immortal: and stay immortal for {c-immortal}}.',
		],
		help: 'will_spawn_text.aoxml',
		exampleValues: [
			'c-mob-name' => '<strong>Tarasque</strong>',
			'mob-name' => 'Tarasque',
			'c-next-spawn' => '<strong>15 minutes</strong>',
			'next-spawn' => '15 minutes',
			'immortal' => '30 minutes',
			'c-immortal' => '<strong>30 minutes</strong>',
		],
	)]
	public string $willSpawnText = '{c-mob-name} will spawn in {c-next-spawn}.';

	/** Message to send to inform about a spawn that should be any time now */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-mob-name} should spawn any time now.',
			'{c-mob-name} should spawn any time now{?immortal: and will be immortal for {c-immortal}}.',
		],
		help: 'should_spawn_text.aoxml',
		exampleValues: [
			'c-mob-name' => '<strong>Tarasque</strong>',
			'mob-name' => 'Tarasque',
			'c-immortal' => '<strong>30 minutes</strong>',
			'immortal' => '30 minutes',
		],
	)]
	public string $shouldSpawnText = '{c-mob-name} should spawn any time now'.
		'{?immortal: and will be immortal for {c-immortal}}.';

	/** Message to send to inform about a spawn that has happened right now */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-mob-name} has spawned.',
			'{c-mob-name} has spawned{?immortal: and will be vulnerable in {c-immortal}}.',
		],
		help: 'has_spawned_text.aoxml',
		exampleValues: [
			'c-mob-name' => '<strong>Tarasque</strong>',
			'mob-name' => 'Tarasque',
			'c-immortal' => '<strong>30 minutes</strong>',
			'immortal' => '30 minutes',
		],
	)]
	public string $hasSpawnedText = '{c-mob-name} has spawned'.
		'{?immortal: and will be vulnerable in {c-immortal}}.';

	/** Message to send if a worldboss should no longer be immortal */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-mob-name} should no longer be immortal.',
		],
		help: 'should_vulnerable_text.aoxml',
		exampleValues: [
			'c-mob-name' => '<strong>Tarasque</strong>',
			'mob-name' => 'Tarasque',
		],
	)]
	public string $shouldVulnerableText = '{c-mob-name} should no longer be immortal.';

	/** Message to send if a worldboss is no longer immortal */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-mob-name} is no longer immortal.',
		],
		help: 'is_vulnerable_text.aoxml',
		exampleValues: [
			'c-mob-name' => '<strong>Tarasque</strong>',
			'mob-name' => 'Tarasque',
		],
	)]
	public string $isVulnerableText = '{c-mob-name} is no longer immortal.';

	/** @var list<WorldBossTimer> */
	public array $timers = [];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private GauntletBuffController $gauntletBuffController;

	#[NCA\Inject]
	private MessageHub $messageHub;

	/**
	 * Keep track whether the last spawn was manually
	 * set or via world event (true), or just calculated (false)
	 *
	 * @var array<string,bool>
	 */
	private array $lastSpawnPrecise = [];

	/** @var array<string,array<int,int>> */
	private array $sentNotifications = [];

	private int $timerRetriesLeft = 3;

	// Last time the 1s timer ran
	private int $lastCheck = 0;

	public function __construct() {
		$this->lastCheck = time();
	}

	#[NCA\Setup]
	public function setup(): void {
		$this->commandAlias->register(
			$this->moduleName,
			'gauntlet update',
			'gauupdate'
		);
		$this->commandAlias->register(
			$this->moduleName,
			'gauntlet update',
			'gauset'
		);
		$this->commandAlias->register(
			$this->moduleName,
			'gauntlet kill',
			'gaukill'
		);
		foreach (static::BOSS_MAP as $long => $boss) {
			if ($boss === 'vizaresh') {
				$boss = 'gauntlet';
			}
			foreach (['prespawn', 'spawn', 'vulnerable'] as $event) {
				if ($event !== 'prespawn' || isset(self::BOSS_DATA[$long][self::INTERVAL])) {
					$emitter = new WorldBossChannel("{$boss}-{$event}");
					$this->messageHub->registerMessageEmitter($emitter);
				}
			}
		}
		$this->reloadWorldBossTimers();
	}

	/** Debug worldboss-timers */
	#[NCA\HandlesCommand('wbdebug')]
	public function debugWbCommand(CmdContext $context): void {
		$timers = $this->getWorldBossTimers();
		$blocks = [];
		foreach ($timers as $timer) {
			$blocks []= "<header2>{$timer->mob_name}<end>".
				(
					isset($timer->timer)
					? "\n<tab>Spawn timer: <highlight>". Util::unixtimeToReadable($timer->timer) . '<end>'
					: ''
				).
				"\n<tab>Last Spawn: <highlight>". Util::date($timer->spawn) . '<end>'.
				(
					(!isset($timer->next_spawn) || ($timer->spawn === $timer->next_spawn))
					? ''
					: "\n<tab>Next Spawn: <highlight>". Util::date($timer->next_spawn) . '<end>'
				).
				"\n<tab>Last Vulnerable: <highlight>". Util::date($timer->killable) . '<end>'.
				(
					(!isset($timer->next_killable) || ($timer->killable === $timer->next_killable))
					? ''
					: "\n<tab>Next Vulnerable: <highlight>". Util::date($timer->next_killable) . '<end>'
				).
				"\n<tab>Time Submitted: <highlight>". Util::date($timer->time_submitted) . '<end>'.
				"\n<tab>Submitter: <highlight>". $timer->submitter_name . '<end>'.
				"\n<tab>Precise: " . (($this->lastSpawnPrecise[$timer->mob_name]??false) ? '<green>yes<end>' : '<red>no<end>');
		}
		$msg = Text::makeBlob('Worldboss timings', implode("\n\n", $blocks));
		$context->reply($msg);
	}

	#[NCA\HandlesCommand('updatewb')]
	public function updateWbCommand(CmdContext $context): void {
		try {
			$numUpdates = $this->loadTimersFromAPI();
			$context->reply(
				"Timer data successfully loaded from the API. {$numUpdates} ".
				Text::pluralize('timer', $numUpdates) . ' updated.'
			);
		} catch (UserException $e) {
			$context->reply($this->markup->error($e->markup));
		} catch (Throwable $e) {
			$this->logger->error('Error updating timers: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			$context->reply('An error occurred when updating the timers. Please check the logs.');
		}
	}

	/** Get boss timers from timer API */
	#[NCA\HandlesEvent]
	public function loadTimersFromAPIOnConnect(ConnectEvent $event): void {
		$this->loadTimersFromAPI();
	}

	public function loadTimersFromAPI(): int {
		$client = $this->builder->build();

		try {
			$response = $client->request(new Request(static::WORLDBOSS_API));
			$code = $response->getStatus();
			if ($code >= 500 && $code < 600 && --$this->timerRetriesLeft) {
				$this->logger->warning('Worldboss API sent a {code}, retrying in 5s', [
					'code' => $code,
				]);
				delay(5);
				return $this->loadTimersFromAPI();
			}
			if ($code !== 200) {
				$this->logger->error('Worldboss API replied with error {code} ({reason})', [
					'code' => $code,
					'reason' => $response->getReason(),
					'headers' => $response->getHeaderPairs(),
				]);
				return 0;
			}

			$body = $response->getBody()->buffer();
		} catch (Throwable $error) {
			$this->logger->warning('Unknown error from Worldboss API: {error}', [
				'error' => $error->getMessage(),
				'exception' => $error,
			]);
			return 0;
		}
		return $this->handleTimerData($body);
	}

	public function getWorldBossTimer(string $mobName): ?WorldBossTimer {
		$timers = $this->db->table(WorldBossTimer::getTable())
			->where('mob_name', $mobName)
			->asObjArr(WorldBossTimer::class);
		if (!count($timers)) {
			return null;
		}
		$timers = $this->addNextDates($timers);
		return $timers[0];
	}

	public function formatWorldBossMessage(WorldBossTimer $timer, bool $short=true, bool $startpage=false): string {
		if (!isset(self::BOSS_DATA[$timer->mob_name])) {
			throw new Exception("No data available for worldboss '{$timer->mob_name}'.");
		}
		$showSpawn = $this->worldbossShowSpawn;
		$nextSpawnsMessage = $this->getNextSpawnsMessage($timer);
		$spawntimes = Text::makeBlob("Spawntimes for {$timer->mob_name}", $nextSpawnsMessage);

		/** @phpstan-var null|array{int,int,int} */
		$coords = self::BOSS_DATA[$timer->mob_name][self::COORDS] ?? null;
		$mobName = $timer->mob_name;
		if (isset($coords) && !$startpage) {
			$pf = Playfield::tryFrom($coords[2]);
			if (isset($pf) && $pf !== Playfield::Unknown) {
				$wpLink = Text::makeChatcmd(
					$pf->long(),
					"/waypoint {$coords[0]} {$coords[1]} {$coords[2]}"
				);
				$blob = $timer->mob_name . " is in [{$wpLink}]";

				$aou = self::BOSS_DATA[$timer->mob_name][self::AOU];
				$blob .= "\nMore info: [".
					Text::makeChatcmd('guide', "/tell <myname> aou {$aou}").
					'] ['.
					Text::makeChatcmd('see AO-Universe', "/start https://www.ao-universe.com/guides/{$aou}").
					']';
				$mobName = Text::makeBlob(
					$timer->mob_name,
					$blob,
					"Waypoint for {$timer->mob_name}",
				);
			}
		}
		if (isset($timer->next_spawn) && time() < $timer->next_spawn) {
			if ($timer->mob_name === static::VIZARESH) {
				$secsDead = time() - ($timer->next_spawn - 61_200);
				if ($secsDead < 6*60 + 30) {
					$portalOpen = 6*60 + 30 - $secsDead;
					$portalOpenTime = Util::unixtimeToReadable($portalOpen);
					$msg = "The Gauntlet portal will be open for <highlight>{$portalOpenTime}<end>.";
					if (!$short) {
						$msg .= " {$spawntimes}";
					}
					return $msg;
				}
			}
			$timeUntilSpawn = Util::unixtimeToReadable($timer->next_spawn-time());
			if ($showSpawn === static::SPAWN_SHOULD) {
				$spawnTimeMessage = " should spawn in <highlight>{$timeUntilSpawn}<end>";
			} else {
				$spawnTimeMessage = " spawns in <highlight>{$timeUntilSpawn}<end>";
			}
			if ($short) {
				return "{$mobName}{$spawnTimeMessage}.";
			}
		} elseif ($timer->killable < time() && !isset(self::BOSS_DATA[$timer->mob_name][self::INTERVAL])) {
			$days = (int)floor((time() - $timer->spawn) / (24*3_600));
			$spawnTimeMessage = ' last spawn <grey>';
			if ($days > 0) {
				$spawnTimeMessage .= "{$days}d ";
			}
			$intTime = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
				->setTimestamp((time() - $timer->spawn) % (24 * 3_600));
			$spawnTimeMessage .= Safe::pregReplace('/^0h /', '', str_replace(' 0', ' ', $intTime->format('G\\h i\\m'))) . ' ago<end>';
			$usualSpawnInterval = self::BOSS_DATA[$timer->mob_name][self::INTERVAL2] ?? null;
			if (isset($usualSpawnInterval)) {
				$spawnChance = self::BOSS_DATA[$timer->mob_name][self::CHANCE] ?? null;
				if (isset($spawnChance)) {
					$spawnTimeMessage .= '. Spawns every ' . Util::unixtimeToReadable($usualSpawnInterval).
						" ({$spawnChance}% chance)";
				} else {
					$spawnTimeMessage .= '. Can spawn every ' . Util::unixtimeToReadable($usualSpawnInterval);
				}
			}
		} else {
			if ($showSpawn === static::SPAWN_SHOW || $this->lastSpawnPrecise[$timer->mob_name]) {
				$spawnTimeMessage = ' spawned';
			} else {
				$spawnTimeMessage = ' should have spawned';
			}
		}

		if (isset($timer->next_killable)) {
			$killTimeMessage = '';
			if ($timer->next_killable > time()) {
				$timeUntilKill = Util::unixtimeToReadable($timer->next_killable-time());
				$killTimeMessage = " and will be vulnerable in <highlight>{$timeUntilKill}<end>";
			}
			if ($short) {
				return "{$mobName}{$spawnTimeMessage}{$killTimeMessage}.";
			}
			$msg = "{$mobName}{$spawnTimeMessage}{$killTimeMessage}.";
			$msg .= " {$spawntimes}";
			return $msg;
		}
		return "{$timer->mob_name} does currently not have an accurate timer.";
	}

	public function worldBossDeleteCommand(Character $sender, string $mobName): string {
		if ($this->db->table(WorldBossTimer::getTable())
			->where('mob_name', $mobName)
			->delete() === 0
		) {
			return "There is currently no timer for <highlight>{$mobName}<end>.";
		}
		$this->reloadWorldBossTimers();
		return "The timer for <highlight>{$mobName}<end> has been deleted.";
	}

	public function worldBossUpdate(Character $sender, string $mobName, int $vulnerable): bool {
		/** @psalm-var null|array{"interval":int, "immortal":int} */
		$mobData = static::BOSS_DATA[$mobName] ?? null;
		if (!isset($mobData)) {
			return false;
		}
		if ($vulnerable === 0) {
			$vulnerable += $mobData[static::INTERVAL] + $mobData[static::IMMORTAL];
		}
		$vulnerable += time();
		$data = new WorldBossTimer(
			mob_name: $mobName,
			timer: $mobData[static::INTERVAL],
			spawn: $vulnerable - $mobData[static::IMMORTAL],
			killable: $vulnerable,
			time_submitted: time(),
			submitter_name: $sender->name,
		);
		$this->db->upsert($data);
		$this->logger->notice('Update for {mob_name} stored in DB', [
			'mob_name' => $mobName,
			'data' => $data,
		]);
		$this->reloadWorldBossTimers();
		return true;
	}

	/** Show all upcoming world boss spawn timers in the correct order */
	#[NCA\HandlesCommand('wb')]
	#[NCA\Help\Group('worldboss')]
	public function bossCommand(CmdContext $context): void {
		$timers = $this->getWorldBossTimers();
		if (!count($timers)) {
			$msg = "I currently don't have an accurate timer for any boss.";
			$context->reply($msg);
			return;
		}
		for ($i = 0; $i < count($timers); $i++) {
			$timers[$i] = clone $timers[$i];
		}
		$this->addNextDates($timers);
		$messages = array_map($this->formatWorldBossMessage(...), $timers);
		$msg = $messages[0];
		if (count($messages) > 1) {
			$msg = "I'm currently monitoring the following bosses:\n".
				implode("\n", $messages);
		}
		$context->reply($msg);
	}

	/** Show the next spawn time(s) for a world boss */
	#[
		NCA\HandlesCommand('tara'),
		NCA\HandlesCommand('loren'),
		NCA\HandlesCommand('reaper'),
		NCA\HandlesCommand('gauntlet'),
		NCA\HandlesCommand('father'),
		NCA\Help\Group('worldboss')
	]
	public function bossSpawnCommand(CmdContext $context): void {
		$context->reply($this->getWorldBossMessage($this->getMobFromContext($context)));
	}

	/** Mark a worldboss as killed, setting a new timer for it */
	#[
		NCA\HandlesCommand(self::CMD_TARA_UPDATE),
		NCA\HandlesCommand(self::CMD_LOREN_UPDATE),
		NCA\HandlesCommand(self::CMD_REAPER_UPDATE),
		NCA\HandlesCommand(self::CMD_GAUNTLET_UPDATE),
		NCA\HandlesCommand(self::CMD_FATHER_UPDATE),
		NCA\Help\Group('worldboss')
	]
	public function bossKillCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('kill')] string $action
	): void {
		$boss = $this->getMobFromContext($context);
		$this->worldBossUpdate($context->char, $boss, 0);
		$msg = "The timer for <highlight>{$boss}<end> has been updated.";
		$context->reply($msg);
		$msg = "<highlight>{$boss}<end> has been killed.";
		$this->announceBigBossEvent($boss, $msg, 3);
		$this->sendSyncEvent($context->char->name, $boss, 0, $context->forceSync);
	}

	/** Manually update a worldboss's timer by giving the time until it is vulnerable */
	#[
		NCA\HandlesCommand(self::CMD_TARA_UPDATE),
		NCA\HandlesCommand(self::CMD_LOREN_UPDATE),
		NCA\HandlesCommand(self::CMD_REAPER_UPDATE),
		NCA\HandlesCommand(self::CMD_GAUNTLET_UPDATE),
		NCA\HandlesCommand(self::CMD_FATHER_UPDATE),
		NCA\Help\Group('worldboss')
	]
	public function bossUpdateCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('update')] string $action,
		PDuration $durationUntilVulnerable
	): void {
		$boss = $this->getMobFromContext($context);
		$this->worldBossUpdate($context->char, $boss, $durationUntilVulnerable->toSecs());
		$msg = "The timer for <highlight>{$boss}<end> has been updated.";
		$context->reply($msg);
		$this->sendSyncEvent($context->char->name, $boss, $durationUntilVulnerable->toSecs(), $context->forceSync);
	}

	/** Completely remove a worldboss's timer, because you are not interested in it */
	#[
		NCA\HandlesCommand(self::CMD_TARA_UPDATE),
		NCA\HandlesCommand(self::CMD_LOREN_UPDATE),
		NCA\HandlesCommand(self::CMD_REAPER_UPDATE),
		NCA\HandlesCommand(self::CMD_FATHER_UPDATE),
		NCA\Help\Group('worldboss')
	]
	public function bossDeleteCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action
	): void {
		$boss = $this->getMobFromContext($context);
		$msg = $this->worldBossDeleteCommand($context->char, $boss);
		$context->reply($msg);
		$this->sendSyncDeleteEvent($context->char->name, $boss, $context->forceSync);
	}

	/** Check timer to announce big boss events */
	#[NCA\Timer(interval: '1sec')]
	public function checkTimerEvent(Event $eventObj, bool $manual=false): void {
		$lastCheck = $this->lastCheck;
		$this->lastCheck = time();
		$timers = $this->getWorldBossTimers();
		$triggered = false;
		foreach ($timers as $timer) {
			$newTriggered = $this->checkTimer($timer, $lastCheck, $manual);
			$triggered = $triggered || $newTriggered;
		}
		if (!$triggered) {
			return;
		}
		$this->timers = $this->addNextDates($this->timers);
	}

	/** Sync external worldboss timers */
	#[NCA\HandlesEvent]
	public function syncExtWorldbossTimers(SyncWorldbossEvent $event): void {
		if ($event->isLocal()) {
			return;
		}

		/** @var array<string,string> */
		$map = array_flip(static::BOSS_MAP);
		$map['gauntlet'] = $map['vizaresh'];
		$mobName = $map[$event->boss] ?? null;

		if (!isset($mobName)) {
			$this->logger->warning('Received timer update for unknown boss {boss}.', [
				'boss' => $event->boss,
			]);
			return;
		}
		if ($event->vulnerable === 0) {
			$msg = "<highlight>{$mobName}<end> has been killed.";
			$this->announceBigBossEvent($mobName, $msg, 3);
		}
		$this->worldBossUpdate(new Character($event->sender), $mobName, $event->vulnerable);
		$this->checkTimerEvent(new TimerEvent(1), true);
	}

	/** Sync external worldboss timer deletes */
	#[NCA\HandlesEvent]
	public function syncExtWorldbossDeletes(SyncWorldbossDeleteEvent $event): void {
		if ($event->isLocal()) {
			return;
		}

		/** @var array<string,string> */
		$map = array_flip(static::BOSS_MAP);
		$map['gauntlet'] = $map['vizaresh'];
		$mobName = $map[$event->boss] ?? null;

		if (!isset($mobName)) {
			$this->logger->warning('Received timer update for unknown boss {boss}.', [
				'boss' => $event->boss,
			]);
			return;
		}
		$this->worldBossDeleteCommand(new Character($event->sender), $mobName);
	}

	#[
		NCA\NewsTile(
			name: 'boss-timers',
			description: 'A list of upcoming boss spawn timers',
			example: "<header2>Boss timers<end>\n".
				"<tab>The Hollow Reaper spawns in <highlight>8 hrs 18 mins 26 secs<end>.\n".
				"<tab>Tarasque spawns in <highlight>8 hrs 1 min 48 secs<end>.\n".
				'<tab>The Gauntlet portal will be open for <highlight>5 mins 9 secs<end>.'
		)
	]
	public function bossTimersNewsTile(string $sender): ?string {
		$timers = $this->getWorldBossTimers();
		if (!count($timers)) {
			return null;
		}
		$blob = '<header2>Boss timers<end>';
		foreach ($timers as $timer) {
			if (isset($timer->timer)) {
				$blob .= "\n<tab>" . $this->formatWorldBossMessage($timer, true, true);
			}
		}
		return $blob;
	}

	#[
		NCA\NewsTile(
			name: 'all-boss-timers',
			description: 'A list of all boss spawn timers',
			example: "<header2>Boss timers<end>\n".
				"<tab>Zaal The Immortal last spawn <grey>7h 13m ago<end>. Spawns every 6 hrs (75% chance).\n".
				"<tab>Tarasque spawns in <highlight>8 hrs 1 min 48 secs<end>.\n".
				'<tab>The Gauntlet portal will be open for <highlight>5 mins 9 secs<end>.'
		)
	]
	public function allBossTimersNewsTile(string $sender): ?string {
		$timers = $this->getWorldBossTimers();
		if (!count($timers)) {
			return null;
		}
		$blob = '<header2>Boss timers<end>';
		foreach ($timers as $timer) {
			$blob .= "\n<tab>" . $this->formatWorldBossMessage($timer, true, true);
		}
		return $blob;
	}

	#[
		NCA\NewsTile(
			name: 'tara-timer',
			description: 'The current tara timer',
			example: "<header2>Tara timer<end>\n".
				'<tab>Tarasque spawns in <highlight>8 hrs 1 min 48 secs<end>.'
		)
	]
	public function taraTimerNewsTile(string $sender): ?string {
		$timer = $this->getWorldBossTimer(static::TARA);
		if (!isset($timer)) {
			return null;
		}
		$blob = "<header2>Tara timer<end>\n".
			'<tab>' . $this->formatWorldBossMessage($timer, true);
		return $blob;
	}

	#[
		NCA\NewsTile(
			name: 'gauntlet-timer',
			description: 'Show when Vizaresh spawns/is vulnerable',
			example: "<header2>Gauntlet<end>\n".
				'<tab>The Gauntlet portal will be open for <highlight>5 mins 9 secs<end>.'
		)
	]
	public function gauntletTimerNewsTile(string $sender): ?string {
		$timer = $this->getWorldBossTimer(static::VIZARESH);
		if (!isset($timer)) {
			return null;
		}
		$blob = "<header2>Gauntlet<end>\n".
			'<tab>' . $this->formatWorldBossMessage($timer, true);
		return $blob;
	}

	#[
		NCA\NewsTile(
			name: 'gauntlet',
			description: 'Show when Vizaresh spawns/is vulnerable',
			example: "<header2>Gauntlet<end>\n".
				"<tab>The Gauntlet portal will be open for <highlight>5 mins 9 secs<end>.\n".
				'<tab><omni>Omni Gauntlet buff<end> runs out in <highlight>4 hrs 59 mins 31 secs<end>.'
		)
	]
	public function gauntletNewsTile(string $sender): ?string {
		$timer = $this->getWorldBossTimer(static::VIZARESH);
		$buffLine = $this->gauntletBuffController->getGauntletBuffLine();
		if (!isset($timer) && !isset($buffLine)) {
			return null;
		}
		$blob = '<header2>Gauntlet<end>';
		if (isset($timer)) {
			$blob .= "\n<tab>" . $this->formatWorldBossMessage($timer, true, true);
		}
		if (isset($buffLine)) {
			$blob .= "\n{$buffLine}";
		}
		return $blob;
	}

	/**
	 * Check if the given timer is more accurate than our own stored
	 * information, and if so, update our database and timers.
	 */
	protected function handleApiTimer(ApiSpawnData $timer): bool {
		$this->logger->info('Received timer information for {name} on RK{dimension}.', [
			'name' => $timer->name,
			'dimension' => $timer->dimension,
		]);
		if ($timer->dimension !== $this->config->main->dimension) {
			return false;
		}

		/** @var array<string,string> */
		$map = array_flip(static::BOSS_MAP);
		$map['gauntlet'] = $map['vizaresh'];
		$mobName = $map[$timer->name] ?? null;
		if (!isset($mobName)) {
			$this->logger->warning('Received timer information for unknown boss {boss}.', [
				'boss' => $timer->name,
			]);
			return false;
		}
		$ourTimer = $this->getWorldBossTimer($mobName);
		$apiTimer = $this->apiTimerToWorldbossTimer($timer, $mobName);
		if (isset($ourTimer) && (int)$apiTimer->next_spawn <= (int)$ourTimer->next_spawn) {
			if (in_array($ourTimer->submitter_name, ['Timer-API', 'Nadybot', '_Nadybot'], true)) {
				$this->lastSpawnPrecise[$mobName] = true;
			}
			return false;
		}
		$this->logger->info('Updating {boss} timer from API', ['boss' => $mobName]);
		$this->worldBossUpdate(
			new Character('Timer-API'),
			$mobName,
			($apiTimer->next_killable??time()) - time()
		);
		$this->lastSpawnPrecise[$mobName] = true;
		return true;
	}

	/** Convert timer information from the API into an actual timer with correct information */
	protected function apiTimerToWorldbossTimer(ApiSpawnData $timer, string $mobName): WorldBossTimer {
		if (!isset(self::BOSS_DATA[$mobName])) {
			throw new Exception('Unknown boss encountered');
		}

		$interval = self::BOSS_DATA[$mobName][self::INTERVAL] ?? null;

		$killable = $timer->last_spawn + self::BOSS_DATA[$mobName][self::IMMORTAL];
		$newTimer = new WorldBossTimer(
			spawn: $timer->last_spawn,
			killable: $killable,
			next_killable: $killable,
			mob_name: $mobName,
			timer: $interval,
			submitter_name: 'timer_api',
		);
		$this->addNextDates([$newTimer]);
		return $newTimer;
	}

	/**
	 * @param iterable<WorldBossTimer> $timers
	 *
	 * @return list<WorldBossTimer>
	 */
	protected function addNextDates(iterable $timers): array {
		$showSpawn = $this->worldbossShowSpawn;
		$newTimers = [];
		foreach ($timers as $timer) {
			$invulnerableTime = $timer->killable - $timer->spawn;
			$timer->next_killable = $timer->killable;
			$timer->next_spawn    = $timer->spawn;
			$wasPrecise = isset($this->lastSpawnPrecise[$timer->mob_name]) && $this->lastSpawnPrecise[$timer->mob_name];
			if ($showSpawn === static::SPAWN_EVENT && !$wasPrecise) {
				$newTimers []= $timer;
				continue;
			}
			if ($timer->next_killable <= time() && !isset($timer->timer)) {
				if (time() - $timer->next_killable <= 48 *3_600) {
					$newTimers []= $timer;
				}
				continue;
			}
			if (isset($timer->timer)) {
				while ($timer->next_killable <= time()) {
					$timer->next_killable += $timer->timer + $invulnerableTime;
					$timer->next_spawn    += $timer->timer + $invulnerableTime;
				}
			}
			$newTimers []= $timer;
		}
		usort($newTimers, static function (WorldBossTimer $a, WorldBossTimer $b): int {
			// @mago-ignore analysis:possibly-null-operand,possibly-null-operand
			return $a->next_spawn <=> $b->next_spawn; // @phpstan-ignore-line
		});
		return $newTimers;
	}

	/** @return list<WorldBossTimer> */
	protected function getWorldBossTimers(): array {
		return $this->timers;
	}

	protected function reloadWorldBossTimers(): void {
		$timers = $this->db->table(WorldBossTimer::getTable())
			->asObjArr(WorldBossTimer::class);
		$this->timers = $this->addNextDates($timers);
	}

	protected function niceTime(int $timestamp): string {
		return (new DateTimeImmutable())
			->setTimestamp($timestamp)
			->format('D, H:i T (d-M-Y)');
	}

	protected function getNextSpawnsMessage(WorldBossTimer $timer, int $howMany=10): string {
		if (!isset($timer->timer)) {
			return '';
		}
		$multiplicator = $timer->timer + $timer->killable - $timer->spawn;
		$times = [];
		if (isset($timer->next_spawn)) {
			for ($i = 0; $i < $howMany; $i++) {
				$spawnTime = $timer->next_spawn + $i*$multiplicator;
				$times []= $this->niceTime($spawnTime);
			}
		} else {
			$times []= 'unknown';
		}
		$msg = 'Timer updated'.
			' at <highlight>'.$this->niceTime($timer->time_submitted)."<end>.\n\n".
			"<header2>Next spawntimes<end>\n".
			'<tab>- '.implode("\n<tab>- ", $times);
		return $msg;
	}

	protected function getWorldBossMessage(string $mobName): string {
		$timer = $this->getWorldBossTimer($mobName);
		if ($timer === null) {
			$msg = "I currently don't have an accurate timer for <highlight>{$mobName}<end>.";
			return $msg;
		}
		return $this->formatWorldBossMessage($timer, false);
	}

	protected function sendSyncEvent(string $sender, string $mobName, int $immortal, bool $forceSync): void {
		$event = new SyncWorldbossEvent(
			boss: static::BOSS_MAP[$mobName],
			vulnerable: $immortal,
			sender: $sender,
			forceSync: $forceSync,
		);
		$this->eventManager->dispatch($event);
	}

	protected function sendSyncDeleteEvent(string $sender, string $mobName, bool $forceSync): void {
		$event = new SyncWorldbossDeleteEvent(
			boss: static::BOSS_MAP[$mobName],
			sender: $sender,
			forceSync: $forceSync,
		);
		$this->eventManager->dispatch($event);
	}

	protected function getMobFromContext(CmdContext $context): string {
		/** @var array<string,string> */
		$mobs = array_flip(static::BOSS_MAP);
		$mobs['gauntlet'] = $mobs['vizaresh'];
		$mobs['father'] = $mobs['father-time'];
		return $mobs[explode(' ', strtolower($context->message))[0]];
	}

	/**
	 * Announce an event
	 *
	 * @param string|InlineContent $msg  The message to send
	 * @param int                  $step 1 => spawns soon, 2 => has spawned, 3 => vulnerable
	 */
	protected function announceBigBossEvent(string $boss, string|InlineContent $msg, int $step): void {
		if (time() - ($this->sentNotifications[$boss][$step]??0) < 30) {
			return;
		}
		$this->sentNotifications[$boss] ??= [];
		$this->sentNotifications[$boss][$step] = time();
		$event = 'spawn';
		if ($step === 1) {
			$event = 'prespawn';
		} elseif ($step === 3) {
			$event = 'vulnerable';
		}
		$bossName = static::BOSS_MAP[$boss] ?? null;
		if ($bossName === 'vizaresh') {
			$bossName = 'gauntlet';
		} elseif ($bossName === null) {
			return;
		}
		$rMsg = $this->markup->routableMessage($msg);

		/** @var string */
		$bossName = static::BOSS_MAP[$boss];
		$rMsg->appendPath(new Source(
			'spawn',
			"{$bossName}-{$event}",
			implode('-', array_map('ucfirst', explode('-', $bossName)))
		));
		$this->messageHub->handle($rMsg);
	}

	/** Does the mob spawn in exactly 15 minutes from now? */
	private function isPrespawn(WorldBossTimer $timer, int $lastCheck, bool $manual): bool {
		return (int)$timer->next_spawn > $lastCheck+15*60
			&& (int)$timer->next_spawn <= time()+15*60;
	}

	/** Did the mob spawn just now? */
	private function isSpawn(WorldBossTimer $timer, int $lastCheck, bool $manual): bool {
		return (
			(int)$timer->next_spawn > $lastCheck
			&& (int)$timer->next_spawn <= time()
		) || (
			$manual
			&& isset($timer->next_spawn)
			&& $timer->next_spawn <= time()
			&& time() - $timer->next_spawn < 10
		);
	}

	/** Did the mob become vulnerable just now? */
	private function isVulnerable(WorldBossTimer $timer, int $lastCheck, bool $manual): bool {
		$nextKillTime = null;
		$invulnerableTime = $timer->killable - $timer->spawn;
		if (isset($timer->timer, $timer->next_spawn)) {
			$nextKillTime = $timer->next_spawn + $timer->timer + $invulnerableTime;
		}
		return (
			(int)$timer->next_killable > $lastCheck
			&& (int)$timer->next_killable <= time()
		) || (
			$timer->next_killable === $nextKillTime
		);
	}

	/** Check and trigger a single timer */
	private function checkTimer(WorldBossTimer $timer, int $lastCheck, bool $manual): bool {
		if (!array_key_exists($timer->mob_name, static::BOSS_DATA)) {
			$this->logger->warning('Timer for unknown boss {boss} found, skipping', [
				'boss' => $timer->mob_name,
			]);
			return false;
		}
		$showSpawn = $this->worldbossShowSpawn;
		$tokens = [
			'mob-name' => $timer->mob_name,
			'c-mob-name' => B::strong($timer->mob_name),
		];

		/** @var int */
		$invulnDuration = static::BOSS_DATA[$timer->mob_name][static::IMMORTAL];
		$tokens['immortal'] = Util::unixtimeToReadable($invulnDuration);
		$tokens['c-immortal'] = B::strong($tokens['immortal']);
		if ($this->isPrespawn($timer, $lastCheck, $manual)) {
			assert(isset($timer->next_spawn), 'A pre-spawn timer must know the next spawn');
			$this->logger->notice('{boss} pre-spawn check success', ['boss' => $timer->mob_name]);
			$tokens['next-spawn'] = Util::unixtimeToReadable($timer->next_spawn-time());
			$tokens['c-next-spawn'] = B::strong($tokens['next-spawn']);
			$msg = $this->markup->renderTemplate($this->willSpawnText, TemplateFormat::AoXml, $tokens);
			$this->announceBigBossEvent($timer->mob_name, $msg, 1);
			return true;
		}
		if ($this->isSpawn($timer, $lastCheck, $manual)) {
			$this->logger->info('{mob_name} spawn check success, manual: {manual}', [
				'mob_name' => $timer->mob_name,
				'manual' => $manual ? 'true' : 'false',
				// @mago-ignore analysis:invalid-type-cast
				'timer' => (array)$timer,
			]);
			$this->lastSpawnPrecise[$timer->mob_name] = $manual;
			if ($showSpawn === static::SPAWN_EVENT && !$manual) {
				$this->logger->info(
					'SPAWN_EVENT for spawn skipped, not manual',
					// @mago-ignore analysis:invalid-type-cast
					['timer' => (array)$timer],
				);
				return false;
			} elseif ($showSpawn === static::SPAWN_SHOULD && !$manual) {
				$msg = $this->markup->renderTemplate($this->shouldSpawnText, TemplateFormat::AoXml, $tokens);
			} else {
				if (isset($timer->next_killable) && $timer->next_killable > time()) {
					$tokens['immortal'] = Util::unixtimeToReadable($timer->next_killable-time());
					$tokens['c-immortal'] = B::strong($tokens['immortal']);
				}
				$msg = B::text(
					$this->markup->renderTemplate($this->hasSpawnedText, TemplateFormat::AoXml, $tokens),
					$this->getBossWP($timer),
				);
			}
			$this->announceBigBossEvent($timer->mob_name, $msg, 2);
			return true;
		}
		if ($this->isVulnerable($timer, $lastCheck, $manual)) {
			$this->logger->info(
				'{mob_name} killable check success. Manual: {manual}',
				[
					'mob_name' => $timer->mob_name,
					'manual' => $manual ? 'true' : 'false',
					// @mago-ignore analysis:invalid-type-cast
					'timer' => (array)$timer,
				]
			);
			// With this setting, we only want to show "is mortal" when we are 100% sure
			if ($showSpawn === static::SPAWN_EVENT && !$this->lastSpawnPrecise[$timer->mob_name]) {
				$this->logger->info('SPAWN_EVENT for vulnerable skipped, not manual', [
					// @mago-ignore analysis:invalid-type-cast
					'timer' => (array)$timer,
				]);
				return false;
			} elseif ($showSpawn === static::SPAWN_SHOULD && !$this->lastSpawnPrecise[$timer->mob_name]) {
				$msg = $this->markup->renderTemplate($this->shouldVulnerableText, TemplateFormat::AoXml, $tokens);
			} else {
				$msg = $this->markup->renderTemplate($this->isVulnerableText, TemplateFormat::AoXml, $tokens);
			}
			$this->announceBigBossEvent($timer->mob_name, $msg, 3);
			return true;
		}
		return false;
	}

	/** A link to a window with the waypoint to $timer's boss, or "." if its place is unknown */
	private function getBossWP(WorldBossTimer $timer): InlineContent {
		/** @var null|array{int,int,int} */
		$coords = static::BOSS_DATA[$timer->mob_name][static::COORDS] ?? null;
		if (!isset($coords)) {
			return B::text('.');
		}
		$pf = Playfield::tryFrom($coords[2]);
		if (!isset($pf) || $pf === Playfield::Unknown) {
			return B::text('');
		}
		$window = B::window("Waypoint for {$timer->mob_name}")->add(B::format(
			'{mob} is in [{waypoint}]',
			mob: $timer->mob_name,
			waypoint: B::waypoint(x: $coords[0], y: $coords[1], pf: $coords[2], label: $pf->long()),
		));

		/** @var ?int */
		$aou = self::BOSS_DATA[$timer->mob_name][self::AOU] ?? null;
		if (isset($aou)) {
			$window->add(B::format(
				'More info: [{guide}] [{aoUniverse}]',
				guide: B::cmd("aou {$aou}", 'guide'),
				aoUniverse: B::url("https://www.ao-universe.com/guides/{$aou}", 'see AO-Universe'),
			));
		}
		return B::format(' [{popup}]', popup: $window->link('waypoint'));
	}

	/**
	 * Parse the incoming data and call the function to handle the
	 * timers if the data is valid.
	 *
	 * @return int Number if updated timers
	 */
	private function handleTimerData(string $body): int {
		if (!strlen($body)) {
			$this->logger->error('Worldboss API sent an empty reply');
			return 0;
		}

		/** @var list<ApiSpawnData> */
		$timers = [];
		try {
			$data = Safe::jsonDecode($body, Type\vec(Type\mixedDict()));
			$timers = Hydrator::literalHydrateObjects(ApiSpawnData::class, $data)->toArray();
		} catch (JsonException | UnableToHydrateObject) {
			$this->logger->error('Worldboss API sent invalid json.', [
				'json' => $body,
			]);
			return 0;
		}
		$numUpdates = 0;
		foreach ($timers as $timer) {
			if ($this->handleApiTimer($timer)) {
				$numUpdates++;
			}
		}
		return $numUpdates;
	}
}
