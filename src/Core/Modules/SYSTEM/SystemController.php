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
	Collection,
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
	MessageHub,
	ModuleInstance,
	Modules\BAN\BanController,
	MyOrg,
	Nadybot,
	ParamClass\PCharacter,
	PrivateMessageCommandReply,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	SettingManager,
	SubcommandManager,
	Text,
	Types\AccessLevel,
	Types\MessageEmitter,
	Types\SettingMode,
	Types\Status,
	Util,
};
use Nadybot\Core\Attributes\Hydrator\Confidential;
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
		options: [4_500, 6_000, 7_500, 9_000, 10_500, 12_000],
		help: 'max_blob_size.txt',
	)]
	public int $maxBlobSize = 7_500;

	/** Add header-ranges to multi-page replies */
	#[NCA\Setting\Boolean]
	public bool $addHeaderRanges = false;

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
		$this->helpManager->register($this->moduleName, 'budatime', 'budatime.txt', AccessLevel::All, 'Format for budatime');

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
			"The bot's buddylist is full ({$numBuddies}/{$maxBuddies}). ".
			'You need to setup AOChatProxy (https://github.com/Nadybot/aochatproxy) '.
			'to support more than 1000 buddies.'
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
		$msg = 'Bot is restarting.';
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
		$msg = 'The Bot is shutting down.';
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

		$blob = "<header2>Basic Info<end>\n";
		$blob .= "<tab>Name: <highlight>{$info->basic->bot_name}<end>\n";
		if (count($info->basic->workers)) {
			$blob .= '<tab>Workers: <highlight>'.
				(new Collection($info->basic->workers))->join('<end>, <highlight>', '<end> and <highlight>').
				"<end>\n";
		}
		if (!count($info->basic->superadmins)) {
			$blob .= "<tab>SuperAdmin: - <highlight>none<end> -\n";
		} else {
			$blob .= '<tab>SuperAdmin: <highlight>'.
				(new Collection($info->basic->superadmins))->join('<end>, <highlight>', '<end> and <highlight>').
				"<end>\n";
		}
		if (isset($info->basic->org)) {
			if (!isset($info->basic->org_id)) {
				$blob .= "<tab>Guild: <highlight>'{$info->basic->org}'<end> is set, but not a member\n";
			} else {
				$blob .= "<tab>Guild: <highlight>'{$info->basic->org}' ({$info->basic->org_id})<end>\n";
			}
		} else {
			$blob .= "<tab>Guild: - <highlight>none<end> -\n";
		}

		$blob .= "<tab>Nadybot: <highlight>{$info->basic->bot_version}<end>\n";
		$blob .= "<tab>PHP: <highlight>{$info->basic->php_version}<end>\n";
		$blob .= "<tab>Event loop: <highlight>Amp {$info->basic->event_loop}<end> using ".
			"<highlight>{$info->basic->fs}<end> filesystem\n";
		$blob .= "<tab>OS: <highlight>{$info->basic->os}<end>\n";
		$blob .= "<tab>Endianness: <highlight>{$info->basic->endianness->value}<end>\n";
		$blob .= "<tab>Database: <highlight>{$info->basic->db_type->name}<end>\n\n";

		$blob .= "<header2>Memory<end>\n";
		$blob .= '<tab>Available Memory for PHP: <highlight>' . Util::bytesConvert($info->memory->available) . "<end>\n";
		$blob .= '<tab>Current Memory Usage: <highlight>' . Util::bytesConvert($info->memory->current_usage) . "<end>\n";
		$blob .= '<tab>Current Memory Usage (Real): <highlight>' . Util::bytesConvert($info->memory->current_usage_real) . "<end>\n";
		$blob .= '<tab>Peak Memory Usage: <highlight>' . Util::bytesConvert($info->memory->peak_usage) . "<end>\n";
		$blob .= '<tab>Peak Memory Usage (Real): <highlight>' . Util::bytesConvert($info->memory->peak_usage_real) . "<end>\n\n";

		$blob .= "<header2>Misc<end>\n";
		$dateString = Util::unixtimeToReadable($info->misc->uptime);
		$blob .= '<tab>Using Chat Proxy: <highlight>' . ($info->misc->using_chat_proxy ? 'enabled' : 'disabled') . "<end>\n";
		$blob .= "<tab>Bot Uptime: <highlight>{$dateString}<end>\n\n";

		$blob .= "<header2>Configuration<end>\n";
		foreach ($info->config->active_commands as $cmdChannelStats) {
			$blob .= "<tab>Active {$cmdChannelStats->name} commands: <highlight>{$cmdChannelStats->active_commands}<end>\n";
		}
		$blob .= "<tab>Active subcommands: <highlight>{$info->config->active_subcommands}<end>\n";
		$blob .= "<tab>Active command aliases: <highlight>{$info->config->active_aliases}<end>\n";
		$blob .= "<tab>Active events: <highlight>{$info->config->active_events}<end>\n";
		$blob .= "<tab>Active help commands: <highlight>{$info->config->active_help_commands}<end>\n\n";

		$blob .= "<header2>Stats<end>\n";
		$blob .= "<tab>Characters on the buddy list: <highlight>{$info->stats->buddy_list_size}<end>\n";
		$blob .= "<tab>Maximum buddy list size: <highlight>{$info->stats->max_buddy_list_size}<end>\n";
		$blob .= "<tab>Characters in the private channel: <highlight>{$info->stats->priv_channel_size}<end>\n";
		$blob .= "<tab>Guild members: <highlight>{$info->stats->org_size}<end>\n";
		$blob .= "<tab>Character infos in cache: <highlight>{$info->stats->charinfo_cache_size}<end>\n";
		$blob .= "<tab>Messages in the chat queue: <highlight>{$info->stats->chatqueue_length}<end>\n\n";

		$blob .= "<header2>Public Channels<end>\n";
		usort($info->channels, static function (ChannelInfo $c1, ChannelInfo $c2): int {
			if ($c1->class === $c2->class) {
				return $c1->id <=> $c2->id;
			}
			return $c1->class <=> $c2->class;
		});
		foreach ($info->channels as $channel) {
			$blob .= "<tab><highlight>{$channel->name}<end> ({$channel->class}:{$channel->id})\n";
		}

		$msg = Text::makeBlob('System Info', $blob);
		$context->reply($msg);
	}

	/** Show which access level you currently have */
	#[NCA\HandlesCommand('checkaccess')]
	public function checkaccessSelfCommand(CmdContext $context): void {
		$accessLevel = $this->accessManager->getAccessLevelForCharacter($context->char->name);

		$msg = B::format(
			'Access level for <strong>{name}</strong> ({id}) is <strong>{level}</strong>',
			name: $context->char->name,
			id: (isset($context->char->id) ? "ID {$context->char->id}" : 'No ID'),
			level: $accessLevel->displayName()
		);
		if (isset($context->char->id)) {
			if ($this->banController->isOnBanlist($context->char->id)) {
				if ($this->banController->isBanned($context->char->id)) {
					$msg = B::text($msg, ' You are <red>banned</red> on this bot.');
				} else {
					$msg = B::text($msg, ' Your org is <red>banned</red> on this bot.');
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
			$context->reply("Character <highlight>{$character}<end> does not exist.");
			return;
		}
		$accessLevel = $this->accessManager->getAccessLevelForCharacter($character());
		$msg = "Access level for <highlight>{$character}<end> (ID {$uid}) is <highlight>{$accessLevel->displayName()}<end>.";
		if ($this->banController->isOnBanlist($uid)) {
			if ($this->banController->isBanned($uid)) {
				$msg .= " {$character} is <red>banned<end> on this bot.";
			} else {
				$msg .= " {$character}'s org is <red>banned<end> on this bot.";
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
			$context->reply("There is currently no Chat queue set up.");
			return;
		}
		$numDeleted = $this->chatBot->chatqueue->clear();

		$context->reply("Chat queue has been cleared of <highlight>{$numDeleted}<end> messages.");
		*/
		$context->reply('This command is currently unsupported');
	}

	/** Execute multiple commands at once, separated by pipes. */
	#[NCA\HandlesCommand('macro')]
	#[NCA\Help\Example(
		command: "<symbol>macro cmd That's all!|raid stop|kickall"
	)]
	#[NCA\Help\Epilogue('This command works especially well with aliases')]
	public function macroCommand(CmdContext $context, string $command): void {
		$commands = explode('|', $command);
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
				$this->chatBot->sendTell('<myname> is now <on>online<end>.', $name);
			}
		}

		$version = BotRunner::getVersion();
		$msg = "Nadybot <highlight>{$version}<end> is now <on>online<end>.";

		// send a message to guild channel
		$rMsg = new RoutableMessage($msg);
		$rMsg->appendPath(new Source(Source::SYSTEM, 'status'));
		EventLoop::queue($this->messageHub->handle(...), $rMsg);
	}

	/** Show  the output of &lt;cmd&gt; to &lt;name&gt; */
	#[NCA\HandlesCommand('showcommand')]
	#[NCA\Help\Example(
		command: '<symbol>showcommand Tyrence online',
		description: 'Show the online list to Tyrence'
	)]
	public function showCommandCommand(CmdContext $context, PCharacter $name, string $cmd): void {
		$name = $name();
		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			$context->reply("Character <highlight>{$name}<end> does not exist.");
			return;
		}

		$showSendto = new PrivateMessageCommandReply($this->chatBot, $name);
		$newContext = new CmdContext(
			charName: $context->char->name,
			charId: $context->char->id,
			sendto: $showSendto,
			message: $cmd,
			source: $context->source,
			permissionSet: $context->permissionSet,
		);
		$this->commandManager->syncProcessCmd($newContext);

		$context->reply("Command <highlight>{$cmd}<end> has been sent to <highlight>{$name}<end>.");
	}

	/** Show your current config file with sensitive information removed */
	#[NCA\HandlesCommand('showconfig')]
	public function showConfigCommand(CmdContext $context): void {
		Confidential::$active = true;
		$config = Hydrator::serialize($this->config);
		Confidential::$active = false;

		$json = JSON::export($config, \JSON_PRETTY_PRINT);
		$context->reply(
			Text::makeBlob('Your config', $json)
		);
	}

	/** Show your current configuration in the latest format */
	#[NCA\HandlesCommand('upgradeconfig')]
	public function upgradeConfigCommand(CmdContext $context): void {
		if (!$context->isDM()) {
			$context->reply('For security reasons, this command only works in tells');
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
		$context->reply(
			'Your upgraded config for '.
			Text::makeBlob(
				$newFilePath,
				"Copy the following and save it as <highlight>{$newFilePath}<end>.\n".
				"Make sure to use <highlight>{$newFilePath}<end> as your new config ".
				"file from then on:\n\n<highlight>" . trim($toml) . '<end>',
				'Your new configuration'
			)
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
