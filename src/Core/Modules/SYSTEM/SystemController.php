<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

use function Safe\{ini_get, unpack};
use Amp\Http\Server\{Request, Response};

use AO\Markup\Build as B;
use Nadybot\Core\{
	AccessManager,
	AdminManager,
	Attributes as NCA,
	Attributes\Http,
	BotRunner,
	BuddylistManager,
	CmdContext,
	CommandAlias,
	CommandManager,
	Config\BotConfig,
	DB,
	DBSchema\Player,
	DBSchema\Setting,
	EventManager,
	Events\ConnectEvent,
	Events\Event,
	Filesystem,
	HelpManager,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\BAN\BanController,
	Modules\DISCORD\DiscordController,
	MyOrg,
	Nadybot,
	ParamClass\PCharacter,
	PrivateMessageCommandReply,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	SettingManager,
	SubcommandManager,
	Types\AccessLevel,
	Types\Dimension,
	Types\MessageEmitter,
	Types\SettingMode,
	Types\Status,
	Util,
};
use Nadybot\Core\Attributes\Hydrator\Confidential;
use Nadybot\Core\ParamClass\PCommandLine;
use Nadybot\Modules\WEBSERVER_MODULE\ApiResponse;
use Nadylib\IMEX\{JSON, TOML};
use Psr\Log\LoggerInterface;
use ReflectionException;
use ReflectionObject;
use Revolt\EventLoop;

/**
 * @author Sebuda (RK2)
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'checkaccess',
		accessLevel: AccessLevel::All,
		description: 'Check effective access level of a character',
	),
	NCA\DefineCommand(
		command: 'clearqueue',
		accessLevel: AccessLevel::Mod,
		description: 'Clear outgoing chatqueue from all pending messages',
	),
	NCA\DefineCommand(
		command: 'macro',
		accessLevel: AccessLevel::Guest,
		description: 'Execute multiple commands at once',
	),
	NCA\DefineCommand(
		command: 'showcommand',
		accessLevel: AccessLevel::Mod,
		description: 'Execute a command and have output sent to another player',
	),
	NCA\DefineCommand(
		command: 'system',
		accessLevel: AccessLevel::Mod,
		description: 'Show detailed information about the bot',
	),
	NCA\DefineCommand(
		command: 'restart',
		accessLevel: AccessLevel::Admin,
		description: 'Restart the bot',
		defaultStatus: Status::Enabled
	),
	NCA\DefineCommand(
		command: 'shutdown',
		accessLevel: AccessLevel::Admin,
		description: 'Shutdown the bot',
		defaultStatus: Status::Enabled
	),
	NCA\DefineCommand(
		command: 'showconfig',
		accessLevel: AccessLevel::Admin,
		description: 'Show a cleaned up version of your current config file',
		defaultStatus: Status::Enabled
	),
	NCA\DefineCommand(
		command: 'upgradeconfig',
		accessLevel: AccessLevel::Superadmin,
		description: 'Show a version of your current config file upgraded to latest standards',
		defaultStatus: Status::Enabled
	),
]
class SystemController extends ModuleInstance implements MessageEmitter {
	/** Default command prefix symbol */
	#[NCA\Setting\Text(options: ['!', '#', '*', '@', '$', '+', '-'])]
	public string $symbol = '!';

	/** Max chars for a window */
	#[NCA\Setting\Number(
		options: [4_500, 6_000, 7_500, 9_000, 10_500, 12_000, 16_000],
		help: 'max_blob_size.aoxml',
		dimensionDefaults: [Dimension::LostEden->value => 16_000],
	)]
	public int $maxBlobSize = 7_500;

	/** Add header-ranges to multi-page replies */
	#[NCA\Setting\Boolean]
	public bool $addHeaderRanges = false;

	/** How to import Nadybot's own BBML and the BBML of other Nadybots */
	#[NCA\Setting\Options(options: ['keep the look in the game' => 'exact', 'prefer structure even if the look changes slightly' => 'structured'])]
	public string $markupBbmlFidelity = 'exact';

	/** Detect tables and lists when importing BBML */
	#[NCA\Setting\Boolean]
	public bool $markupDetectStructure = true;

	/** Database version */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $version = '0';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private AdminManager $adminManager;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BanController $banController;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DiscordController $discordController;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private SubcommandManager $subcommandManager;

	#[NCA\Inject]
	private HelpManager $helpManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Setup]
	public function setup(): void {
		$this->helpManager->register($this->moduleName, 'budatime', 'budatime.aoxml', AccessLevel::All, 'Format for budatime');

		$this->settingManager->save('version', BotRunner::getVersion());

		$this->messageHub->registerMessageEmitter($this);
	}

	/** Warn if the buddylist is full */
	#[NCA\Timer(interval: '1h', defaultStatus: Status::Enabled)]
	public function checkBuddylistFull(): void {
		$numBuddies = $this->buddylistManager->getUsedBuddySlots();
		$maxBuddies = $this->chatBot->getBuddyListSize();
		if ($numBuddies < $maxBuddies) {
			return;
		}
		$msg = new RoutableMessage(
			B::format(
				"The bot's buddylist is full ({used}/{max}). ".
				'You need to setup AOChatProxy ({url}) to support more than 1000 buddies.',
				used: $numBuddies,
				max: $maxBuddies,
				url: B::url('https://github.com/Nadybot/aochatproxy'),
			)
		);
		$msg->appendPath(new Source(Source::SYSTEM, 'status'));
		$this->messageHub->handle($msg);
	}

	public function getChannelName(): string {
		return Source::SYSTEM . '(status)';
	}

	/** Restart the bot */
	#[NCA\HandlesCommand('restart')]
	#[NCA\Help\Group('restart')]
	#[NCA\Untestable]
	public function restartCommand(CmdContext $context): void {
		$msg = B::format('Bot is restarting.');
		$this->chatBot->sendTell($msg, $context->char->name);
		$rMsg = new RoutableMessage($msg);
		$rMsg->appendPath(new Source(Source::SYSTEM, 'status'));
		$this->messageHub->handle($rMsg);

		$this->chatBot->restart();
	}

	/** Shutdown the bot. Configured properly, it won't start again */
	#[NCA\HandlesCommand('shutdown')]
	#[NCA\Help\Group('restart')]
	#[NCA\Untestable]
	public function shutdownCommand(CmdContext $context): void {
		$msg = B::format('The Bot is shutting down.');
		$this->chatBot->sendTell($msg, $context->char->name);
		$rMsg = new RoutableMessage($msg);
		$rMsg->appendPath(new Source(Source::SYSTEM, 'status'));
		$this->messageHub->handle($rMsg);

		$this->chatBot->shutdown();
	}

	public function getSystemInfo(): SystemInformation {
		$fsObj = $this->fs->getFilesystem();
		$fs = new ReflectionObject($fsObj);
		try {
			$driverProp = $fs->getProperty('driver');

			/** @var object */
			$fsClass = $driverProp->getValue($fsObj);
		} catch (ReflectionException) {
			$fsClass = 'Unknown';
		}

		$basicInfo = new BasicSystemInformation(
			bot_name: $this->config->main->character,
			workers: array_column($this->config->worker, 'character'),
			bot_version: BotRunner::getVersion(),
			db_type: $this->db->getType(),
			org: strlen($this->config->general->orgName) ? $this->config->general->orgName : null,
			org_id: $this->config->orgId,
			php_version: \PHP_VERSION,
			os: php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
			event_loop: class_basename(EventLoop::getDriver()),
			fs: class_basename($fsClass),
			superadmins: $this->config->general->superAdmins,
			endianness: (unpack('L', '1234') === unpack('V', '1234')) ? Endianness::LittleEndian : Endianness::BigEndian,
			web_symbol: $this->commandManager->getPermsetMapForSource(Source::WEB)?->symbol,
			colors: $this->markup->webColors(),
			links: LinkTemplates::fromSettings($this->discordController->itemWebsite, $this->markup->iconWebsite),
		);
		$memoryLimit = ini_get('memory_limit');
		if (count($matches = Safe::pregMatch('/^(\d+)([kmg])$/i', $memoryLimit)) === 3) {
			if (strtolower($matches[2]) === 'm') {
				$memoryLimit = (int)$matches[1] * 1_024 * 1_024;
			} elseif (strtolower($matches[2]) === 'k') {
				$memoryLimit = (int)$matches[1] * 1_024;
			} elseif (strtolower($matches[2]) === 'g') {
				$memoryLimit = (int)$matches[1] * 1_024 * 1_024 * 1_024;
			} else {
				$memoryLimit = (int)$matches[1];
			}
		}

		$memoryInfo = new MemoryInformation(
			current_usage: memory_get_usage(),
			current_usage_real: memory_get_usage(true),
			peak_usage: memory_get_peak_usage(),
			peak_usage_real: memory_get_peak_usage(true),
			available: (int)$memoryLimit,
		);

		$miscInfo = new MiscSystemInformation(
			uptime: time() - $this->chatBot->getStarted(),
			using_chat_proxy: $this->config->proxy?->enabled === true,
		);

		$configStats = new ConfigStatistics();
		$configStats->active_aliases = $numAliases = $this->commandAlias->getEnabledAliases()->count();
		$configStats->active_events = $this->eventManager->getNumEvents();
		foreach ($this->commandManager->commands as $channel => $commands) {
			$configStats->active_commands []= new ChannelCommandStats(
				name: $channel,
				active_commands: count($commands) - $numAliases,
			);
		}
		$configStats->active_subcommands = count($this->subcommandManager->subcommands);
		$configStats->active_help_commands = iterator_count($this->helpManager->getAllHelpTopics(null));

		$systemStats = new SystemStats(
			charinfo_cache_size: $this->db->table(Player::getTable())->count(),
			buddy_list_size: $this->buddylistManager->countConfirmedBuddies(),
			max_buddy_list_size: $this->chatBot->getBuddyListSize(),
			priv_channel_size: count($this->chatBot->getChatlist()),
			org_size: count($this->myOrg->getMembers()),
			chatqueue_length: 0,
		);

		$channels = [];
		foreach ($this->chatBot->getGroups() as $name => $group) {
			$channels []= new ChannelInfo(
				class: $group->id->type->value,
				id: $group->id->number,
				name: $group->name,
			);
		}

		return new SystemInformation(
			basic: $basicInfo,
			memory: $memoryInfo,
			misc: $miscInfo,
			config: $configStats,
			stats: $systemStats,
			channels: $channels,
		);
	}

	/** Get an overview of the bot system */
	#[NCA\HandlesCommand('system')]
	public function systemCommand(CmdContext $context): void {
		$info = $this->getSystemInfo();

		$basic = B::dl()->addField('Name', $info->basic->bot_name);
		if (count($info->basic->workers)) {
			$basic->addField('Workers', B::join($info->basic->workers, ', ', ' and '));
		}
		$basic->addField(
			'SuperAdmin',
			count($info->basic->superadmins)
				? B::join($info->basic->superadmins, ', ', ' and ')
				: 'none'
		);
		if (isset($info->basic->org)) {
			$basic->addField('Guild', B::text(
				"'{$info->basic->org}'",
				isset($info->basic->org_id) ? " ({$info->basic->org_id})" : ' is set, but not a member',
			));
		} else {
			$basic->addField('Guild', 'none');
		}
		$basic
			->addField('Nadybot', $info->basic->bot_version)
			->addField('PHP', $info->basic->php_version)
			->addField('Event loop', "Amp {$info->basic->event_loop} using {$info->basic->fs} filesystem")
			->addField('OS', $info->basic->os)
			->addField('Endianness', $info->basic->endianness->value)
			->addField('Database', $info->basic->db_type->name);

		$memory = B::dl()
			->addField('Available Memory for PHP', Util::bytesConvert($info->memory->available))
			->addField('Current Memory Usage', Util::bytesConvert($info->memory->current_usage))
			->addField('Current Memory Usage (Real)', Util::bytesConvert($info->memory->current_usage_real))
			->addField('Peak Memory Usage', Util::bytesConvert($info->memory->peak_usage))
			->addField('Peak Memory Usage (Real)', Util::bytesConvert($info->memory->peak_usage_real));

		$misc = B::dl()
			->addField('Using Chat Proxy', $info->misc->using_chat_proxy ? 'enabled' : 'disabled')
			->addField('Bot Uptime', Util::unixtimeToReadable($info->misc->uptime));

		$configStats = B::dl();
		foreach ($info->config->active_commands as $cmdChannelStats) {
			$configStats->addField(
				"Active {$cmdChannelStats->name} commands",
				$cmdChannelStats->active_commands
			);
		}
		$configStats
			->addField('Active subcommands', $info->config->active_subcommands)
			->addField('Active command aliases', $info->config->active_aliases)
			->addField('Active events', $info->config->active_events)
			->addField('Active help commands', $info->config->active_help_commands);

		$stats = B::dl()
			->addField('Characters on the buddy list', $info->stats->buddy_list_size)
			->addField('Maximum buddy list size', $info->stats->max_buddy_list_size)
			->addField('Characters in the private channel', $info->stats->priv_channel_size)
			->addField('Guild members', $info->stats->org_size)
			->addField('Character infos in cache', $info->stats->charinfo_cache_size)
			->addField('Messages in the chat queue', $info->stats->chatqueue_length);

		usort($info->channels, static function (ChannelInfo $c1, ChannelInfo $c2): int {
			if ($c1->class === $c2->class) {
				return $c1->id <=> $c2->id;
			}
			return $c1->class <=> $c2->class;
		});
		$channels = B::ul();
		foreach ($info->channels as $channel) {
			$channels->addItem(B::strong($channel->name), " ({$channel->class}:{$channel->id})");
		}

		$context->reply(
			B::window('System Info')
				->add(
					B::section('Basic Info')->add($basic),
					B::section('Memory')->add($memory),
					B::section('Misc')->add($misc),
					B::section('Configuration')->add($configStats),
					B::section('Stats')->add($stats),
					B::section('Public Channels')->add($channels),
				)
				->asDocument()
		);
	}

	/** Show which access level you currently have */
	#[NCA\HandlesCommand('checkaccess')]
	public function checkaccessSelfCommand(CmdContext $context): void {
		$accessLevel = $this->accessManager->getAccessLevelForCharacter($context->char->name);

		$msg = B::format(
			'Access level for <strong>{name}</strong> ({id}) is <strong>{level}</strong>.',
			name: $context->char->name,
			id: (isset($context->char->id) ? "ID {$context->char->id}" : 'No ID'),
			level: $accessLevel->displayName()
		);
		if (isset($context->char->id)) {
			if ($this->banController->isOnBanlist($context->char->id)) {
				if ($this->banController->isBanned($context->char->id)) {
					$msg = B::text($msg, ' You are ', B::red('banned'), ' on this bot.');
				} else {
					$msg = B::text($msg, ' Your org is ', B::red('banned'), ' on this bot.');
				}
			}
		}
		$context->reply($msg);
	}

	/** Show which access level &lt;character&gt; currently has */
	#[NCA\HandlesCommand('checkaccess')]
	public function checkaccessOtherCommand(CmdContext $context, PCharacter $character): void {
		$uid = $this->chatBot->getUid($character());
		if (!isset($uid)) {
			$context->reply(B::formatError(
				'Character <kbd>{name}</kbd> does not exist.',
				name: (string)$character
			));
			return;
		}
		$accessLevel = $this->accessManager->getAccessLevelForCharacter($character());
		$msg = B::format(
			'Access level for <strong>{name}</strong> (ID {uid}) is <strong>{level}</strong>.',
			name: (string)$character,
			uid: $uid,
			level: $accessLevel->displayName()
		);
		if ($this->banController->isOnBanlist($uid)) {
			if ($this->banController->isBanned($uid)) {
				$msg = B::text($msg, " {$character} is ", B::red('banned'), ' on this bot.');
			} else {
				$msg = B::text($msg, " {$character}'s org is ", B::red('banned'), ' on this bot.');
			}
		}
		$context->reply($msg);
	}

	/** Clears the outgoing chat queue from all pending messages */
	#[NCA\HandlesCommand('clearqueue')]
	#[NCA\Untestable]
	public function clearqueueCommand(CmdContext $context): void {
		/*
		if (!isset($this->chatBot->chatqueue)) {
			$context->reply(B::text("There is currently no Chat queue set up."));
			return;
		}
		$numDeleted = $this->chatBot->chatqueue->clear();

		$context->reply(B::formatSuccess('Chat queue has been cleared of <strong>{count}</strong> messages.', count: $numDeleted));
		*/
		$context->reply(B::formatError('This command is currently unsupported'));
	}

	/** Execute multiple commands at once, separated by pipes. */
	#[NCA\HandlesCommand('macro')]
	#[NCA\Help\Example(
		command: "macro cmd That's all!|raid stop|kickall"
	)]
	#[NCA\Help\Epilogue('This command works especially well with aliases')]
	public function macroCommand(CmdContext $context, PCommandLine $command): void {
		$commands = explode('|', $command());
		foreach ($commands as $commandString) {
			$context->message = $commandString;
			$this->commandManager->syncProcessCmd($context);
		}
	}

	/** This event handler is called every hour to keep MySQL connection active */
	#[NCA\Timer(interval: '1hr', defaultStatus: Status::Enabled)]
	public function refreshMySQLConnectionEvent(Event $eventObj): void {
		// if the bot doesn't query the MySQL database for 8 hours the db connection is closed
		$this->logger->info('Pinging database');
		$this->db->table(Setting::getTable())
			->firstObj(Setting::class);
	}

	/** Notify private channel, guild channel, and admins that bot is online */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function onConnectEvent(ConnectEvent $eventObj): void {
		// send Admin(s) a tell that the bot is online
		foreach ($this->adminManager->getAdmins() as $name => $adminLevel) {
			if ($adminLevel === 4 && $this->buddylistManager->isOnline($name) === true) {
				$this->chatBot->sendTell(
					B::format('<myname/> is now <on>online</on>.'),
					$name
				);
			}
		}

		// send a message to guild channel
		$rMsg = new RoutableMessage(
			B::format(
				'Nadybot <strong>{version}</strong> is now <on>online</on>.',
				version: BotRunner::getVersion(),
			)
		);
		$rMsg->appendPath(new Source(Source::SYSTEM, 'status'));
		EventLoop::queue($this->messageHub->handle(...), $rMsg);
	}

	/** Show the output of &lt;cmd&gt; to &lt;name&gt; */
	#[NCA\HandlesCommand('showcommand')]
	#[NCA\Help\Example(
		command: 'showcommand Tyrence online',
		description: 'Show the online list to Tyrence'
	)]
	public function showCommandCommand(CmdContext $context, PCharacter $name, PCommandLine $cmd): void {
		$name = $name();
		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name));
			return;
		}

		$showSendto = new PrivateMessageCommandReply($this->chatBot, $name);
		$newContext = new CmdContext(
			charName: $context->char->name,
			charId: $context->char->id,
			sendto: $showSendto,
			message: $cmd(),
			source: $context->source,
			permissionSet: $context->permissionSet,
		);
		$this->commandManager->syncProcessCmd($newContext);

		$context->reply(B::formatSuccess(
			'Command <strong>{cmd}</strong> has been sent to <strong>{name}</strong>.',
			cmd: (string)$cmd,
			name: $name,
		));
	}

	/** Show your current config file with sensitive information removed */
	#[NCA\HandlesCommand('showconfig')]
	public function showConfigCommand(CmdContext $context): void {
		Confidential::$active = true;
		$config = Hydrator::serialize($this->config);
		Confidential::$active = false;

		$json = JSON::export($config, \JSON_PRETTY_PRINT);
		$context->reply(
			B::window('Your config')
				->add(B::pre($json))
				->asDocument()
		);
	}

	/** Show your current configuration in the latest format */
	#[NCA\HandlesCommand('upgradeconfig')]
	public function upgradeConfigCommand(CmdContext $context): void {
		if (!$context->isDM()) {
			$context->reply(B::formatError(
				'For security reasons, this command only works in tells'
			));
			return;
		}
		Confidential::$active = false;
		$vars = Hydrator::serialize($this->config);
		if (!isset($vars['org_id'])) {
			unset($vars['org_id']);
		}
		if (!isset($vars['proxy'])) {
			unset($vars['proxy']);
		}
		$toml = TOML::export($vars);
		$oldFilePath = $this->config->getFilePath();
		$newFilePath = Safe::pregReplace('/\.[^.]+$/', '', $oldFilePath) . '.toml';
		$window = B::window('Your new configuration')->add(
			B::text(
				'Copy the following and save it as ',
				B::strong($newFilePath),
				".\n",
				'Make sure to use ',
				B::strong($newFilePath),
				' as your new config file from then on:'
			),
			B::pre(B::strong(trim($toml))),
		);
		$context->reply(
			B::document('Your upgraded config for ', $window->link($newFilePath))
		);
	}

	/** Get system information */
	#[
		Http\Api('/sysinfo'),
		Http\GET,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 200, class: 'SystemInformation', desc: 'Some basic system information')
	]
	public function apiSysinfoGetEndpoint(Request $request): Response {
		return ApiResponse::create($this->getSystemInfo());
	}
}
