<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\USAGE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	BotRunner,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	DBSchema\Usage,
	EventManager,
	Exceptions\SQLException,
	Filesystem,
	ModuleInstance,
	MyOrg,
	ParamClass\PCharacter,
	ParamClass\PDuration,
	SettingManager,
	Types\AccessLevel,
	Types\SettingMode,
	Types\Status,
	Util,
};
use Nadybot\Modules\RELAY_MODULE\{RelayConfig, RelayLayer};
use Nadylib\IMEX\JSON;

/**
 * @author Tyrence (RK2)
 * Commands this class contains:
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'usage',
		accessLevel: AccessLevel::Guild,
		description: 'Shows usage stats',
		defaultStatus: Status::Enabled
	),
]
class UsageController extends ModuleInstance {
	/** Record usage stats */
	#[NCA\Setting\Boolean]
	public bool $recordUsageStats = true;

	/** Botid */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $botid = '';

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private MyOrg $myOrg;

	/** Show usage stats for the past 7 days or &lt;duration&gt; for a given character */
	#[NCA\HandlesCommand('usage')]
	public function usageCharacterCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('char', 'character', 'player')] string $action,
		PCharacter $character,
		?PDuration $duration
	): void {
		$time = 604_800;
		if (isset($duration)) {
			$time = $duration->toSecs();
			if ($time === 0) {
				$context->reply(B::error(B::format('Please enter a valid time.')));
				return;
			}
		}

		$timeString = Util::unixtimeToReadable($time);
		$time = time() - $time;

		$query = $this->db->table(Usage::getTable())
			->where('sender', $character())
			->where('dt', '>', $time)
			->groupBy('command')
			->select('command');
		$query->orderByRaw($query->colFunc('COUNT', 'command'))
			->selectRaw($query->colFunc('COUNT', 'command', 'count'));
		$data = $query->asObj(CommandUsageStats::class);
		$count = $data->count();

		if ($count === 0) {
			$context->reply(B::format(
				'No usage statistics found for <kbd>{character}</kbd>.',
				character: $character(),
			));
			return;
		}
		$commands = B::dl()->ddFirst();
		foreach ($data as $row) {
			$commands->addField($row->command, $row->count);
		}
		$context->reply(
			B::window("Usage for {$character} - {$timeString} ({$count})")->add($commands)->asDocument()
		);
	}

	/** Show usage stats for the past 7 days or &lt;duration&gt; for a given command */
	#[NCA\HandlesCommand('usage')]
	public function usageCmdCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('cmd')] string $action,
		#[NCA\Parameter\WordStr] string $cmd,
		?PDuration $duration
	): void {
		$time = 604_800;
		if (isset($duration)) {
			$time = $duration->toSecs();
			if ($time === 0) {
				$context->reply(B::error(B::format('Please enter a valid time.')));
				return;
			}
		}

		$timeString = Util::unixtimeToReadable($time);
		$time = time() - $time;

		$cmd = strtolower($cmd);

		$query = $this->db->table(Usage::getTable())
			->where('command', $cmd)
			->where('dt', '>', $time)
			->groupBy('sender');
		$data = $query->orderByColFunc('COUNT', 'sender', 'desc')
			->select('sender', $query->raw($query->colFunc('COUNT', 'command', 'count')))
			->asObj(PlayerUsageStats::class);
		$count = $data->count();

		if ($count === 0) {
			$context->reply(B::format('No usage statistics found for <kbd>{command}</kbd>.', command: $cmd));
			return;
		}
		$senders = B::dl()->ddFirst();
		foreach ($data as $row) {
			$senders->addField($row->sender, $row->count);
		}
		$context->reply(
			B::window("Usage for {$cmd} - {$timeString} ({$count})")->add($senders)->asDocument()
		);
	}

	/** Show the internal usage data that used to be sent to the Budabot stats server */
	#[NCA\HandlesCommand('usage')]
	public function usageInfoCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('info')] string $action
	): void {
		$info = $this->getUsageInfo(time() - 7*24*3_600, time());
		$context->reply(
			B::window('Collected usage info')
				->add(B::pre(JSON::export($info, \JSON_PRETTY_PRINT)))
				->asDocument()
		);
	}

	/** Show usage stats for the past 7 days or &lt;duration&gt; */
	#[NCA\HandlesCommand('usage')]
	public function usageCommand(CmdContext $context, ?PDuration $duration): void {
		$time = 604_800;
		if (isset($duration)) {
			$time = $duration->toSecs();
			if ($time === 0) {
				$context->reply(B::error(B::format('Please enter a valid time.')));
				return;
			}
		}

		$timeString = Util::unixtimeToReadable($time);
		$time = time() - $time;
		$limit = 25;

		// channel usage
		$query = $this->db->table(Usage::getTable())
			->where('dt', '>', $time)
			->groupBy('type')
			->orderBy('type')
			->select('type AS channel');
		$query->selectRaw($query->colFunc('COUNT', 'type', 'count'));

		$data = $query->asObj(ChannelUsageStats::class);

		$channels = B::dl();
		foreach ($data as $row) {
			$channels->addField("Number of commands executed in {$row->channel}", $row->count);
		}

		// most used commands
		$query = $this->db->table(Usage::getTable())
			->where('dt', '>', $time)
			->groupBy('command')
			->orderByColFunc('COUNT', 'command', 'desc')
			->limit($limit)
			->select('command');
		$query->selectRaw($query->colFunc('COUNT', 'command', 'count'));

		$data = $query->asObj(CommandUsageStats::class);

		$commands = B::dl()->ddFirst();
		foreach ($data as $row) {
			$commands->addField(B::cmd("usage cmd {$row->command}", $row->command), $row->count);
		}

		// users who have used the most commands
		$query = $this->db->table(Usage::getTable())
			->where('dt', '>', $time)
			->groupBy('sender')
			->orderByColFunc('COUNT', 'sender', 'desc')
			->limit($limit)
			->select('sender');
		$data = $query->selectRaw($query->colFunc('COUNT', 'sender', 'count'))
			->asObj(PlayerUsageStats::class);

		$users = B::dl()->ddFirst();
		foreach ($data as $row) {
			$users->addField(B::cmd("usage player {$row->sender}", $row->sender), $row->count);
		}

		$context->reply(
			B::window("Usage Statistics - {$timeString}")
				->add(
					B::section('Channel Usage')->add($channels),
					B::section("{$limit} Most Used Commands")->add($commands),
					B::section("{$limit} Most Active Users")->add($users),
				)
				->asDocument()
		);
	}

	/**
	 * Record the use of a command $cmd by player $sender
	 *
	 * @throws SQLException
	 */
	public function record(string $type, string $cmd, string $sender, ?string $handler): void {
		// don't record stats for !grc command or command aliases
		if ($cmd === 'grc' || 'CommandAlias.process' === $handler) {
			return;
		}

		$this->db->insert(new Usage(
			type: $type,
			command: $cmd,
			sender: $sender,
			dt: time(),
		));
	}

	public function getUsageInfo(int $lastSubmittedStats, int $now, bool $debug=false): UsageStats {
		$botid = $this->botid;
		if ($botid === '') {
			$botid = Util::genRandomString(20);
			$this->settingManager->save('botid', $botid);
		}

		$query = $this->db->table(Usage::getTable())
			->where('dt', '>=', $lastSubmittedStats)
			->where('dt', '<', time())
			->groupBy('command')
			->select('command');
		$query->selectRaw($query->rawFunc('COUNT', '*', 'count'));

		/** @var array<string,int> */
		$commands = $query->asObj(CommandUsageStats::class)
			/**
			 * @param array<string,int> $carry
			 *
			 * @return array<string,int>
			 */
			->reduce(static function (array $carry, CommandUsageStats $entry): array {
				$carry[$entry->command] = $entry->count;
				return $carry;
			}, []);

		$fsObj = $this->fs->getFilesystem();
		$fs = new \ReflectionObject($fsObj);
		try {
			$driverProp = $fs->getProperty('driver');

			/** @var object */
			$driverClass = $driverProp->getValue($fsObj);
			$fsClass = class_basename($driverClass);
		} catch (\ReflectionException) {
			$fsClass = 'Unknown';
		}

		/** @var Collection<string,Collection<int,RelayLayer>> */
		$groupedProtocols = $this->db->table(RelayLayer::getTable())
			->orderBy('relay_id')->orderByDesc('id')->asObj(RelayLayer::class)
			->groupByString('relay_id');

		/** @param Collection<string,RelayLayer> $group */
		$protocols = $groupedProtocols->map(static function (Collection $group): string {
			return $group->firstOrFail()->layer;
		});

		/** @var Collection<int,string> */
		$protocols = $protocols->flatten(); // @phpstan-ignore-line

		$protocols = $protocols->unique()->toList();
		$settings = new SettingsUsageStats(
			dimension              : $this->config->main->dimension,
			is_guild_bot           : strlen($this->config->general->orgName) > 0,
			guildsize              : $this->getGuildSizeClass(count($this->myOrg->getMembers())),
			num_workers            : 1 + count($this->config->worker),
			db_type                : $this->db->getType()->value,
			fs_type                : $fsClass,
			bot_version            : BotRunner::getVersion(),
			using_git              : $this->fs->exists(BotRunner::getBasedir() . '/.git'),
			os                     : \PHP_OS_FAMILY,
			symbol                 : $this->settingManager->getString('symbol')??'!',
			num_relays             : $this->db->table(RelayConfig::getTable())->count(),
			relay_protocols        : $protocols,
			aodb_db_version        : $this->settingManager->getString('item_data_version')??'unknown',
			max_blob_size          : $this->settingManager->getInt('max_blob_size')??0,
			online_show_org_guild  : $this->settingManager->getInt('online_show_org_guild')??-1,
			online_show_org_priv   : $this->settingManager->getInt('online_show_org_priv')??-1,
			online_admin           : $this->settingManager->getBool('online_admin')??false,
			http_server_enable     : $this->eventManager->getKeyForCronEvent(60, 'httpservercontroller.startHTTPServer') !== null,
			drill_server           : $this->settingManager->getString('drill_server') ?? 'off',
		);

		return new UsageStats(
			id: sha1($botid . $this->config->main->character . $this->config->main->dimension),
			version: 2,
			debug: $debug,
			commands: $commands,
			settings: $settings,
		);
	}

	public function getGuildSizeClass(int $size): string {
		return match (true) {
			$size === 0   => 'class0',
			$size < 10    => 'class1',
			$size < 30    => 'class2',
			$size < 150   => 'class3',
			$size < 300   => 'class4',
			$size < 650   => 'class5',
			$size < 1_000 => 'class6',
			default => 'class7',
		};
	}

	#[
		NCA\NewsTile(
			name: 'popular-commands',
			description: "A player's 4 most used commands in the last 7 days",
			example: "<header2>Popular commands<end>\n".
				"<tab>hot\n".
				"<tab>startpage\n".
				"<tab>config\n".
				'<tab>time'
		)
	]
	public function usageNewsTile(string $sender): ?string {
		$commands = $this->db->table(Usage::getTable())
			->where('sender', $sender)
			->where('dt', '>', time() - 7*24*3_600)
			->groupBy('command')
			->orderByColFunc('COUNT', 'command', 'desc')
			->addSelect('command')
			->limit(4)
			->pluckStrings('command');
		if ($commands->isEmpty()) {
			return null;
		}
		$blob = "<header2>Popular commands<end>\n";
		foreach ($commands as $command) {
			$blob .= "<tab>{$command}\n";
		}
		return $blob;
	}
}
