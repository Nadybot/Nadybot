<?php declare(strict_types=1);

namespace Nadybot\Core;

use function Amp\{async, delay};
use function Amp\Future\await;
use function Safe\sapi_windows_set_ctrl_handler;

use Amp\ByteStream\StreamException;
use Amp\Pipeline\Pipeline;
use AO\Client\{MultiClient, WorkerConfig, WorkerPackage};
use AO\Exceptions\AccountsFrozenException;
use AO\{FrozenAccount, Group, Package, SendPriority, Utils};
use AO\Group\{GroupId, GroupType};
use AO\Markup\{Build as B, Content, Document};
use AO\Package\OutPackage;
use BackedEnum;
use Error;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Channels\PrivateChannel,
	Channels\PrivateMessage,
	Config\BotConfig,
	Modules\BAN\BanController,
	Modules\LIMITS\LimitsController,
	Modules\PREFERENCES\PreferenceDefinition,
	Modules\PREFERENCES\Preferences,
	Routing\Character,
	Routing\RoutableMessage,
	Routing\Source,
	SettingHandlers\SettingHandler,
	Types\AccessLevel,
	Types\ModuleInstanceInterface,
};
use Nadybot\Core\Channels\OrgChannel;
use Nadybot\Core\DBSchema\{
	Audit,
	CmdCfg,
	EventCfg,
	HlpCfg,
	LastOnline,
	Setting,
};
use Nadybot\Core\Events\{
	ExtJoinPrivRequest,
	GuildChannelMsgEvent,
	JoinMyPrivEvent,
	JoinPrivEvent,
	LeaveMyPrivEvent,
	LeavePrivEvent,
	LogoffEvent,
	LogonEvent,
	MyPrivateChannelMsgEvent,
	OrgMsgChannelMsgEvent,
	OtherLeavePrivEvent,
	PackageEvent,
	PongEvent,
	PrivateChannelMsgEvent,
	RecvMsgEvent,
	SendGuildEvent,
	SendMsgEvent,
	SendPrivEvent,
	SettingEvent,
	TowersChannelMsgEvent
};
use Nadybot\Core\Exceptions\{
	StopExecutionException,
	UserException
};
use Psr\Log\LoggerInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Revolt\EventLoop;
use Throwable;

/**
 * The main bot that runs the main loop to read and process AO packets
 */
#[NCA\Instance]
class Nadybot {
	public const string PING_IDENTIFIER = 'Nadybot';

	/** Name of the org channel if no one is logged into the game */
	public const string UNKNOWN_ORG = 'Clan (name unknown)';

	/** The actual AO client to send and receive packets from */
	public MultiClient $aoClient;

	/** The currently logged in character or null if not logged in */
	public ?Character $char=null;

	/** Enable colors for the guild channel */
	#[NCA\Setting\Boolean]
	public bool $guildChannelColors = true;

	/** Enable colors for private channels */
	#[NCA\Setting\Boolean]
	public bool $privChannelColors = true;

	/** Enable colors for the tell-messages */
	#[NCA\Setting\Boolean]
	public bool $tellColors = true;

	/** Enable the guild channel */
	#[NCA\Setting\Boolean]
	public bool $guildChannelStatus = true;

	/** When using workers, allow sending tells via the workers */
	#[NCA\Setting\Boolean]
	public bool $allowMassTells = true;

	/** When using workers, always send tells via the workers */
	#[NCA\Setting\Boolean]
	public bool $forceMassTells = false;

	/** When using workers, always reply via the worker that received the tell */
	#[NCA\Setting\Boolean]
	public bool $replyOnSameWorker = false;

	/** When using workers, always send multi-page replies via one worker */
	#[NCA\Setting\Boolean]
	public bool $pagingOnSameWorker = true;

	/** Internal counter of sent mass messages */
	private int $numSpamMsgsSent = 0;

	/** UNIX time stamp when the bot was started */
	private int $started = 0;

	/**
	 * Names of private channels we're in
	 *
	 * @var array<string,true>
	 */
	private array $privateChats = [];

	/**
	 * Names of players in our private channel
	 *
	 * @var array<string,true>
	 */
	private array $chatlist = [];

	/**
	 * A list of channels that we ignore messages from
	 *
	 * Ignore Messages from Vicinity/IRRK New Wire/OT OOC/OT Newbie OOC...
	 *
	 * @var list<string>
	 */
	private array $channelsToIgnore = [
		'IRRK News Wire', 'OT OOC', 'OT Newbie OOC', 'OT shopping 11-50',
		'Tour Announcements', 'Neu. Newbie OOC', 'Neu. shopping 11-50', 'Neu. OOC', 'Clan OOC',
		'Clan Newbie OOC', 'Clan shopping 11-50', 'OT German OOC', 'Clan German OOC', 'Neu. German OOC',
	];

	/**
	 * Internal queue tracking for which buddy we're awaiting online/offline events
	 *
	 * @todo Figure out if still needed
	 *
	 * @var list<int>
	 */
	private array $buddyQueue = [];

	/** Is the bot done with initial setup and receiving startup packages */
	private bool $ready = false;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private SubcommandManager $subcommandManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private HelpManager $helpManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private Preferences $preferences;

	#[NCA\Inject]
	private BanController $banController;

	#[NCA\Inject]
	private EventFeed $eventFeed;

	#[NCA\Inject]
	private LimitsController $limitsController;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private BotConfig $config;

	/**
	 * A cache for UID to character name
	 *
	 * @var array<int,string>
	 */
	private array $uidToName = [];

	/**
	 * A cache for character name to UID
	 *
	 * @var array<string,int>
	 */
	private array $nameToUid = [];

	/** Our org channel, or `null` if unknown, or not applicable */
	private ?Group $orgGroup = null;

	/** How many buddies can this bot hold */
	private int $buddyListSize = 0;

	/** Is the bot currently trying to stop? */
	private bool $shuttingDown = false;

	/** Initialize the bot */
	public function init(): void {
		$this->started = time();

		$this->logger->info('Initializing bot');

		$this->subcommandManager->init();
		$this->eventManager->init();
		$this->helpManager->init();
		$this->settingManager->init();

		$this->db->beginTransaction();
		$allClasses = get_declared_classes();
		foreach ($allClasses as $class) {
			$this->registerEvents($class);
			$this->registerSettingHandlers($class);
		}
		$this->db->commit();
		EventLoop::setErrorHandler(function (Throwable $e): void {
			$this->logger->error('{error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		});
		$this->db->beginTransaction();
		$start = \Amp\now();
		foreach (Registry::getAllInstances() as $name => $instance) {
			$this->initializeInstance($name, $instance);
		}
		if ($this->db->inTransaction()) {
			$this->db->commit();
		}
		$duration = \Amp\now() - $start;
		$this->logger->notice('Setups done in {duration}s', [
			'duration' => number_format($duration, 3),
		]);
		$reaper = EventLoop::delay(6, $this->setupReaper(...));
		EventLoop::unreference($reaper);
		EventLoop::run();
		EventLoop::cancel($reaper);

		$this->settingManager::$isInitialized = true;

		// Delete old entries in the DB
		$this->db->table(CmdCfg::getTable())
			->where('verify', 0)
			->asObj(CmdCfg::class)
			->each(function (CmdCfg $row): void {
				$this->logger->notice(
					"Deleting removed command '{command}' from module {module}",
					[
						'command' => $row->cmd,
						'module' => $row->module,
					]
				);
			});
		$this->db->table(CmdCfg::getTable())->where('verify', 0)->delete();
		$this->db->table(EventCfg::getTable())->where('verify', 0)->delete();
		$this->db->table(Setting::getTable())->where('verify', 0)
			->asObj(Setting::class)
			->each(function (Setting $row): void {
				$this->logger->notice(
					"Deleting removed setting '{setting}' from module {module}",
					[
						'setting' => $row->name,
						'module' => $row->module,
					]
				);
			});
		$this->db->table(HlpCfg::getTable())->where('verify', 0)->delete();
		$this->db->table(Setting::getTable())->where('verify', 0)->delete();

		$this->commandManager->loadCommands();
		$this->subcommandManager->loadSubcommands();
		$this->commandAlias->loadAliases();
		$this->eventManager->loadEvents();
	}

	/** Cache a given UID/character name combination */
	public function cacheUidNameMapping(string $name, int $uid): void {
		$name = Utils::normalizeCharacter($name);
		$this->uidToName[$uid] = $name;
		$this->nameToUid[$name] = $uid;
	}

	/** Get our org's channel */
	public function getOrgGroup(): ?Group {
		return $this->orgGroup;
	}

	/**
	 * Get all the public channels we're member of
	 *
	 * @return array<string,Group>
	 */
	public function getGroups(): array {
		return $this->aoClient->getGroups();
	}

	/** Get a public channel by its name */
	public function getGroupByName(string $group): ?Group {
		return $this->aoClient->getGroup($group);
	}

	/** Get a public channel by its ID */
	public function getGroupById(string|GroupId $groupId): ?Group {
		if (is_string($groupId)) {
			$groupId = GroupId::fromBinary($groupId);
		}
		return $this->aoClient->getGroup($groupId);
	}

	/**
	 * Send a package to the Anarchy Online chat server
	 *
	 * @param \AO\Package\OutPackage $package  The package to send
	 * @param null|string            $worker   Use a specific worker, or `null` for the main one
	 * @param SendPriority           $priority Priority of the message
	 */
	public function sendPackage(
		OutPackage $package,
		?string $worker=null,
		SendPriority $priority=SendPriority::Medium,
	): void {
		if (BotRunner::getArguments()->testRun) {
			if ($package instanceof Package\Out\PrivateChannelMessage) {
				return;
			}
			if ($package instanceof Package\Out\GroupMessage) {
				return;
			}
			if ($package instanceof Package\Out\Tell) {
				return;
			}
		}
		try {
			$this->aoClient->write(package: $package, worker: $worker, priority: $priority);
		} catch (StreamException $e) {
			$this->logger->critical('Error sending package to AO: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			try {
				$this->aoClient->disconnect();
			} catch (Throwable) {
			}
			exit(1);
		}
	}

	/** Connect to AO chat servers */
	public function connectAO(): void {
		$workers = [new WorkerConfig(
			dimension: $this->config->main->dimension,
			username: $this->config->main->login,
			password: $this->config->main->password,
			character: $this->config->main->character,
		)];
		foreach ($this->config->worker as $worker) {
			$workers []= new WorkerConfig(
				dimension: $worker->dimension,
				username: $worker->login,
				password: $worker->password,
				character: $worker->character,
			);
		}

		$this->aoClient = new MultiClient(
			workers: $workers,
			mainCharacter: $this->config->main->character,
			logger: new LoggerWrapper('Core/Multi'),
		);
		do {
			$loggedIn = false;
			try {
				$this->aoClient->login();
				$loggedIn = true;
			} catch (AccountsFrozenException $e) {
				$unfreezers = array_map(
					static function (FrozenAccount $account): AccountUnfreezer {
						$unfreezer = new AccountUnfreezer($account);
						Registry::injectDependencies($unfreezer);
						return $unfreezer;
					},
					$e->getAccounts(),
				);
				try {
					/** @psalm-suppress MixedArgumentTypeCoercion */
					Pipeline::fromIterable($unfreezers)
						->concurrent(5)
						->forEach(static function (AccountUnfreezer $unfreezer): void {
							$unfreezer->unfreeze();
						});
				} catch (\Throwable $e) {
					$this->logger->error('{error}', [
						'error' => $e->getMessage(),
						'exception' => $e,
					]);
				}
				// @phpstan-ignore-next-line
				$this->logger->notice('Waiting {delay}s before retrying logging in', [
					'delay' => 5,
				]);
				delay(5);
			}
		} while (!$loggedIn);
		$this->char = new Character(
			name: $this->config->main->character,
			id: $this->getUid($this->config->main->character),
			dimension: $this->config->main->dimension
		);

		$this->buddyListSize = count($workers) * 1_000;
		$this->logger->notice('Successfully logged in', [
			'name' => $this->config->main->character,
			'login' => $this->config->main->login,
			'server' => $this->config->main->dimension,
		]);
		$pc = new PrivateChannel($this->config->main->character);
		Registry::injectDependencies($pc);
		$this->messageHub
			->registerMessageReceiver($pc)
			->registerMessageEmitter($pc);

		$pm = new PrivateMessage();
		Registry::injectDependencies($pm);
		$this->messageHub
			->registerMessageReceiver($pm)
			->registerMessageEmitter($pm);
		$this->commandManager->registerSource(Source::PRIV . '(*)');
		$this->commandManager->registerSource(Source::ORG);
		$this->commandManager->registerSource(Source::TELL . '(*)');
	}

	/** The main endless-loop of the bot */
	public function run(): void {
		$this->aoClient->onReady($this->onReady(...));
		$this->eventFeed->mainLoop();
		EventLoop::setErrorHandler($this->errorHandler(...));

		if (function_exists('sapi_windows_set_ctrl_handler')) {
			sapi_windows_set_ctrl_handler($this->signalHandler(...), true);
		} else {
			EventLoop::onSignal(\SIGTERM, $this->signalHandler(...));
			EventLoop::onSignal(\SIGINT, $this->signalHandler(...));
		}
		EventLoop::queue($this->aoPackageLoop(...));
		EventLoop::repeat(1, $this->sendPings(...));
		EventLoop::run();
		$this->logger->notice('Graceful shutdown.');
	}

	/**
	 * Is the bot being shut down intentionally?
	 *
	 * @psalm-assert-if-true true $this->shuttingDown
	 */
	public function isShuttingDown(): bool {
		return $this->shuttingDown;
	}

	/**
	 * Restart the bot
	 *
	 * @return never
	 *
	 * @phpstan-ignore-next-line
	 */
	public function restart(): void {
		$this->aoClient->disconnect();
		$this->logger->notice('The Bot is restarting.');
		$this->shuttingDown = true;
		exit(-1);
	}

	/**
	 * Shutdown the bot
	 *
	 * @return never
	 *
	 * @phpstan-ignore-next-line
	 */
	public function shutdown(): void {
		$this->aoClient->disconnect();
		$this->logger->notice('The Bot is shutting down.');
		$this->shuttingDown = true;
		exit(10);
	}

	/**
	 * Render one message into the pages for the AO game client
	 *
	 * Pagination happens here, in the sink, and not in the module that created
	 * the message. A string is imported as a document first; strings that other
	 * bots already rendered (marked with Blob::LITERAL) are imported as external
	 * messages, so they look as they came in.
	 *
	 * @param string|Content $message       The message to render
	 * @param bool           $renderColors  Set to `false` to strip the colours
	 * @param bool           $formatMessage Set to `false` to leave strings as they are
	 *
	 * @return list<string>
	 */
	public function aomlPages(string|Content $message, bool $renderColors, bool $formatMessage=true): array {
		if (is_string($message) && !$formatMessage) {
			return [$message];
		}
		return $this->markup->aoml($message, renderColors: $renderColors);
	}

	/**
	 * Send a message to a private channel
	 *
	 * @param string|Content|iterable<string|Content> $message      One or
	 *                                                              more messages
	 *                                                              to send
	 * @param bool                                    $disableRelay Set to true to disable relaying the message into the org/guild channel
	 * @param ?string                                 $group        Name of the private group to send message into or null for the bot's own
	 */
	public function sendPrivate(string|Content|iterable $message, bool $disableRelay=false, ?string $group=null, bool $addDefaultColor=true): void {
		if (is_iterable($message)) {
			async(function () use ($message, $disableRelay, $group, $addDefaultColor): void {
				foreach ($message as $page) {
					$this->sendPrivate($page, $disableRelay, $group, $addDefaultColor);
				}
			})->await();
			return;
		}

		if ($group === null) {
			$group = $this->config->main->character;
		}
		$uid = $this->getUid($group);
		if (!isset($uid)) {
			return;
		}

		$pages = $this->aomlPages($message, renderColors: $this->privChannelColors);
		$privColor = '';
		if ($addDefaultColor) {
			$privColor = $this->settingManager->getString('default_priv_color') ?? '';
		}

		$sender = [async(function () use ($privColor, $pages, $uid): void {
			foreach ($pages as $page) {
				$this->sendPackage(
					new Package\Out\PrivateChannelMessage(
						channelId: $uid,
						message: $privColor.$page
					)
				);
			}
		})];
		$event = new SendPrivEvent(
			channel: $group,
			message: $this->eventMessage($message),
			sender: $this->config->main->character,
			disableRelay: $disableRelay,
		);
		$this->eventManager->dispatch($event);
		if (!$disableRelay) {
			$rMessage = $this->markup->routableMessage($message);
			$rMessage->setCharacter(new Character($this->config->main->character, $this->char?->id));
			$label = null;
			if (strlen($this->config->general->orgName)) {
				$label = 'Guest';
			}
			$rMessage->prependPath(new Source(Source::PRIV, $this->config->main->character, $label));
			$sender []= async($this->messageHub->handle(...), $rMessage);
		}
		await($sender);
	}

	/**
	 * Send one or more messages into the org/guild channel
	 *
	 * @param string|Content|iterable<string|Content> $message      One or
	 *                                                              more messages
	 *                                                              to send
	 * @param bool                                    $disableRelay Set to true to disable relaying the message into the bot's private channel
	 * @param SendPriority                            $priority     The priority of the message or medium if unset
	 */
	public function sendGuild(
		string|Content|iterable $message,
		bool $disableRelay=false,
		SendPriority $priority=SendPriority::Medium,
		bool $addDefaultColor=true
	): void {
		$orgGroup = $this->orgGroup;
		if (!isset($orgGroup) || !$this->guildChannelStatus) {
			return;
		}

		if (is_iterable($message)) {
			async(function () use ($message, $disableRelay, $priority, $addDefaultColor): void {
				foreach ($message as $page) {
					$this->sendGuild($page, $disableRelay, $priority, $addDefaultColor);
				}
			})->await();
			return;
		}

		$pages = $this->aomlPages($message, renderColors: $this->guildChannelColors);
		$guildColor = '';
		if ($addDefaultColor) {
			$guildColor = $this->settingManager->getString('default_guild_color')??'';
		}

		$sender = async(function () use ($orgGroup, $guildColor, $pages, $priority): void {
			foreach ($pages as $page) {
				$this->sendPackage(
					package: new Package\Out\GroupMessage(
						groupId: $orgGroup->id,
						message: $guildColor.$page,
					),
					priority: $priority,
				);
			}
		});
		$event = new SendGuildEvent(
			channel: $this->config->general->orgName,
			message: $this->eventMessage($message),
			sender: $this->config->main->character,
			disableRelay: $disableRelay,
		);
		$this->eventManager->dispatch($event);

		if (!$disableRelay) {
			$rMessage = $this->markup->routableMessage($message);
			$rMessage->setCharacter(new Character($this->config->main->character, $this->char?->id));
			$abbr = $this->settingManager->getString('relay_guild_abbreviation');
			$rMessage->prependPath(new Source(
				Source::ORG,
				$this->config->general->orgName,
				($abbr === 'none') ? null : $abbr
			));
			EventLoop::queue($this->messageHub->handle(...), $rMessage);
		}
		$sender->await();
	}

	/**
	 * Send a raw tell message, not adding colours or anything
	 *
	 * @param int|string   $character Character name or UID to send a message to
	 * @param string       $message   The message to send directly as-is
	 * @param SendPriority $priority  The priority of the message
	 * @param null|string  $worker    Send via a specific worker, or `null` for the main one
	 *
	 * @return bool Success or not
	 */
	public function sendRawTell(
		int|string $character,
		string $message,
		SendPriority $priority=SendPriority::Medium,
		?string $worker=null
	): bool {
		if (is_string($character)) {
			$character = $this->getUid(Utils::normalizeCharacter($character));
			if (!isset($character)) {
				return false;
			}
		}
		$this->sendPackage(
			package: new Package\Out\Tell(
				charId: $character,
				message: $message,
			),
			worker: $worker,
			priority: $priority,
		);
		$charName = $this->getName($character, true);
		if (isset($charName)) {
			$event = new SendMsgEvent(
				channel: $charName,
				message: $message,
				sender: $this->config->main->character,
			);
			$this->eventManager->dispatch($event);
		}
		return true;
	}

	/**
	 * Send one or more messages to another player/bot
	 *
	 * @param string|Content|iterable<string|Content> $message       One or
	 *                                                               more messages
	 *                                                               to send
	 * @param string                                  $character     Name of the person to send the tell to
	 * @param SendPriority                            $priority      The priority of the message or medium if unset
	 * @param bool                                    $formatMessage If set, replace tags with their corresponding colors
	 */
	public function sendTell(
		string|Content|iterable $message,
		string $character,
		SendPriority $priority=SendPriority::Medium,
		bool $formatMessage=true
	): void {
		$numWorkers = count($this->config->worker);
		if (($numWorkers > 0) && $this->forceMassTells && $this->allowMassTells) {
			if (is_iterable($message)) {
				/**
				 * @psalm-suppress MixedArgumentTypeCoercion
				 *
				 * @var Collection<int,string|Content>
				 */
				$message = new Collection($message);
			}
			$this->sendMassTell(
				message: $message,
				character: $character,
				priority: $priority,
				formatMessage: $formatMessage
			);
			return;
		}
		// for when $text generates several pages
		if (is_iterable($message)) {
			async(function () use ($message, $character, $priority, $formatMessage): void {
				foreach ($message as $page) {
					$this->sendTell(
						message: $page,
						character: $character,
						priority: $priority,
						formatMessage: $formatMessage
					);
				}
			})->await();
			return;
		}

		$rMessage = $this->markup->routableMessage($message);
		$tellColor = '';
		$pages = $this->aomlPages($message, renderColors: $this->tellColors, formatMessage: $formatMessage);
		if ($formatMessage) {
			$tellColor = $this->settingManager->getString('default_tell_color')??'';
		}

		if (!BotRunner::getArguments()->testRun) {
			foreach ($pages as $page) {
				$this->logChat('Out. Msg.', $character, $page);
			}
		}
		$sender = [];
		$sender []= async(function () use ($character, $tellColor, $pages, $priority): void {
			foreach ($pages as $page) {
				$this->sendRawTell(
					character: $character,
					message: $tellColor.$page,
					priority: $priority,
				);
			}
		});
		$rMessage->setCharacter(new Character($this->config->main->character, $this->char?->id));
		$rMessage->prependPath(new Source(Source::TELL, $this->config->main->character));
		$sender []= async($this->messageHub->handle(...), $rMessage);
		await($sender);
	}

	/**
	 * Send a mass message to another player/bot via the worker bots
	 *
	 * @param string|Content|list<string|Content>|Collection<int,string|Content> $message
	 */
	public function sendMassTell(
		string|Content|array|Collection $message,
		string $character,
		SendPriority $priority=SendPriority::High,
		bool $formatMessage=true,
		null|int|string $worker=null
	): void {
		$numWorkers = count($this->config->worker);

		// If we're not using workers, or mass tells are disabled, this doesn't do anything
		if (($numWorkers === 0) || !$this->allowMassTells) {
			$this->sendTell($message, $character, $priority, $formatMessage);
			return;
		}
		if (!is_string($message) && !($message instanceof Content)) {
			async(function () use ($message, $character, $priority, $formatMessage, $worker): void {
				foreach ($message as $page) {
					$this->sendMassTell(
						message: $page,
						character: $character,
						priority: $priority,
						formatMessage: $formatMessage,
						worker: $worker,
					);
				}
			})->await();
			return;
		}
		$pages = $this->aomlPages($message, renderColors: $formatMessage, formatMessage: $formatMessage);
		$tellColor = '';
		if ($formatMessage) {
			$tellColor = $this->settingManager->getString('default_tell_color')??'';
		}
		async(function () use ($pages, $character, $priority, $tellColor, $worker, $numWorkers): void {
			$this->numSpamMsgsSent++;
			$sendToWorker = isset($worker) && $this->replyOnSameWorker;
			$sendByMsg = $this->pagingOnSameWorker && count($pages) > 1;
			if ($sendToWorker) {
				if (is_int($worker)) {
					$worker = $this->config->worker[$worker]->character;
				}
			} elseif ($sendByMsg) {
				$worker = random_int(0, $numWorkers -1);
				$worker = $this->config->worker[$worker]->character;
			}
			foreach ($pages as $page) {
				if (!is_string($worker) || (!$sendByMsg && !$sendToWorker)) {
					$worker = random_int(0, $numWorkers -1);
					$worker = $this->config->worker[$worker]->character;
				}
				if (!BotRunner::getArguments()->testRun) {
					$this->logChat('Out. Msg. via ' . $worker, $character, $page);
				}
				$this->sendRawTell(
					character: $character,
					message: $tellColor.$page,
					priority: $priority,
					worker: $worker,
				);
			}
		})->await();
	}

	/**
	 * Send one or more messages into a public channel
	 *
	 * @param string|Content|iterable<string|Content> $message  One or more
	 *                                                          messages to send
	 * @param string                                  $channel  Name of the channel to send the message to
	 * @param SendPriority                            $priority The priority of the message or medium if unset
	 */
	public function sendPublic(
		string|Content|iterable $message,
		string $channel,
		SendPriority $priority=SendPriority::Medium
	): void {
		$group = $this->getGroupByName($channel);
		if (!isset($group)) {
			$this->logger->warning("Trying to send to unknown group '{group}'", [
				'group' => $channel,
			]);
			return;
		}
		if (is_iterable($message)) {
			async(function () use ($message, $channel, $priority): void {
				foreach ($message as $page) {
					$this->sendPublic(message: $page, channel: $channel, priority: $priority);
				}
			})->await();
			return;
		}

		$pages = $this->aomlPages($message, renderColors: true);
		$guildColor = $this->settingManager->getString('default_guild_color')??'';

		$rMessage = $this->markup->routableMessage($message);
		$rMessage->setCharacter(new Character(
			$this->config->main->character,
			$this->char?->id
		));
		$rMessage->prependPath(new Source(Source::PUB, $channel));
		EventLoop::queue($this->messageHub->handle(...), $rMessage);
		async(function () use ($group, $guildColor, $pages, $priority): void {
			foreach ($pages as $page) {
				$this->sendPackage(
					package: new Package\Out\GroupMessage(
						groupId: $group->id,
						message: $guildColor.$page,
					),
					priority: $priority,
				);
			}
		})->await();
	}

	/** Process an incoming message packet that the bot receives */
	public function processPackage(WorkerPackage $package): void {
		try {
			$eventObj = new PackageEvent(packet: $package);
			$this->eventManager->dispatch($eventObj);

			// event handlers
			switch ($package->package::class) {
				case Package\In\GroupJoined::class:
					$this->processGroupJoined($package);
					break;
				case Package\In\PrivateChannelClientJoined::class:
					$this->processPrivateChannelJoin($package);
					break;
				case Package\In\PrivateChannelClientLeft::class:
					$this->processPrivateChannelLeave($package);
					break;
				case Package\In\PrivateChannelKicked::class:
				case Package\In\PrivateChannelLeft::class:
					$this->processPrivateChannelKick($package);
					break;
				case Package\In\BuddyState::class:
					$this->processBuddyUpdate($package);
					break;
				case Package\In\BuddyRemoved::class:
					$this->processBuddyRemoved($package);
					break;
				case Package\In\Tell::class:
					$this->processPrivateMessage($package);
					break;
				case Package\In\PrivateChannelMessage::class:
					$this->processPrivateChannelMessage($package);
					break;
				case Package\In\GroupMessage::class:
					$this->processPublicChannelMessage($package);
					break;
				case Package\In\PrivateChannelInvited::class:
					$this->processPrivateChannelInvite($package);
					break;
				case Package\In\Ping::class:
					$this->processPingReply($package);
					break;
				case Package\In\SystemMessage::class:
					$this->processSystemMessage($package);
					break;
			}
		} catch (StopExecutionException $e) {
			$this->logger->info('Execution stopped prematurely', ['exception' => $e]);
		}
	}

	/** React to joining a public channel */
	public function processGroupJoined(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\GroupJoined);
		$groupId = $package->package->groupId;
		$groupName = $package->package->groupName;
		$this->logger->info('Handling {packet}', ['packet' => $package->package]);
		if ($groupId->type !== GroupType::Org) {
			return;
		}
		// If we join our org channel, register everything
		$this->orgGroup = new Group(
			id: $groupId,
			name: $groupName,
			flags: $package->package->flags
		);
		$this->config->orgId = $groupId->number;
		if ($this->config->general->autoOrgName) {
			$lastOrgName = $this->settingManager->getString('last_org_name') ?? self::UNKNOWN_ORG;
			if ($lastOrgName === self::UNKNOWN_ORG) {
				if ($this->config->general->orgName !== '') {
					$lastOrgName = $this->config->general->orgName;
				}
			}
			if ($groupName === self::UNKNOWN_ORG) {
				$this->config->general->orgName = $lastOrgName;
			} else {
				$this->config->general->orgName = $groupName;
				$this->settingManager->save('last_org_name', $groupName);
			}
		}
		$oc = new OrgChannel();
		Registry::injectDependencies($oc);
		$this->messageHub
			->registerMessageReceiver($oc)
			->registerMessageEmitter($oc);
	}

	/** Handle a player joining a private group */
	public function processPrivateChannelJoin(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\PrivateChannelClientJoined);
		$this->logger->info('Received {packet}', ['packet' => $package->package]);
		$channel = $this->getName($package->package->channelId);
		if (!is_string($channel)) {
			$this->logger->info('Invalid channel ID for {packet}', [
				'packet' => $package->package,
			]);
			return;
		}
		$sender = $this->getName($package->package->charId);
		if (!is_string($sender)) {
			$this->logger->info('Invalid sender ID for {packet}', [
				'packet' => $package->package,
			]);
			return;
		}
		$this->updateLastOnline($package->package->charId, $sender, true);
		$this->logger->info('Handling {packet}', ['packet' => $package->package]);

		if ($this->isDefaultPrivateChannel($channel)) {
			$eventObj = new JoinMyPrivEvent(
				channel: $channel,
				sender: $sender,
			);

			$this->logChat('Priv Group', -1, "{$sender} joined the channel.");
			$audit = new Audit(
				actor: $sender,
				action: AuditAction::Join,
			);
			$this->accessManager->addAudit($audit);

			if ($this->banController->isOnBanlist($package->package->charId)) {
				$kick = new Package\Out\PrivateChannelKick(charId: $package->package->charId);
				$this->sendPackage($kick);
				$audit = new Audit(
					actor: $sender,
					action: AuditAction::Kick,
					value: 'banned',
				);
				$this->accessManager->addAudit($audit);
				return;
			}
			$this->chatlist[$sender] = true;
			$this->eventManager->dispatch($eventObj);
		} elseif ($this->char?->id === $package->package->charId) {
			$eventObj = new JoinPrivEvent(
				channel: $channel,
				sender: $sender,
			);

			$this->logger->notice('Joined the private channel {channel}.', [
				'channel' => $channel,
			]);
			$this->privateChats[$channel] = true;
			$pc = new PrivateChannel($channel);
			$this->messageHub
				->registerMessageEmitter($pc)
				->registerMessageReceiver($pc);
			$this->eventManager->dispatch($eventObj);
		}
	}

	/** Handle a player leaving a private group */
	public function processPrivateChannelLeave(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\PrivateChannelClientLeft);
		$this->logger->info('Received {package}', ['package' => $package]);
		$channel = $this->getName($package->package->channelId);
		if (!is_string($channel)) {
			$this->logger->info('Invalid channel ID for {package}', ['package' => $package->package]);
			return;
		}
		$sender = $this->getName($package->package->charId);
		if (!is_string($sender)) {
			$this->logger->info('Invalid sender ID for {package}', ['package' => $package->package]);
			return;
		}
		$this->updateLastOnline($package->package->charId, $sender, true);

		$this->logger->info('Handling {package}', ['package' => $package->package]);

		if ($this->isDefaultPrivateChannel($channel)) {
			$eventObj = new LeaveMyPrivEvent(
				channel: $channel,
				sender: $sender,
			);

			$this->logChat('Priv Group', -1, "{$sender} left the channel.");

			// Remove from chatlist array
			unset($this->chatlist[$sender]);

			$this->eventManager->dispatch($eventObj);
			$audit = new Audit(
				actor: $sender,
				action: AuditAction::Leave,
			);
			$this->accessManager->addAudit($audit);
		} elseif ($this->char?->id === $package->package->charId) {
			unset($this->privateChats[$channel]);
		} else {
			$eventObj = new OtherLeavePrivEvent(
				channel: $channel,
				sender: $sender,
			);
			$this->eventManager->dispatch($eventObj);
		}
	}

	/** Handle bot being kicked from private channel / leaving by itself */
	public function processPrivateChannelKick(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\PrivateChannelLeft
		|| $package->package instanceof Package\In\PrivateChannelKicked);
		$channel = $this->getName($package->package->channelId);
		if (!is_string($channel)) {
			$this->logger->info('Invalid channel ID for {package}', [
				'package' => $package->package,
			]);
			return;
		}

		$this->logger->info('Handling {package}', ['package' => $package->package]);
		$this->logger->notice('Left the private channel {channel}.', ['channel' => $channel]);

		$sender = $this->config->main->character;
		$eventObj = new LeavePrivEvent(
			channel: $channel,
			sender: $sender,
		);

		unset($this->privateChats[$channel]);
		$this->messageHub
			->unregisterMessageEmitter(Source::PRIV . "({$channel})")
			->unregisterMessageReceiver(Source::PRIV . "({$channel})");

		$this->eventManager->dispatch($eventObj);
	}

	public function isRealCharacter(int $userId): bool {
		return !($this->config->main->dimension === 7 && $userId >= 0xD0_00_00_00);
	}

	/** Log a player coming online into the database */
	public function updateLastOnline(int $userId, string $charName, bool $online=true): void {
		if ($online === false || $userId === $this->char?->id) {
			return;
		}
		if (!$this->isRealCharacter($userId)) {
			return;
		}
		$this->logger->info('Register user {name} (ID {id}) as online', [
			'name' => $charName,
			'id' => $userId,
		]);
		$this->db->upsert(new LastOnline(
			uid: $userId,
			name: $charName,
			dt: time(),
		));
	}

	/**
	 * Get the worker ID for a worker's character name
	 * The worker ID is 0 for the main bot, workers are 1+
	 *
	 * @param string $worker Character name of the worker
	 */
	public function getWorkerId(string $worker): int {
		$workerId = array_search($worker, array_column($this->config->worker, 'character'), true);
		if ($workerId === false) {
			$workerId = 0;
		}
		return $workerId + 1;
	}

	/** Handle logon/logoff events of friends */
	public function processBuddyUpdate(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\BuddyState);
		$userId = $package->package->charId;
		$sender = $this->getName($userId);
		if (!is_string($sender)) {
			$this->logger->info('Invalid user ID for {package}', [
				'package' => $package->package,
			]);
			return;
		}
		$this->updateLastOnline($userId, $sender, $package->package->online);

		$this->logger->info('Handling {package}', ['package' => $package->package]);

		$worker = $package->worker;

		// If this UID was added via the queue, then every UID before its
		// queue entry is an inactive or non-existing player
		$queuePos = array_search($userId, $this->buddyQueue, true);
		if (count($this->config->worker) === 0 && $queuePos !== false) {
			$remUid = array_shift($this->buddyQueue);
			while (isset($remUid) && $remUid !== $userId) {
				$this->logger->info('Removing non-existing UID {user_id} from buddylist', [
					'user_id' => $remUid,
				]);
				$this->buddylistManager->updateRemoved($remUid, $package->worker);
				$remUid = array_shift($this->buddyQueue);
			}
		}
		$inRebalance = $this->buddylistManager->isRebalancing($userId);
		$wasOnline = $this->buddylistManager->isOnline($sender);
		$this->buddylistManager->update($userId, $package->package->online, $worker);

		// Ignore Logon/Logoff from other bots or phantom logon/offs
		if ($inRebalance || $sender === '') {
			return;
		}

		if ($package->package->online) {
			$this->logger->info('{buddy} logged on', ['buddy' => $sender]);
			$eventObj = new LogonEvent(
				uid: $userId,
				sender: $sender,
				wasOnline: $wasOnline,
			);
		} else {
			$eventObj = new LogoffEvent(
				uid: $userId,
				sender: $sender,
				wasOnline: $wasOnline,
			);
			$this->logger->info('{buddy} logged off', ['buddy' => $sender]);
		}
		$this->eventManager->dispatch($eventObj);
	}

	/** Handle that a friend was removed from the friendlist */
	public function processBuddyRemoved(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\BuddyRemoved);

		$this->logger->info('Handling {package}', ['package' => $package->package]);

		$this->buddylistManager->updateRemoved($package->package->charId, $package->worker);
	}

	/** Handle an incoming tell */
	public function processPrivateMessage(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\Tell);
		$senderId = $package->package->charId;
		$message = $package->package->message;
		$sender = $this->getName($senderId);
		if (!is_string($sender)) {
			$this->logger->info('Invalid sender ID in {package}', [
				'package' => $package->package,
			]);
			return;
		}
		$this->updateLastOnline($senderId, $sender, true);

		$this->logger->info('Handling {package}', ['package' => $package->package]);

		// Removing tell color
		if (count($arr = Safe::pregMatch("/^<font color='#([0-9a-f]+)'>(.+)$/si", $message))) {
			$message = $arr[2];
		}
		// When we send commands via text->makeChatcmd(), the ' gets escaped
		// and we need to unescape it. But let's be sure by checking that
		// we haven't been passed some actual HTML
		if (!str_contains($message, '<')) {
			$message = str_replace('&#39;', "'", $message);
		}

		$workerId = $this->getWorkerId($package->worker);
		$eventObj = new RecvMsgEvent(
			sender: $sender,
			channel: 'tell',
			message: $message,
			worker: $package->worker,
		);

		$senderName = $sender;
		if ($package->package->extra === "\x00\x02\x01") {
			$senderName .= ' (GM)';
		}
		$this->logChat('Inc. Msg.', $senderName, $message);

		// AFK/bot check
		$quotedSender = preg_quote($sender, '|');
		if (Safe::pregMatches("|{$quotedSender} is AFK|si", $message)) {
			return;
		} elseif (Safe::pregMatches('|I am away from my keyboard right now|si', $message)) {
			return;
		} elseif (Safe::pregMatches('|Unknown command or access denied!|si', $message)) {
			return;
		} elseif (Safe::pregMatches('|Command not found, try|si', $message)) {
			return;
		} elseif (Safe::pregMatches("|Unknown command '|si", $message)) {
			return;
		} elseif (Safe::pregMatches('|Use .autoinvite to control your auto|si', $message)) {
			return;
		} elseif (Safe::pregMatches('|I am responding|si', $message)) {
			return;
		} elseif (Safe::pregMatches('|I only listen|si', $message)) {
			return;
		} elseif (Safe::pregMatches('|Error!|si', $message)) {
			return;
		} elseif (Safe::pregMatches('|Unknown command input|si', $message)) {
			return;
		} elseif (Safe::pregMatches("|/tell {$quotedSender} !help|i", $message)) {
			return;
		}

		$rMsg = new RoutableMessage($this->markup->importExternal($message));
		$rMsg->appendPath(new Source(Source::TELL, $sender));
		$rMsg->setCharacter(new Character($sender, $senderId, $this->config->main->dimension));
		if ($this->messageHub->handle($rMsg) !== RouteResult::Routed) {
			return;
		}

		if ($this->banController->isOnBanlist($senderId)) {
			return;
		}
		if ($this->eventManager->dispatch($eventObj)) {
			return;
		}

		$context = new CmdContext(
			charName: $sender,
			charId: $senderId,
			message: $message,
			source: Source::TELL . "({$sender})",
			sendto: new PrivateMessageCommandReply($this, $sender, $workerId),
			isDM: true,
		);
		try {
			$this->limitsController->checkTellExecuteAccess($sender, $message);
		} catch (UserException $e) {
			$context->reply($this->markup->error($e->markup));
			return;
		} catch (Throwable) {
			$context->reply(B::error('There was an error checking whether you are allowed to run commands.'));
			return;
		}
		$this->commandManager->checkAndHandleCmd($context);
	}

	/** Handle a message on a private channel */
	public function processPrivateChannelMessage(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\PrivateChannelMessage);
		$senderId = $package->package->charId;
		$channelId = $package->package->channelId;
		$channel = $this->getName($channelId);
		if (!is_string($channel)) {
			$this->logger->info('Invalid channel ID in {package}', [
				'package' => $package->package,
			]);
			return;
		}
		$sender = $this->getName($senderId);
		if (!is_string($sender)) {
			$this->logger->info('Invalid sender ID in {package}', [
				'package' => $package->package,
			]);
			return;
		}
		$this->updateLastOnline($senderId, $sender, true);

		$this->logger->info('Handling {package}', ['package' => $package->package]);
		$this->logChat($channel, $sender, $package->package->message);

		if ($sender === $this->config->main->character) {
			return;
		}
		if ($this->isDefaultPrivateChannel($channel)) {
			$eventObj = new MyPrivateChannelMsgEvent(
				sender: $sender,
				channel: $channel,
				message: $package->package->message,
				worker: $package->worker,
			);
		} else { // ext priv group message
			$eventObj = new PrivateChannelMsgEvent(
				sender: $sender,
				channel: $channel,
				message: $package->package->message,
				worker: $package->worker,
			);
		}
		if ($this->eventManager->dispatch($eventObj)) {
			return;
		}
		$rMessage = new RoutableMessage($this->markup->importExternal($package->package->message));
		$rMessage->setCharacter(new Character($sender, $senderId));
		$label = null;
		if (strlen($this->config->general->orgName)) {
			$label = 'Guest';
		}
		$rMessage->prependPath(new Source(Source::PRIV, $channel, $label));
		$this->messageHub->handle($rMessage);
		$context = new CmdContext(
			charName: $sender,
			charId: $senderId,
			message: $package->package->message,
			source: Source::PRIV . "({$channel})",
			sendto: new PrivateChannelCommandReply($this, $channel),
		);
		$this->commandManager->checkAndHandleCmd($context);
	}

	/** Handle a message on a public channel */
	public function processPublicChannelMessage(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\GroupMessage);

		$sender = null;
		$senderId = $package->package->charId;
		$channel = $this->getGroupById($package->package->groupId);
		if (!isset($channel)) {
			$this->logger->info('Invalid channel ID in {package}', [
				'package' => $package->package,
			]);
			return;
		}
		if (Util::isValidSender($senderId)) {
			$sender = $this->getName($senderId);
			if (isset($sender) && !$this->isRealCharacter($senderId)) {
				// Names relayed in by server-side modules (e.g. Discord) may contain
				// formatting and must never clash with real character names
				$sender = trim(strip_tags($sender)) . ' (External)';
			}
			if ($senderId !== 0 && !is_string($sender)) {
				$this->logger->info('Invalid sender ID in {package}', [
					'package' => $package,
				]);
				return;
			} elseif (isset($sender)) {
				$this->updateLastOnline($senderId, $sender, true);
			}
		}


		$this->logger->info('Handling {package}', ['package' => $package->package]);

		$isOrgMessage = $channel->id->type === GroupType::Org;

		// Route public messages not from the bot itself
		if (Util::isValidSender($senderId) && $sender !== $this->config->main->character) {
			if (!$isOrgMessage || $this->guildChannelStatus === true) {
				$rMessage = new RoutableMessage($this->markup->importExternal($package->package->message));
				if (isset($sender)) {
					$rMessage->setCharacter(new Character($sender, $senderId));
				}
				if ($isOrgMessage) {
					$abbr = $this->settingManager->getString('relay_guild_abbreviation');
					$rMessage->prependPath(new Source(
						Source::ORG,
						$channel->name,
						($abbr === 'none') ? null : $abbr
					));
				} else {
					$rMessage->prependPath(new Source(Source::PUB, $channel->name));
				}
				$this->messageHub->handle($rMessage);
			}
		}
		if (in_array($channel->name, $this->channelsToIgnore, true)) {
			return;
		}

		// don't log tower messages with rest of chat messages
		if ($channel->name !== 'All Towers' && $channel->name !== 'Tower Battle Outcome' && (!$isOrgMessage || $this->guildChannelStatus === true)) {
			$senderName = $sender;
			if (isset($senderName) && $package->package->extra === "\x02\x01") {
				$senderName .= ' (GM)';
			}
			$this->logChat($channel->name, $senderName ?? $senderId, $package->package->message);
		} else {
			$this->logger->info('[{channel}]: {message}', [
				'channel' => $channel->name,
				'message' => $package->package->message,
			]);
		}

		// ignore messages that are sent from the bot self
		if ($sender === $this->config->main->character) {
			return;
		}

		if ($channel->name === 'All Towers' || $channel->name === 'Tower Battle Outcome') {
			$eventObj = new TowersChannelMsgEvent(
				sender: $sender,
				channel: $channel->name,
				message: $package->package->message,
				worker: $package->worker,
			);

			$this->eventManager->dispatch($eventObj);
		} elseif ($channel->name === 'Org Msg') {
			$eventObj = new OrgMsgChannelMsgEvent(
				sender: $sender,
				channel: $channel->name,
				message: $package->package->message,
				worker: $package->worker,
			);

			$this->eventManager->dispatch($eventObj);
		} elseif ($isOrgMessage && $this->guildChannelStatus === true) {
			$eventObj = new GuildChannelMsgEvent(
				sender: $sender,
				channel: $channel->name,
				message: $package->package->message,
				worker: $package->worker,
			);

			if ($this->eventManager->dispatch($eventObj)) {
				return;
			}
			if (!isset($sender)) {
				return;
			}
			$context = new CmdContext(
				charName: $sender,
				charId: $senderId,
				source: Source::ORG,
				message: $package->package->message,
				sendto: new GuildChannelCommandReply($this),
			);
			$this->commandManager->checkAndHandleCmd($context);
		}
	}

	/** Handle an invite to a private channel */
	public function processPrivateChannelInvite(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\PrivateChannelInvited);
		$sender = $this->getName($package->package->channelId);
		if (!is_string($sender)) {
			$this->logger->info('Invalid channel ID in {package}', [
				'package' => $package->package,
			]);
			return;
		}

		$eventObj = new ExtJoinPrivRequest(
			sender: $sender,
			channel: $sender,
			worker: $package->worker,
		);

		$this->logger->info('Handling {package}', ['package' => $package->package]);

		$this->logChat('Priv Channel Invitation', -1, "{$sender} channel invited.");

		$this->eventManager->dispatch($eventObj);
	}

	/** If we're receiving an out of band ping reply, dispatch an event for it */
	public function processPingReply(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\Ping);
		if ($package->package->extra === static::PING_IDENTIFIER) {
			return;
		}
		$this->eventManager->dispatch(new PongEvent(worker: $package->worker));
	}

	/**
	 * Get the UID of a character
	 *
	 * @param string $name      The character name to look up
	 * @param bool   $cacheOnly Whether to only lookup cached values and not
	 *                          send AO packages to resolve the name to UID
	 */
	public function getUid(string $name, bool $cacheOnly=false): ?int {
		$name = Utils::normalizeCharacter($name);
		if (isset($this->nameToUid[$name])) {
			return $this->nameToUid[$name];
		}
		return $this->aoClient->lookupUid($name, $cacheOnly);
	}

	/**
	 * Get the character name for a UID
	 *
	 * @param int  $uid       The UID to lookup
	 * @param bool $cacheOnly Whether to only lookup cached values and not
	 *                        send AO packages to determine the character name
	 */
	public function getName(int $uid, bool $cacheOnly=false): ?string {
		if (isset($this->uidToName[$uid])) {
			return $this->uidToName[$uid];
		}
		if ($uid === 0) {
			return null;
		}
		if (!isset($this->aoClient)) {
			$this->logger->emergency('No AO-client set, aborting immediately.');
			exit(1);
		}
		return $this->aoClient->lookupCharacter($uid, $cacheOnly);
	}

	/** Send a ping packet to keep the connection open */
	public function sendPong(?string $worker=null): void {
		$this->sendPackage(
			package: new Package\Out\Pong(extra: self::PING_IDENTIFIER),
			worker: $worker,
		);
	}

	/**
	 * Parse all events a given class provides and register them
	 *
	 * @param string $class The name of the class to parse events from
	 *
	 * @phpstan-param class-string $class
	 */
	public function registerEvents(string $class): void {
		$reflection = new ReflectionClass($class);
		if ($reflection->isAbstract()) {
			return;
		}

		foreach ($reflection->getAttributes(NCA\Event::class, ReflectionAttribute::IS_INSTANCEOF) as $eventAttr) {
			$eventObj = $eventAttr->newInstance();
			$comment = $reflection->getDocComment();
			if (is_string($comment)) {
				$comment = Text::cleanDocComment($comment);
			} else {
				$comment = null;
			}
			$this->eventManager->addEventType($eventObj->mask, $class, $comment);
		}
	}

	/**
	 * Parse all setting handlers a given class provides and register them
	 *
	 * @param string $class The name of the class to parse setting handlers from
	 *
	 * @phpstan-param class-string $class
	 */
	public function registerSettingHandlers(string $class): void {
		if (!is_subclass_of($class, SettingHandler::class)) {
			return;
		}
		$reflection = new ReflectionClass($class);

		foreach ($reflection->getAttributes(NCA\SettingHandler::class) as $settingAttr) {
			$AttrObj = $settingAttr->newInstance();
			$this->settingManager->registerSettingHandler($AttrObj->name, $class);
		}
	}

	/**
	 * Register a module
	 *
	 * In order to later easily find a module, it registers here
	 * and other modules can get the instance by querying for $name
	 *
	 * @param string                  $name The name for this instance on the `Registry`
	 * @param ModuleInstanceInterface $obj  The instance to register
	 */
	public function registerInstance(string $name, ModuleInstanceInterface $obj): void {
		$moduleName = $obj->getModuleName();
		$this->logger->info("Registering instance name '{name}' for module '{moduleName}'", [
			'name' => $name,
			'moduleName' => $moduleName,
		]);

		// register settings annotated on the class
		$reflection = new ReflectionClass($obj);

		[$commands, $subcommands] = $this->parseInstanceCommands($moduleName, $obj);
		$this->parseInstanceSettings($moduleName, $obj);
		$this->parseInstancePreferences($obj);

		foreach ($reflection->getMethods() as $method) {
			if (count($method->getAttributes(NCA\Setup::class))) {
				$result = $method->invoke($obj);
				if ($result === false) {
					$this->logger->error("Failed to call setup handler for '{class}'", [
						'class' => $name,
					]);
				}
			}
			foreach ($method->getAttributes(NCA\HandlesCommand::class) as $command) {
				$command = $command->newInstance();
				$commandName = $command->command;
				$handlerName = "{$name}.{$method->name}:".$method->getStartLine();
				if (isset($commands[$commandName])) {
					$commands[$commandName]->handlers []= $handlerName;
				} elseif (isset($subcommands[$commandName])) {
					$subcommands[$commandName]->handlers []= $handlerName;
				} else {
					$this->logger->warning("Cannot handle command '{command}' as it is not defined with #[DefineCommand] in '{class}'.", [
						'command' => $commandName,
						'class' => $name,
					]);
				}
			}
			foreach ($method->getAttributes(NCA\HandlesEvent::class, ReflectionAttribute::IS_INSTANCEOF) as $eventAnnotation) {
				$event = $eventAnnotation->newInstance();
				$eventMask = $event->mask;
				$eventMask ??= $this->getEventMaskFromFunctionSignature($method);
				if (is_array($eventMask) && !count($eventMask)) {
					throw new Error(
						$method->getDeclaringClass()->getName() . '::' . $method->getName() . '() '.
						'needs to specify the event mask it subscribes to, because '.
						'the function signature does not allow to derive it'
					);
				}
				$comment = $method->getDocComment();
				if (!is_string($comment)) {
					$this->logger->warning(
						'{class}::{method}() has no event description',
						[
							'class' => $method->getDeclaringClass()->getName(),
							'method' => $method->getName(),
						]
					);
					continue;
				}
				$comment = Text::cleanDocComment($comment);
				foreach ((array)$eventMask as $eventName) {
					$this->eventManager->register(
						$moduleName,
						$eventName,
						$name . '.' . $method->name,
						$comment,
						$event->help,
						$event->defaultStatus
					);
				}
			}
			foreach ($method->getAttributes(NCA\SettingChangeHandler::class) as $changeAnnotation) {
				$change = $changeAnnotation->newInstance();

				/** @psalm-var \Closure(string,string,string) */
				$closure = $method->getClosure($obj);

				$this->settingManager->registerChangeListener($change->setting, $closure);
			}
		}

		foreach ($commands as $command => $definition) {
			if (count($definition->handlers) === 0) {
				$this->logger->error("No handlers defined for command '{command}' in module '{module}'.", [
					'command' => $command,
					'module' => $moduleName,
				]);
				continue;
			}
			$this->commandManager->register(
				$moduleName,
				implode(',', $definition->handlers),
				(string)$command,
				$definition->accessLevel,
				$definition->description,
				$definition->defaultStatus,
			);
		}

		foreach ($subcommands as $subcommand => $definition) {
			if (count($definition->handlers) === 0) {
				$this->logger->error("No handlers defined for subcommand '{subcommand}' in module '{module}'.", [
					'subcommand' => $subcommand,
					'module' => $moduleName,
				]);
				continue;
			}
			if (!isset($definition->parentCommand)) {
				continue;
			}
			$this->subcommandManager->register(
				$moduleName,
				implode(',', $definition->handlers),
				(string)$subcommand,
				$definition->accessLevel,
				$definition->parentCommand,
				$definition->description,
				$definition->defaultStatus,
			);
		}
	}

	/**
	 * Call the setup method for an object
	 *
	 * @param string $class The short class name, as used by `Registry`
	 * @param object $obj   The object where to call the setup function
	 */
	public function callSetupMethod(string $class, object $obj): void {
		$reflection = new ReflectionClass($obj);
		foreach ($reflection->getMethods() as $method) {
			if (!count($method->getAttributes(NCA\Setup::class))) {
				continue;
			}
			$result = $method->invoke($obj);
			if ($result === false) {
				$this->logger->error("Failed to call setup handler for '{class}'", [
					'class' => $class,
				]);
			}
		}
	}

	/** Get the amount of people allowed on our friendlist */
	public function getBuddyListSize(): int {
		return $this->buddyListSize;
	}

	/**
	 * Tells when the bot is logged on and all the start up events have finished
	 *
	 * @psalm-assert-if-true true $this->ready
	 */
	public function isReady(): bool {
		return $this->ready;
	}

	/** Get the UNIX timestamp the bot was started */
	public function getStarted(): int {
		return $this->started;
	}

	/** Check if a private channel is this bot's private channel */
	public function isDefaultPrivateChannel(string $channel): bool {
		return $channel === $this->char?->name;
	}

	/**
	 * Get how long the bot is up
	 *
	 * @return int Uptime in seconds
	 */
	public function getUptime(): int {
		return time() - $this->started;
	}

	/**
	 * Log a chat message, stripping potential HTML code from it
	 *
	 * @param string     $channel Either "Buddy" or an org or private-channel name
	 * @param string|int $sender  The name of the sender, or a number representing the channel
	 * @param string     $message The message to log
	 */
	public function logChat(string $channel, string|int $sender, string $message): void {
		if (!($this->logger instanceof LoggerWrapper)) {
			return;
		}
		$this->logger->logChat($channel, $sender, $message);
	}

	/** Error handler that can be used for `async()`-calls with `catch()` */
	public static function asyncErrorHandler(Throwable $e): void {
		$logger = new LoggerWrapper('Core/Nadybot');
		$logger->error('Async error: {error}', [
			'error' => $e->getMessage(),
			'exception' => $e,
		]);
	}

	/** Set whether the bot is usable */
	public function setReady(bool $ready=true): void {
		$this->ready = $ready;
	}

	/** Check if a character is in our private channel */
	public function inChatlist(string $character): bool {
		$character = Utils::normalizeCharacter($character);
		return isset($this->chatlist[$character]);
	}

	/**
	 * Check whether we are in a given private channel
	 *
	 * @param string $channel The name of the channel to check
	 */
	public function isInPrivateChannel(string $channel): bool {
		$channel = Utils::normalizeCharacter($channel);
		return isset($this->privateChats[$channel]);
	}

	/**
	 * Get a list of characters in our private channel
	 *
	 * @return array<string,true>
	 */
	public function getChatlist(): array {
		return $this->chatlist;
	}

	/** The message of the Send events as a string: BBML for documents and content */
	private function eventMessage(string|Content $message): string {
		return is_string($message) ? $message : $this->markup->bbml($message)[0];
	}

	/**
	 * Get the event masks a function can handle based on the function's signature
	 * Because the function parameter can be a union type, a single function can
	 * handle multiple event masks.
	 *
	 * @return list<string>
	 */
	private function getEventMaskFromFunctionSignature(\ReflectionMethod $method): array {
		$refParams = $method->getParameters();
		if (count($refParams) < 1) {
			return [];
		}
		$type = $refParams[0]->getType();
		if ($type === null) {
			return [];
		}

		$classes = [];
		if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
			$className = $type->getName();
			if (class_exists($className)) {
				$classes []= $className;
			}
		} elseif ($type instanceof ReflectionUnionType) {
			foreach ($type->getTypes() as $subType) {
				if ($subType instanceof ReflectionNamedType && !$subType->isBuiltin()) {
					$className = $subType->getName();
					if (class_exists($className)) {
						$classes []= $className;
					}
				}
			}
		}
		$result = [];
		foreach ($classes as $class) {
			$refClass = new ReflectionClass($class);
			$attrs = $refClass->getAttributes(NCA\Event::class, ReflectionAttribute::IS_INSTANCEOF);
			if (count($attrs)) {
				$event = $attrs[0]->newInstance();
				$result []= $event->mask;
			}
		}
		return $result;
	}

	/**
	 * Initialize an instance
	 *
	 * @param string $name     The name of the instance as registered in the `Registry`
	 * @param object $instance The instance to initialize
	 */
	private function initializeInstance(string $name, object $instance): void {
		if ($instance instanceof ModuleInstanceInterface && $instance->getModuleName() !== '') {
			$this->registerInstance($name, $instance);
		} else {
			$refClass = new ReflectionClass($instance);
			$fileName = $refClass->getFileName();
			if (is_string($fileName) && str_starts_with($fileName, __DIR__ . \DIRECTORY_SEPARATOR)) {
				$this->parseInstanceSettings('SYSTEM', $instance);
			}
			$this->callSetupMethod($name, $instance);
		}
		if (!$this->db->inTransaction()) {
			$this->db->beginTransaction();
		}
	}

	/** Internal function to kill a hanging init process */
	private function setupReaper(string $delayIdentifier): void {
		if ($this->db->inTransaction()) {
			$this->logger->warning('Open transaction detected!');
		}
		$this->logger->critical('Hanging jobs detected, exiting.');

		$this->logger->warning('Killing hanging jobs');
		foreach (EventLoop::getIdentifiers() as $identifier) {
			if (EventLoop::isEnabled($identifier) && EventLoop::isReferenced($identifier)) {
				$this->logger->error('Hanging: {id}={data}', [
					'id' => $identifier,
					'data' => EventLoop::getDriver()->__debugInfo()[$identifier]['type'],
				]);
				// EventLoop::cancel($identifier);
			}
		}
		exit(1);
	}

	private function shouldDropPackage(WorkerPackage $package): bool {
		if (!BotRunner::getArguments()->testRun) {
			return false;
		}
		if ($package->package instanceof Package\In\GroupMessage) {
			return true;
		}
		if ($package->package instanceof Package\In\PrivateChannelMessage) {
			return true;
		}

		if ($package->package instanceof Package\In\BuddyState) {
			$buddy = $this->buddylistManager->getBuddyForUID($package->package->charId);
			return !(!isset($buddy) || !$buddy->known);
		}
		return $package->package instanceof Package\In\Tell;
	}

	/** Read and parse all the packages of all clients in a loop */
	private function aoPackageLoop(): void {
		foreach ($this->aoClient->getPackages() as $package) {
			// $this->logger->notice('Read {package}', ['package' => $package]);
			if ($this->shouldDropPackage($package)) {
				continue;
			}
			$this->processPackage($package);
		}
		$this->logger->error('Connection closed, shutting down.');
		$this->shutdownBot();
	}

	/** Stop the event loop, which will lead to the bot shutting down */
	private function shutdownBot(): void {
		$this->shuttingDown = true;
		foreach (EventLoop::getIdentifiers() as $identifier) {
			try {
				EventLoop::disable($identifier);
			} catch (Throwable) {
			}
		}
	}

	/** The error handler of the event loop */
	private function errorHandler(Throwable $e): void {
		if ($e instanceof StopExecutionException) {
			return;
		}
		$this->logger->error('{error}', [
			'error' => $e->getMessage(),
			'exception' => $e,
		]);
	}

	/** Handle ctrl+c */
	private function signalHandler(): void {
		$this->logger->notice('Shutdown requested.');
		$this->shutdownBot();
	}

	/** Check all workers if we need to keep the connection alive with pings and send them */
	private function sendPings(): void {
		$packageTimes = $this->aoClient->getLastPackageReceived();
		$pongTimes = $this->aoClient->getLastPongSent();
		foreach ($packageTimes as $worker => $time) {
			if (microtime(true) - $time < 60) {
				continue;
			}
			if (microtime(true) - ($pongTimes[$worker]??0) < 60) {
				continue;
			}
			$this->logger->info('Sending pong on {worker}', ['worker' => $worker]);
			$this->sendPong($worker);
		}
	}

	/** Callback for when all workers are ready */
	private function onReady(): void {
		$this->ready = true;
		$this->eventManager->executeConnectEvents();
		if (!BotRunner::getArguments()->testRun) {
			return;
		}
		$this->logger->notice('Entering testing mode.');
		if (!Testing::canRun()) {
			Util::die("Testing mode selected, but missing requirements!\n");
		}
		$testing = new Testing();
		Registry::injectDependencies($testing);
		$testing->run();
	}

	/** Process a system message */
	private function processSystemMessage(WorkerPackage $package): void {
		assert($package->package instanceof Package\In\SystemMessage, 'Can only process SystemMessages');
		$infoGradeMsgs = [
			158_601_204 => true, // XXX is offline
			 54_583_877 => true, // Could not send message to offline player
			170_904_871 => true, // Sending messages too fast
		];
		if (isset($infoGradeMsgs[$package->package->messageId])) {
			$this->logger->info('Chat notice: {message}', [
				'message' => $package->package->message,
			]);
			return;
		}
		$this->logger->notice('Chat notice: {message}', [
			'message' => $package->package->message,
			'message_id' => $package->package->messageId,
		]);
	}

	/**
	 * Parse all defined commands and sub-command of the class and return them
	 *
	 * @return list<array<string|int,CmdDef>> An array with 2 elements:
	 *                                        * 0: associative array with command name and command definition
	 *                                        * 1: associative array with sub-command name and sub-command definition
	 *
	 * @psalm-return array{array<array-key,CmdDef>,array<array-key,CmdDef>}
	 */
	private function parseInstanceCommands(string $moduleName, ModuleInstanceInterface $obj): array {
		/**
		 * register commands, subcommands, and events annotated on the class
		 *
		 * @var array<string,CmdDef>
		 */
		$commands = [];

		/** @var array<string,CmdDef> */
		$subcommands = [];
		$reflection = new ReflectionClass($obj);
		foreach ($reflection->getAttributes(NCA\DefineCommand::class) as $attribute) {
			$attribute = $attribute->newInstance();
			$command = $attribute->command;
			$definition = new CmdDef(
				defaultStatus: $attribute->defaultStatus,
				accessLevel: $attribute->accessLevel??AccessLevel::Mod,
				description: $attribute->description,
				help: $attribute->help,
			);
			$cmdParts  = explode(' ', $command . ' ', 2);
			if (count($cmdParts) !== 2) {
				continue;
			}
			[$parentCommand, $subCommand] = $cmdParts;
			if ($subCommand !== '') {
				$definition->parentCommand = $parentCommand;
				$subcommands[$command] = $definition;
			} else {
				$commands[$command] = $definition;
			}
			// register command alias if defined
			if (isset($attribute->alias)) {
				foreach ((array)$attribute->alias as $alias) {
					$this->commandAlias->register($moduleName, $command, $alias);
				}
			}
		}
		return [$commands, $subcommands];
	}

	/**
	 * Parse all the settings that a given instance defines and register them
	 *
	 * @param string $moduleName Name of the module
	 * @param object $obj        The object to parse
	 *
	 * @throws Exception in case of an error
	 */
	private function parseInstanceSettings(string $moduleName, object $obj): void {
		$reflection = new ReflectionClass($obj);
		foreach ($reflection->getProperties() as $property) {
			$attrs = $property->getAttributes(NCA\DefineSetting::class, ReflectionAttribute::IS_INSTANCEOF);
			if (!count($attrs)) {
				continue;
			}

			$attribute = $attrs[0]->newInstance();
			$attribute->name ??= Text::toSnakeCase($property->getName());

			$type = $property->getType();
			if ($type === null) {
				throw new Exception(
					'Cannot bind untyped property '.
					$property->getDeclaringClass()->getName() . '::$' . $property->getName().
					" to {$attribute->name}."
				);
			}
			if (!($type instanceof ReflectionNamedType)) {
				throw new Exception(
					'Invalid data type of '.
					$property->getDeclaringClass()->getName() . '::$' . $property->getName().
					" for {$attribute->name} setting."
				);
			}
			if (!$property->isInitialized($obj)) {
				throw new Exception(
					"Trying to bind setting {$attribute->name} to uninitialized ".
					'variable ' . $property->getDeclaringClass()->getName().
					'::$' . $property->getName()
				);
			}
			$defaultValue = $property->getValue($obj);
			if ($defaultValue instanceof BackedEnum) {
				$defaultValue = $defaultValue->value;
			}
			$attribute->defaultValue = $defaultValue;
			$comment = $property->getDocComment();
			if ($comment === false) {
				throw new Exception("Missing description for setting {$attribute->name}");
			}
			$description = Text::cleanDocComment($comment);
			$settingValue = $attribute->getValue();
			if (is_array($settingValue)) {
				/** @var string[] $settingValue */
				$newValue = implode('|', $settingValue);
				$settingValue = $newValue;
			}
			$this->settingManager->add(
				module: $moduleName,
				name: $attribute->name,
				description: $description,
				mode: $attribute->mode,
				type: $attribute->type,
				value: $settingValue,
				options: $attribute->options,
				accessLevel: $attribute->accessLevel,
				help: $attribute->help,
				confidential: $attribute->confidential,
			);
			$this->updateTypedProperty($obj, $property, $this->settingManager->getValue($attribute->name));
			$this->eventManager->subscribe(
				"setting({$attribute->name})",
				function (SettingEvent $e) use ($obj, $property): void {
					$this->updateTypedProperty($obj, $property, $e->newValue->value);
				}
			);
		}
	}

	/**
	 * Register the preferences that a given instance defines
	 *
	 * On the class, a preference has no default. On a property, the property
	 * must be a setting, and the setting is the preference's default.
	 *
	 * @throws Exception if a preference is on a property that is no setting
	 */
	private function parseInstancePreferences(object $obj): void {
		$reflection = new ReflectionClass($obj);
		foreach ($reflection->getAttributes(NCA\Preference::class) as $attr) {
			$preference = $attr->newInstance();
			$this->preferences->register(new PreferenceDefinition(
				name: $preference->name,
				perCharacter: $preference->perCharacter,
			));
		}
		foreach ($reflection->getProperties() as $property) {
			$attrs = $property->getAttributes(NCA\Preference::class);
			if (!count($attrs)) {
				continue;
			}
			$settings = $property->getAttributes(NCA\DefineSetting::class, ReflectionAttribute::IS_INSTANCEOF);
			if (!count($settings)) {
				throw new Exception(
					'The preference on ' . $property->getDeclaringClass()->getName().
					'::$' . $property->getName() . ' needs a setting as its default.'
				);
			}
			$setting = $settings[0]->newInstance();
			foreach ($attrs as $attr) {
				$preference = $attr->newInstance();
				$this->preferences->register(new PreferenceDefinition(
					name: $preference->name,
					perCharacter: $preference->perCharacter,
					setting: $setting->name ?? Text::toSnakeCase($property->getName()),
				));
			}
		}
	}

	/** Update the property bound to a setting to $value */
	private function updateTypedProperty(object $obj, ReflectionProperty $property, ?string $value): void {
		$type = $property->getType();
		if ($type === null || !($type instanceof ReflectionNamedType)) {
			return;
		}
		if ($value === null) {
			if ($type->allowsNull()) {
				$property->setValue($obj, null);
			}
			return;
		}

		$typeName = $type->getName();
		if (!$type->isBuiltin() && is_a($typeName, BackedEnum::class, true)) {
			if (is_int($typeName::cases()[0]->value)) {
				$property->setValue($obj, $typeName::from((int)$value));
			} else {
				$property->setValue($obj, $typeName::from($value));
			}
			return;
		}
		switch ($typeName) {
			case 'int':
				$property->setValue($obj, (int)$value);
				return;
			case 'float':
				$property->setValue($obj, (float)$value);
				return;
			case 'bool':
				$property->setValue($obj, (bool)$value);
				return;
			case 'string':
				$property->setValue($obj, $value);
				return;
			case 'array':
				$attrs = $property->getAttributes(NCA\Setting\ArraySetting::class, ReflectionAttribute::IS_INSTANCEOF);
				foreach ($attrs as $attr) {
					$attrObj = $attr->newInstance();
					$property->setValue($obj, $attrObj->toArray($value));
				}
				return;
			default:
				throw new Exception(
					'Invalid type ' . $type->getName() . ' for '.
					$property->getDeclaringClass()->getName() . '::$' . $property->getName().
					' - cannot be bound to setting.'
				);
		}
	}
}
