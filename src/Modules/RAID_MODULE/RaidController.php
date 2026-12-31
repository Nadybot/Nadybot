<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE;

use function Amp\async;
use function Amp\Future\await;

use Amp\Pipeline\Pipeline;
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Node\Align;
use AO\Utils;
use Illuminate\Database\Query\JoinClause;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\DurationStr,
	Attributes\Parameter\NonGreedy,
	Attributes\Parameter\NumberStr,
	Attributes\Parameter\Regexp,
	Attributes\Parameter\Str,
	Attributes\Parameter\StrChoice,
	CmdContext,
	Collection,
	CommandManager,
	Config\BotConfig,
	DB,
	DBSchema\Player,
	EventManager,
	Events\MyPrivateChannelMsgEvent,
	Events\SendPrivEvent,
	Markup,
	Markup\StoredText,
	MessageHub,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PUuid,
	Registry,
	Routing\Source,
	Types\AccessLevel,
	Util,
};
use Nadybot\Modules\{
	BASIC_CHAT_MODULE\ChatAssistController,
	COMMENT_MODULE\CommentCategory,
	COMMENT_MODULE\CommentController,
	WEBSERVER_MODULE\StatsController,
};

use Nadybot\Modules\PRIVATE_CHANNEL_MODULE\PrivateChannelController;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

/**
 * This class contains all functions necessary to start, stop and resume a raid
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Raid'),
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'raid',
		accessLevel: AccessLevel::All,
		description: 'Check if the raid is running',
	),
	NCA\DefineCommand(
		command: RaidController::CMD_RAID_MANAGE,
		accessLevel: AccessLevel::RaidLeader1,
		description: 'Everything to run a points raid',
	),
	NCA\DefineCommand(
		command: RaidController::CMD_RAID_TICKER,
		accessLevel: AccessLevel::RaidLeader2,
		description: 'Change the raid points ticker',
	),

	NCA\EmitsMessages('raid', 'announce'),
	NCA\EmitsMessages('raid', 'lock'),
	NCA\EmitsMessages('raid', 'unlock'),
	NCA\EmitsMessages('raid', 'start'),
	NCA\EmitsMessages('raid', 'stop'),
]
class RaidController extends ModuleInstance {
	public const string MUTEX = 'raid';
	public const string CMD_RAID_MANAGE = 'raid manage';
	public const string CMD_RAID_TICKER = 'raid change ticker';

	/** @var string */
	public const string ERR_NO_RAID = "There's currently no raid running.";

	/** @var string */
	public const string CAT_RAID = 'raid';

	/** Announce the raid periodically */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $raidAnnouncement = true;

	/** Announcement interval */
	#[NCA\Setting\Time(
		options: ['30s', '60s', '90s', '120s', '150s', '180s'],
		accessLevel: AccessLevel::RaidAdmin2,
	)]
	public int $raidAnnouncementInterval = 90;

	/** Give raid points based on duration of participation */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $raidPointsForTime = false;

	/** Start ticker-based raids with the ticker paused */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $raidTickerStartPaused = false;

	/** Point rate, in seconds */
	#[NCA\Setting\Time(accessLevel: AccessLevel::RaidAdmin2)]
	public int $raidPointsInterval = 5 * 60; // 5 minutes

	/** Add raid initiator to the raid */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $raidAutoAddCreator = true;

	/** Stopping the raid clears the callers */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $raidStopClearsCallers = false;

	/** Locking the raid kicks players not in the raid */
	#[NCA\Setting\Options(
		options: [
			'Kick everyone not in the raid' => 2,
			"Kick all, except those who've been in the raid before" => 1,
			"Don't kick on raid lock" => 0,
		],
		accessLevel: AccessLevel::RaidAdmin2,
	)]
	public int $raidKickNotinOnLock = 0;

	/** Time after which non-raiding bot-members are removed from the bot */
	#[NCA\Setting\TimeOrOff(
		options: ['off', '30d', '90d', '1y'],
		accessLevel: AccessLevel::Mod,
	)]
	public int $raidDemoteMembersInterval = 0;

	/** The currently running raid or null if none running */
	public ?Raid $raid = null;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private RaidMemberController $raidMemberController;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private CommentController $commentController;

	#[NCA\Inject]
	private RaidPointsController $raidPointsController;

	#[NCA\Inject]
	private ChatAssistController $chatAssistController;

	#[NCA\Inject]
	private StatsController $statsController;

	#[NCA\Inject]
	private PrivateChannelController $privateChannelController;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Setup]
	public function setup(): void {
		EventLoop::queue($this->resumeRaid(...));
		$stateStats = new RaidStateStats();
		Registry::injectDependencies($stateStats);
		$this->statsController->registerProvider($stateStats, 'states');
		$stateLockStats = new RaidLockStats();
		Registry::injectDependencies($stateLockStats);
		$this->statsController->registerProvider($stateLockStats, 'states');
		$raidStats = new RaidMemberStats('raid');
		Registry::injectDependencies($raidStats);
		$this->statsController->registerDataset($raidStats, 'raid');
	}

	public function getRaidCategory(): CommentCategory {
		$raidCat = $this->commentController->getCategory(static::CAT_RAID);
		if ($raidCat !== null) {
			return $raidCat;
		}
		$raidCat = new CommentCategory(
			name: static::CAT_RAID,
			created_by: $this->config->main->character,
			min_al_read: AccessLevel::RaidLeader1,
			min_al_write: AccessLevel::RaidLeader2,
			user_managed: false,
		);
		$this->commentController->saveCategory($raidCat);
		return $raidCat;
	}

	/** Get the content of the popup that shows you how to join the raid */
	public function raidInformation(Raid $raid): Content {
		$numRaiders = $raid->numActiveRaiders();
		$status = match (true) {
			$raid->locked => B::off('locked'),
			$this->isFull($raid) => B::off('full'),
			default => B::on('open'),
		};
		$points = B::strong('Given for each kill by the raid leader(s)');
		if ($raid->seconds_per_point > 0) {
			$points = B::text(
				$this->tickerStatus($raid),
				' [',
				$raid->ticker_paused ? B::cmd('raid spp resume', 'resume') : B::cmd('raid spp pause', 'pause'),
				']',
			);
		}
		return B::document(
			B::section(
				'Current raid',
				B::dl()
					->addField('Description', B::strong($this->description($raid)))
					->addField('Duration', B::text('running for ', B::strong(B::duration(time() - $raid->started)), '.'))
					->addField('Raiders', $this->raiderCount($raid, $numRaiders))
					->addField('Status', $status)
					->addField('Points', $points),
			),
			B::p('[', B::cmd('raid join', 'join'), '] / [', B::cmd('raid leave', 'leave'), '] the raid.'),
			B::p('[', B::client("/lft {$this->config->main->character}", 'go lft'), ']'),
		);
	}

	/** The link to the popup that shows you how to join the raid */
	public function raidInformationLink(Raid $raid): InlineContent {
		return B::window('Raid information')->add($this->raidInformation($raid))->link('click to join');
	}

	/** The raid's description, which raid leaders may have pasted item links into */
	public function description(Raid $raid): InlineContent {
		return StoredText::display($this->markup, $raid->description);
	}

	/** The line announcing the running raid, with $join to show while it can be joined */
	public function announceMessage(Raid $raid, ?InlineContent $join=null): InlineContent {
		$numRaiders = $raid->numActiveRaiders();
		$slots = (isset($raid->max_members) && $raid->max_members > 0)
			? " ({$numRaiders}/{$raid->max_members} slots)"
			: '';
		$state = match (true) {
			$raid->locked => B::off('raid is locked'),
			$this->isFull($raid) => B::text(B::off('raid is full'), $slots),
			default => $join,
		};
		return B::format(
			'Raid is running: <strong>{description}</strong>{slots} :: {state}',
			description: $this->description($raid),
			slots: $slots,
			state: $state,
		);
	}

	public function controlWindow(Raid $raid): Content {
		$points = B::strong('1 point every ', B::duration($raid->seconds_per_point));
		if ($raid->seconds_per_point === 0) {
			$sppDefault = $this->raidPointsInterval;
			$points = B::text(
				B::strong('Given by the raid leader(s)'),
				($sppDefault > 0) ? B::text(' [', B::cmd("raid spp {$sppDefault}s", 'enable ticker'), ']') : null,
			);
		}
		$numRaiders = $raid->numActiveRaiders();
		$limits = [];
		if (isset($raid->max_members) && $raid->max_members > 0) {
			$limits []= B::text(' [', B::cmd('raid limit off', 'remove limit'), ']');
		} else {
			foreach ([12, 24, 36] as $limit) {
				$limits []= B::text(' [', B::cmd("raid limit {$limit}", "limit to {$limit}"), ']');
			}
		}
		$state = match (true) {
			$raid->locked => B::text(B::strong('locked'), ' [', B::cmd('raid unlock', 'Unlock'), ']'),
			$this->isFull($raid) => B::text(B::strong('full'), ' [', B::cmd('raid limit off', 'remove limit'), ']'),
			default => B::text(B::strong('open'), ' [', B::cmd('raid lock', 'lock'), ']'),
		};
		$announcement = ($raid->announce_interval === 0)
			? B::text(B::strong('off'), ' [', B::cmd("raid announce {$this->raidAnnouncementInterval}", 'enable'), ']')
			: B::text(B::strong('every ', B::duration($raid->announce_interval)), ' [', B::cmd('raid announce off', 'disable'), ']');
		return B::window('Raid Control')->add(B::section(
			'Raid Control Interface',
			B::dl()
				->addField('Raid Status', B::text('Running for ', B::strong(B::duration(time() - $raid->started)), ' [', B::cmd('raid stop', 'stop'), ']'))
				->addField('Points Status', $points)
				->addField('Raiders', B::text($this->raiderCount($raid, $numRaiders), ...$limits))
				->addField('Raid State', $state)
				->addField('Description', B::strong($this->description($raid)))
				->addField('Raid announcement', $announcement),
		))->asDocument();
	}

	/** Show if a raid is currently running, with a link to join */
	#[NCA\HandlesCommand('raid', self::MUTEX)]
	public function raidCommand(CmdContext $context): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$canAdminRaid = $this->commandManager->couldRunCommand($context, 'raid start test');
		if ($canAdminRaid) {
			$this->chatBot->sendTell($this->controlWindow($raid), $context->char->name);
		}
		$context->reply($this->announceMessage($raid, $this->raidInformationLink($raid)));
	}

	/** Try to resume a raid that was already running when the bot shut down */
	public function resumeRaid(): void {
		$lastRaid = $this->db->table(Raid::getTable())
			->orderByDesc('raid_id')
			->firstObj(Raid::class);
		if ($lastRaid === null || (int)$lastRaid->stopped > 0) {
			return;
		}

		$lastRaidLog = $this->db->table(RaidLog::getTable())
			->where('raid_id', $lastRaid->raid_id)
			->orderByDesc('time')
			->firstObj(RaidLog::class);
		if ($lastRaidLog) {
			$lastRaid = $lastRaid->updateByLog($lastRaidLog);
		}
		$this->startRaid($lastRaid);
		$this->raidMemberController->resumeRaid($lastRaid);
	}

	/** Start a raid with a given description */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidStartWithLimitsCommand(
		CmdContext $context,
		#[Str('start', 'run', 'create')] string $action,
		#[NonGreedy] InlineContent $description,
		#[Str('limit')] string $subAction,
		int $maxMembers,
	): void {
		$raid = new Raid(
			started_by: $context->char->name,
			max_members: $maxMembers,
			description: StoredText::fromContent($description),
			announce_interval: $this->raidAnnouncement ? $this->raidAnnouncementInterval : 0,
			seconds_per_point: ($this->raidPointsForTime) ? $this->raidPointsInterval : 0,
			ticker_paused: $this->raidTickerStartPaused,
		);
		$this->startNewRaid($context, $raid);
	}

	/** Start a raid with a given description */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidStartCommand(
		CmdContext $context,
		#[Str('start', 'run', 'create')] string $action,
		InlineContent $description
	): void {
		$raid = new Raid(
			started_by: $context->char->name,
			description: StoredText::fromContent($description),
			announce_interval: $this->raidAnnouncement ? $this->raidAnnouncementInterval : 0,
			seconds_per_point: ($this->raidPointsForTime) ? $this->raidPointsInterval : 0,
			ticker_paused: $this->raidTickerStartPaused,
		);
		$this->startNewRaid($context, $raid);
	}

	/** Stop the currently running raid */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidStopCommand(
		CmdContext $context,
		#[Str('stop', 'end')] string $action
	): void {
		if (!isset($this->raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$this->stopRaid($context->char->name);
	}

	/** Change the raid's description */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidChangeDescCommand(
		CmdContext $context,
		#[Regexp('description|descr?', example: 'description')] string $action,
		InlineContent $description
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$raid->description = StoredText::fromContent($description);
		$this->logRaidChanges($raid);
		$context->reply(B::success('Raid description changed.'));
		$event = new RaidChangeEvent(
			raid: $raid,
			player: $context->char->name,
		);
		$this->eventManager->dispatch($event);
	}

	/** Change the raid's maximum number of members */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidChangeMaxMembersCommand(
		CmdContext $context,
		#[Str('limit')] string $action,
		#[NumberStr] #[Str('off')] string $maxMembers
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$noLimit = in_array(strtolower($maxMembers), ['0', 'off'], true);
		$raid->max_members = $noLimit ? null : (int)$maxMembers;
		$this->logRaidChanges($raid);
		if ($noLimit) {
			$context->reply(B::success('Raid member limit removed.'));
		} else {
			$context->reply(B::formatSuccess('Maximum raid members set to <strong>{max}</strong>.', max: (int)$maxMembers));
		}
		$event = new RaidChangeEvent(
			raid: $raid,
			player: $context->char->name,
		);
		$this->eventManager->dispatch($event);
	}

	/**
	 * Change the interval for getting a participation raid point,
	 * 'off' to switch to manual rewarding,
	 * 'pause' to pause and 'resume' to resume the ticker
	 */
	#[NCA\HandlesCommand(self::CMD_RAID_TICKER, self::MUTEX)]
	public function raidChangeSppCommand(
		CmdContext $context,
		#[Str('ticker', 'spp')] string $action,
		#[DurationStr] #[StrChoice('off', 'pause', 'resume')] string $interval
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		if ($interval === 'off') {
			$raid->seconds_per_point = 0;
			$context->reply(B::success('Raid ticker turned off. Points are now given via rewards by the raid leader(s).'));
		} elseif ($interval === 'pause') {
			$raid->ticker_paused = true;
			$context->reply(B::success('Raid ticker paused.'));
		} elseif ($interval === 'resume') {
			$raid->ticker_paused = false;
			$context->reply(B::success('Raid ticker resumed.'));
		} else {
			$spp = Util::parseTime($interval);
			if ($spp === 0) {
				$context->reply(B::formatError('Invalid interval: <kbd>{interval}</kbd>.', interval: $interval));
				return;
			}
			$raid->seconds_per_point = $spp;
			$context->reply(B::success('Raid seconds per point changed.'));
		}
		$this->logRaidChanges($raid);
		$event = new RaidChangeEvent(
			raid: $raid,
			player: $context->char->name,
		);
		$this->eventManager->dispatch($event);
	}

	/** Change the raid announcement interval. 'off' to turn it off completely */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidChangeAnnounceCommand(
		CmdContext $context,
		#[Str('announce', 'announcement')] string $action,
		#[DurationStr] #[Str('off')] string $interval
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		if (strtolower($interval) === 'off') {
			$raid->announce_interval = 0;
			$context->reply(B::success('Raid announcement turned off.'));
		} else {
			$newInterval = Util::parseTime($interval);
			if ($newInterval === 0) {
				$context->reply(B::formatError('<kbd>{interval}</kbd> is not a valid interval.', interval: $interval));
				return;
			}
			$raid->announce_interval = $newInterval;
			$context->reply(B::formatSuccess(
				'Raid announcement interval changed to <strong>{interval}</strong>.',
				interval: B::duration($newInterval),
			));
		}

		$this->logRaidChanges($raid);
		$event = new RaidChangeEvent(
			raid: $raid,
			player: $context->char->name,
		);
		$this->eventManager->dispatch($event);
	}

	/** Lock the raid, preventing raiders from joining with <symbol>raid join */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidLockCommand(
		CmdContext $context,
		#[Str('lock')] string $action
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		if ($raid->locked) {
			$context->reply(B::error('The raid is already locked.'));
			return;
		}
		$raid->locked = true;
		$this->logRaidChanges($raid);
		$ticker = null;
		if ($this->raidPointsController->raidTickerRequiresLock) {
			$ticker = $raid->ticker_paused
				? B::format(' Raid point ticker is still <strong>paused</strong>.')
				: B::format(' Raid point ticker is now <strong>running</strong>.');
		}
		$this->routeMessage('lock', B::format('{name} <off>locked</off> the raid.{ticker}', name: $context->char->name, ticker: $ticker));
		$event = new RaidLockEvent(
			raid: $raid,
			player: $context->char->name,
		);
		$this->eventManager->dispatch($event);
		$notInKick = $this->raidKickNotinOnLock;
		if ($notInKick !== 0) {
			$this->raidMemberController->kickNotInRaid($raid, $notInKick === 2);
		}
	}

	/** Unlock the raid, allowing raiders to join with <symbol>raid join */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidUnlockCommand(
		CmdContext $context,
		#[Str('unlock')] string $action
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		if ($raid->locked === false) {
			$context->reply(B::error('The raid is already unlocked.'));
			return;
		}
		$raid->locked = false;
		$this->logRaidChanges($raid);
		$this->routeMessage('unlock', B::format(
			'{name} <on>unlocked</on> the raid.{ticker}',
			name: $context->char->name,
			ticker: $this->raidPointsController->raidTickerRequiresLock
				? B::format(' Raid point ticker is <strong>not running while unlocked</strong>.')
				: null,
		));
		$event = new RaidUnlockEvent(
			raid: $raid,
			player: $context->char->name,
		);
		$this->eventManager->dispatch($event);
	}

	/** Get a list of all raiders, with a link to check if everyone is in the vicinity */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidCheckCommand(
		CmdContext $context,
		#[Str('check')] string $action
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$context->reply($this->raidMemberController->raidCheck($raid));
	}

	/** Get a list of all raiders */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidListCommand(
		CmdContext $context,
		#[Str('list')] string $action
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$context->reply($this->raidMemberController->raidList($raid));
	}

	/**
	 * Kick everyone in the private channel who's not in the raid.
	 * If the additional 'all' is given, it will also kick raiders' alts not in the raid.
	 */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidNotinKickCommand(
		CmdContext $context,
		#[Str('notinkick')] string $action,
		#[Str('all')] ?string $all
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$notInRaid = $this->raidMemberController->kickNotInRaid($raid, isset($all));
		$numKicked = count($notInRaid);
		if ($numKicked === 0) {
			$context->reply(B::text('Everyone is in the raid.'));
			return;
		}
		$context->reply(B::format(
			'<strong>{kicked}</strong> kicked, because they are not in the raid.',
			kicked: B::count($numKicked, 'player'),
		));
	}

	/** Send everyone in the private channel who's not in the raid a reminder to join */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidNotinCommand(CmdContext $context, #[Str('notin')] string $action): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$notInRaid = $this->raidMemberController->sendNotInRaidWarning($raid);
		if (!count($notInRaid)) {
			$context->reply(B::text('Everyone is in the raid.'));
			return;
		}
		$notInPlayers = Pipeline::fromIterable($notInRaid)
			->concurrent(4)
			->map($this->playerManager->byName(...))
			->toArray();
		$context->reply($this->reportNotInResult($notInPlayers));
	}

	/** Show a list of old raids with details about them */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE)]
	public function raidHistoryCommand(
		CmdContext $context,
		#[Str('history')] string $action
	): void {
		$query = $this->db->table(Raid::getTable(), 'r')
			->join(RaidPointsLog::getTable() . ' AS p', 'r.raid_id', 'p.raid_id')
			->where('p.individual', false)
			->orWhere('p.ticker', true)
			->groupBy('r.raid_id', 'r.started', 'r.stopped')
			->orderByDesc('r.raid_id')
			->limit(50)
			->select(['r.raid_id', 'r.started', 'r.stopped']);

		$raids = $query->addSelect([
			$query->raw(
				$query->rawFunc(
					'COUNT',
					$query->colFunc('DISTINCT', 'username'),
					'raiders'
				)
			),
			$query->raw($query->colFunc('SUM', 'delta', 'points')),
		])->asObj(RaidHistoryEntry::class);
		if ($raids->isEmpty()) {
			$context->reply(B::text('No raids have ever been run on ', B::myname(), '.'));
			return;
		}
		$list = B::ol();
		foreach ($raids as $raid) {
			$list->addItem(B::format(
				'<strong>{time}</strong> - {raiders} with avg. <strong>{points}</strong> points [{details}]',
				time: B::datetime($raid->started),
				raiders: B::count($raid->raiders, 'raider'),
				points: round($raid->points / $raid->raiders, 1),
				details: B::cmd("raid history {$raid->raid_id}", 'details'),
			));
		}
		$context->reply(B::window('Last Raids (' . count($raids) . ')')->add($list)->asDocument());
	}

	/** Get detailed information about an old raid */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE)]
	public function raidHistoryDetailCommand(
		CmdContext $context,
		#[Str('history')] string $action,
		PUuid $raidId,
	): void {
		$raidId = $raidId();

		$raid = $this->db->table(Raid::getTable())
			->where('raid_id', $raidId)
			->firstObj(Raid::class);
		if ($raid === null) {
			$context->reply(B::formatError("The raid <kbd>{id}</kbd> doesn't exist.", id: $raidId));
			return;
		}
		$query = $this->db->table(RaidPointsLog::getTable())
			->where('raid_id', $raidId)
			->where('individual', false)
			->groupBy('username')
			->select('username');
		$query->addSelect($query->raw($query->colFunc('SUM', 'delta', 'delta')));

		$noPoints = $this->db->table(RaidMember::getTable(), 'rm')
			->leftJoin(RaidPointsLog::getTable() . ' as l', static function (JoinClause $join): void {
				$join->on('rm.raid_id', 'l.raid_id')
					->on('rm.player', 'l.username');
			})
			->where('rm.raid_id', $raidId)
			->whereNull('l.username')
			->groupBy('rm.player')
			->select('rm.player AS username');
		$noPoints->selectRaw('0' . $noPoints->as('delta'));

		$raiders = $this->db->fromSub($query->union($noPoints), 'points')
			->orderBy('username')
			->asObj(BasicRaidPointsLog::class);

		$table = B::table();
		foreach ($raiders as $raider) {
			$main = $this->altsController->getMainOf($raider->username);
			$table->addRow(
				B::td($raider->delta, align: Align::Right),
				B::text(
					B::cmd("raid history {$raid->raid_id} {$raider->username}", $raider->username),
					($raider->username !== $main) ? B::text(' (', B::strong($main), ')') : null,
				),
			);
		}
		$context->reply(
			B::window("Raid {$raid->raid_id} details")
				->add($this->raidSummary($raid), B::section('Raiders and points', $table))
				->asDocument()
		);
	}

	/** Get detailed information about raid member of an old raid */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE)]
	public function raidHistoryDetailRaiderCommand(
		CmdContext $context,
		#[Str('history')] string $action,
		PUuid $raidId,
		PCharacter $char
	): void {
		$raidId = $raidId();

		$raid = $this->db->table(Raid::getTable())
			->where('raid_id', $raidId)
			->firstObj(Raid::class);
		if ($raid === null) {
			$context->reply(B::formatError("The raid <kbd>{id}</kbd> doesn't exist.", id: $raidId));
			return;
		}

		$logs = $this->db->table(RaidPointsLog::getTable())
			->where('raid_id', $raidId)
			->where('username', $char())
			->asObj(RaidPointsLog::class);
		$joined = $this->db->table(RaidMember::getTable())
			->where('raid_id', $raidId)
			->where('player', $char())
			->whereNotNull('joined')
			->select('joined AS time');
		$joined->selectRaw('1' . $joined->as('status'));
		$left = $this->db->table(RaidMember::getTable())
			->where('raid_id', $raidId)
			->where('player', $char())
			->whereNotNull('left')
			->select('left AS time');
		$left->selectRaw('0' . $left->as('status'));
		$events = $joined->union($left)->orderBy('time')->asObj(RaidStatus::class);

		/** @var Collection<int,RaidStatus|RaidPointsLog> */
		$allLogs = $logs->concat($events)
			->uasort(static function (RaidStatus|RaidPointsLog $a, RaidStatus|RaidPointsLog $b): int {
				return $a->time <=> $b->time;
			});
		if ($allLogs->isEmpty()) {
			$context->reply(B::format("<strong>{char}</strong> didn't get any points in this raid.", char: $char()));
			return;
		}
		$main = $this->altsController->getMainOf($char());
		$table = B::table()->addRow(B::datetime($raid->started), null, "Raid started by {$raid->started_by}");
		foreach ($allLogs as $log) {
			if ($log instanceof RaidPointsLog) {
				$reason = $this->raidPointsController->reason($log->reason);
				$table->addRow(
					B::datetime($log->time),
					B::td(($log->delta > 0) ? B::green($log->delta) : B::red(abs($log->delta)), align: Align::Right),
					B::text($log->individual ? B::strong($reason) : $reason, " (by {$log->changed_by})"),
				);
			} elseif ($log instanceof RaidStatus) {
				$table->addRow(B::datetime($log->time), null, $log->status ? 'Raid joined' : 'Raid left');
			}
		}
		if (isset($raid->stopped)) {
			$table->addRow(B::datetime($raid->stopped), null, "Raid stopped by {$raid->stopped_by}");
		}
		$title = "Detailed points for {$char}" . (($main !== $char()) ? " ({$main})" : '');
		$context->reply(
			B::window("Raid {$raid->raid_id} details for {$char}")
				->add($this->raidSummary($raid), B::section($title, $table))
				->asDocument()
		);
	}

	/** Check if anyone in the current raid is dual-logged */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidDualCommand(
		CmdContext $context,
		#[Str('dual')] string $action
	): void {
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}

		/** @var array<string,bool> */
		$mains = [];

		/** @var array<string,array<string,bool>> */
		$duals = [];
		foreach ($raid->raiders as $name => $raider) {
			if ($raider->left !== null) {
				continue;
			}
			$altInfo = $this->altsController->getAltInfo($raider->player);
			if (isset($mains[$altInfo->main])) {
				continue;
			}
			$mains[$altInfo->main] = true;
			foreach ($altInfo->getAllValidatedAlts() as $alt) {
				if ($alt === $name) {
					continue;
				}
				if (!$this->chatBot->inChatlist($alt)) {
					continue;
				}
				$duals[$name] ??= [];
				$duals[$name][$alt] = isset($raid->raiders[$alt])
					&& !isset($raid->raiders[$alt]->left);
			}
		}
		if (!count($duals)) {
			$context->reply(B::text('No one is currently dual-logged.'));
			return;
		}
		$toLookup = [];
		foreach ($duals as $name => $alts) {
			$toLookup = [...$toLookup, $name, ...array_keys($alts)];
		}
		$tasks = [];
		foreach ($toLookup as $toLookupName) {
			$tasks[$toLookupName] = async($this->playerManager->byName(...), $toLookupName);
		}
		$lookup = await($tasks);
		$window = B::window('Dual-logged players with at least 1 char in the raid');
		foreach ($duals as $name => $alts) {
			$player = $lookup[$name];
			if ($player === null) {
				continue;
			}
			$list = B::ul()->addItem(self::dualLine($player, true));
			foreach ($alts as $alt => $inRaid) {
				$altPlayer = $lookup[$alt];
				if ($altPlayer !== null) {
					$list->addItem(self::dualLine($altPlayer, $inRaid));
				}
			}
			$window->add(B::section($name, $list));
		}
		$context->reply($window->asDocument('Dual-logged players (' . count($duals) . ')'));
	}

	/** Log to the database whenever something of the raid changes */
	public function logRaidChanges(Raid $raid): void {
		if (!isset($raid->raid_id)) {
			return;
		}
		$this->db->insert(new RaidLog(
			raid_id: $raid->raid_id,
			description: $raid->description,
			seconds_per_point: $raid->seconds_per_point,
			ticker_paused: $raid->ticker_paused,
			locked: $raid->locked,
			time: time(),
			announce_interval: $raid->announce_interval,
			max_members: $raid->max_members,
		));
	}

	/** Track when the bot sends messages on priv */
	#[NCA\HandlesEvent]
	public function trackOurPrivChannelMessages(SendPrivEvent $event): void {
		if (!isset($this->raid)) {
			return;
		}
		$this->raid->we_are_most_recent_message = false;
	}

	/** Track when someone sends messages on priv */
	#[NCA\HandlesEvent]
	public function trackPrivChannelMessages(MyPrivateChannelMsgEvent $event): void {
		if (!isset($this->raid) || $event->channel !== $this->config->main->character) {
			return;
		}
		$this->raid->we_are_most_recent_message = false;
	}

	/** Announce the running raid */
	#[NCA\Timer(interval: '30s')]
	public function announceRaidRunning(): void {
		$raid = $this->raid;
		if (!isset($raid) || $raid->announce_interval === 0) {
			return;
		}
		if (time() - $raid->last_announcement < $raid->announce_interval) {
			return;
		}
		if ($raid->we_are_most_recent_message) {
			return;
		}
		$this->routeMessage('announce', $this->announceMessage($raid, $this->raidInformationLink($raid)));
		$raid->last_announcement = time();
		$raid->we_are_most_recent_message = true;
	}

	/** Announce when a raid was started */
	#[NCA\HandlesEvent]
	public function announceRaidStart(RaidStartEvent $event): void {
		$this->routeMessage('start', B::format(
			'<strong>{leader}</strong> started a raid: <strong>{description}</strong> :: {link}',
			leader: $event->raid->started_by,
			description: $this->description($event->raid),
			link: $this->raidInformationLink($event->raid),
		));
	}

	/** Announce when a raid is stopped */
	#[NCA\HandlesEvent]
	public function announceRaidStop(RaidStopEvent $event): void {
		$this->routeMessage('stop', B::format('<strong>{player}</strong> has stopped the raid.', player: $event->player));
	}

	/** Start a new raid and also register it in the database */
	public function startRaid(Raid $raid): void {
		$oldRaid = $this->db->table(Raid::getTable())
			->where('raid_id', $raid->raid_id)
			->first();
		if (isset($oldRaid)) {
			$this->raid = $raid;
			return;
		}
		$this->db->insert($raid);
		$this->raid = $raid;
		$event = new RaidStartEvent(
			raid: $raid,
			player: $raid->started_by,
		);
		$this->eventManager->dispatch($event);
		$this->logRaidChanges($raid);
	}

	/** Stop the current raid */
	public function stopRaid(string $sender): void {
		if (!isset($this->raid)) {
			return;
		}
		$raid = $this->raid;
		$raid->stopped = time();
		$raid->stopped_by = $sender;
		$this->db->table(Raid::getTable())
			->where('raid_id', $raid->raid_id)
			->update([
				'stopped' => $raid->stopped,
				'stopped_by' => $raid->stopped_by,
			]);
		$this->raid = null;
		if ($this->raidStopClearsCallers) {
			$this->chatAssistController->clearCallers($sender, 'raid stop');
		}
		$event = new RaidStopEvent(
			raid: $raid,
			player: Utils::normalizeCharacter($sender),
		);
		$this->eventManager->dispatch($event);
	}

	/** Show the notes about all people in the current raid */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE, self::MUTEX)]
	public function raidCommentsCommand(
		CmdContext $context,
		#[Regexp('notes?|comments?', example: 'notes')] string $action
	): void {
		if (!$context->isDM()) {
			$context->reply(B::formatError(
				'The <strong>{command}</strong> command only works in tells.',
				command: B::text(B::symbol(), "raid {$action}"),
			));
			return;
		}
		$raid = $this->raid;
		if (!isset($raid)) {
			$context->reply(B::error(static::ERR_NO_RAID));
			return;
		}
		$raiderNames = array_keys($raid->raiders);
		$category = $this->getRaidCategory();
		$comments = $this->commentController->getComments($category, ...$raiderNames);
		$comments = $this->commentController->filterInaccessibleComments($comments, $context->char->name);
		if (!count($comments)) {
			$context->reply(B::text('There are no notes about any raider that you have access to.'));
			return;
		}
		$format = $this->commentController->formatComments($comments, true);
		$context->reply(
			B::window("Comments ({$format->numComments}) about the current raiders ({$format->numMains})")
				->add(...$format->blocks)
				->asDocument()
		);
	}

	/** Add a new raid note about a character */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE)]
	public function raidCommentAddCommand(
		CmdContext $context,
		#[Regexp('notes?|comments?', example: 'note')] string $action,
		#[Str('add', 'create', 'new')] string $subAction,
		PCharacter $char,
		InlineContent $note
	): void {
		/** @psalm-var non-empty-string */
		$catName = $this->getRaidCategory()->name;
		$this->commentController->addCommentCommand(
			$context,
			'new',
			$char,
			$catName,
			$note
		);
	}

	/** Get all raid notes about a character */
	#[NCA\HandlesCommand(self::CMD_RAID_MANAGE)]
	public function raidCommentSearchCommand(
		CmdContext $context,
		#[Regexp('notes?|comments?', example: 'notes')] string $action,
		#[Str('get', 'read', 'search', 'find')] string $subAction,
		PCharacter $char
	): void {
		/** @psalm-var non-empty-string */
		$catName = $this->getRaidCategory()->name;
		$this->commentController->searchCommentCommand(
			$context,
			'get',
			$char,
			$catName,
		);
	}

	/** Remove non-raiding members from bot */
	#[NCA\Timer(interval: '24h')]
	public function removeNonRaidingMembers(): void {
		if ($this->raidDemoteMembersInterval === 0) {
			return;
		}
		$this->logger->notice('Removing non-raiding bot members');
		// Get a list of the main chars of everyone who's raided in the given time frame
		$activeMains = $this->db->table(RaidMember::getTable())
			->where('joined', '>', time() - $this->raidDemoteMembersInterval)
			->select('player')
			->distinct()
			->pluckStrings('player')
			->map(function (string $player): string {
				return $this->altsController->getMainOf($player);
			})
			->unique()
			->mapToDictionary(static function (string $main): array {
				return [$main => true];
			})->toArray();
		$members = $this->privateChannelController->getMembers();
		// Remove all members who are older than the given time frame and haven't raided
		// within in the given time frame
		foreach ($members as $member => $data) {
			$this->logger->info('Checking {name} for raid activity', ['name' => $member]);
			$memberMain = $this->altsController->getMainOf($member);
			if (isset($activeMains[$memberMain])) {
				$this->logger->info('{name} is active', ['name' => $member]);
				continue;
			}
			$mainData = $members[$memberMain] ?? $data;
			if (time() - $mainData->joined < $this->raidDemoteMembersInterval) {
				$this->logger->info('{name} is yet too young', ['name' => $mainData->name]);
				continue;
			}
			$result = $this->markup->plain(
				$this->privateChannelController->removeUser($member, $this->config->main->character)
			);
			$this->logger->notice('Removing {member}: {result}', [
				'member' => $member,
				'result' => $result,
			]);
		}
		$this->logger->notice('Done removing non-raiding bot members');
	}

	protected function routeMessage(string $type, string|Content $message): void {
		$rMessage = $this->markup->routableMessage($message);
		$rMessage->prependPath(new Source('raid', $type));
		$this->messageHub->handle($rMessage);
	}

	protected function startNewRaid(CmdContext $context, Raid $raid): void {
		if (isset($this->raid)) {
			$context->reply(B::error("There's already a raid running."));
			return;
		}
		$this->startRaid($raid);
		if ($this->raidAutoAddCreator) {
			$this->raidMemberController->joinRaid($context->char->name, $context->char->name, $context->source, false);
		}
		$this->chatBot->sendTell($this->controlWindow($raid), $context->char->name);
	}

	/** @param array<null|Player> $players */
	protected function reportNotInResult(array $players): Content {
		ksort($players);
		$charNames = [];
		$list = B::ul();
		foreach ($players as $name => $player) {
			if ($player instanceof Player && isset($player->profession)) {
				$list->addItem(
					B::img('tdb:GFX_GUI_ICON_PROFESSION_' . $player->profession->toNumber()),
					" {$player->name} - {$player->level}/{$player->ai_level} [",
					B::cmd("raid add {$player->name}", 'Add to raid'),
					']',
				);
				$charNames []= $player->name;
			} else {
				$list->addItem("{$name} [", B::cmd("raid add {$name}", 'Add to raid'), ']');
				$charNames []= (string)$name;
			}
		}
		$window = B::window('Players not in the raid')->add(
			B::section('Players that were warned', $list),
			B::p(B::cmd('raid add ' . implode(' ', $charNames), 'Add all to the raid')),
		);
		return B::format('Sent not in raid warning to {players}.', players: $window->link(B::count(count($players), 'player')));
	}

	protected function raidSummary(Raid $raid): Content {
		$points = B::strong('Given per kill');
		if ($raid->seconds_per_point !== 0) {
			$points = $this->tickerStatus($raid);
		}
		return B::section(
			"Raid Nr. {$raid->raid_id}",
			B::dl()
				->addField('Started', B::text(B::strong(B::datetime($raid->started)), ' by ', B::strong($raid->started_by)))
				->addField('Stopped', isset($raid->stopped) ? B::text(B::strong(B::datetime($raid->stopped)), ' by ', B::strong($raid->stopped_by)) : null)
				->addField('Description', B::strong($this->description($raid)))
				->addField('Max members', (isset($raid->max_members) && $raid->max_members > 0) ? B::strong($raid->max_members) : null)
				->addField('Raid points', $points),
		);
	}

	/** Has the raid as many raiders as it allows? */
	private function isFull(Raid $raid): bool {
		$max = $raid->max_members ?? 0;
		return $max > 0 && $raid->numActiveRaiders() >= $max;
	}

	/** The number of raiders, and of allowed raiders if the raid is limited */
	private function raiderCount(Raid $raid, int $numRaiders): InlineContent {
		if (isset($raid->max_members) && $raid->max_members > 0) {
			return B::text(B::strong($numRaiders), '/', B::strong($raid->max_members));
		}
		return B::strong($numRaiders);
	}

	/** How many points the ticker gives, and if it gives them right now */
	private function tickerStatus(Raid $raid): InlineContent {
		return B::text(
			B::strong('1 raid point every ', B::duration($raid->seconds_per_point)),
			' (',
			$raid->ticker_paused ? B::red('paused') : B::green('ticking'),
			')',
			($this->raidPointsController->raidTickerRequiresLock && !$raid->locked)
				? B::text(' (', B::red('not locked'), ')')
				: null,
		);
	}

	/** One character of a dual-logged player */
	private static function dualLine(Player $player, bool $inRaid): InlineContent {
		return B::text(
			B::strong($player->name),
			" - {$player->level}/",
			B::green($player->ai_level),
			' ',
			$player->profession?->value,
			$inRaid ? B::text(' :: ', B::red('in raid')) : null,
		);
	}
}
