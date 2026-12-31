<?php declare(strict_types=1);

namespace Nadybot\Modules\TRACKER_MODULE;

use AO\Markup\{
	Build as B,
	Builder\SectionBuilder,
	Content,
	InlineContent,
};
use Exception;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	BuddylistManager,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	DBSchema\Player,
	EventManager,
	Events\ConnectEvent,
	Events\LogoffEvent,
	Events\LogonEvent,
	Events\TimerEvent,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\Guild,
	Modules\PLAYER_LOOKUP\GuildManager,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	ParamClass\PCharacter,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\Faction,
	Types\MessageEmitter,
	Types\Profession,
	Types\TemplateFormat,
	Types\TitleLevel,
	Util,
};
use Nadybot\Core\Attributes\Parameter\{NonNumberStr, Regexp, Remove, Str};
use Nadybot\Modules\{
	ORGLIST_MODULE\FindOrgController,
	ORGLIST_MODULE\Organization,
	PVP_MODULE\Event\TowerAttackEvent,
};
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'track',
		accessLevel: AccessLevel::Member,
		description: 'Show and manage tracked players',
	),
]
class TrackerController extends ModuleInstance implements MessageEmitter {
	/** @var 'tracking' */
	public const string REASON_TRACKER = 'tracking';

	/** @var 'tracking_org' */
	public const string REASON_ORG_TRACKER = 'tracking_org';

	/** No grouping, just sorting */
	public const int GROUP_NONE = 0;

	/** Group by title level */
	public const int GROUP_TL = 1;

	/** Group by profession */
	public const int GROUP_PROF = 2;

	/** Group by faction */
	public const int GROUP_FACTION = 3;

	/** Group by org */
	public const int GROUP_ORG = 4;

	/** Group by breed */
	public const int GROUP_BREED = 5;

	/** Group by gender */
	public const int GROUP_GENDER = 6;

	public const int ATT_NONE = 0;
	public const int ATT_OWN_ORG = 1;
	public const int ATT_MEMBER_ORG = 2;
	public const int ATT_CLAN = 4;
	public const int ATT_OMNI = 8;
	public const int ATT_NEUTRAL = 16;

	/** Example values for the placeholders of the logon and logoff messages, as AoXml */
	private const array EXAMPLE_TOKENS = [
		'name' => 'Nady',
		'c-name' => '<clan>Nady</clan>',
		'first-name' => null,
		'last-name' => null,
		'level' => 220,
		'c-level' => '<strong>220</strong>',
		'ai-level' => 30,
		'c-ai-level' => '<green>30</green>',
		'tl' => 7,
		'prof' => 'Bureaucrat',
		'c-prof' => '<strong>Bureaucrat</strong>',
		'profession' => 'Bureaucrat',
		'c-profession' => '<strong>Bureaucrat</strong>',
		'short-prof' => 'Crat',
		'c-short-prof' => '<strong>Crat</strong>',
		'org' => 'Team Rainbow',
		'c-org' => '<clan>Team Rainbow</clan>',
		'org-rank' => 'Advisor',
		'breed' => 'Nanomage',
		'c-breed' => '<strong>Nanomage</strong>',
		'faction' => 'Clan',
		'c-faction' => '<clan>Clan</clan>',
		'gender' => 'Female',
		'dimension' => 5,
		'whois' => '<strong>"Nady"</strong> (<strong>220</strong>/<green>30</green>, Female Nanomage '.
			'<strong>Bureaucrat</strong>, <clan>Clan</clan>, Advisor of <clan>Team Rainbow</clan>)',
	];

	private const string LOGON_FMT_NORMAL = 'TRACK: {c-name}{?level: ({c-level}/{c-ai-level}, {profession})}'.
		'{?org:, {c-org}} logged <on>on</on>.';
	private const string LOGOFF_FMT_NORMAL = 'TRACK: {c-name} logged <off>off</off>.';

	/** Tracker logon-message */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'TRACK: <strong>{name}</strong> logged <on>on</on>.',
			self::LOGON_FMT_NORMAL,
			'{c-faction}: {c-name}{?tl:, TL<strong>{tl}</strong> {short-prof}} logged <on>on</on>.',
			'<on>+</on> {c-name}',
			'<on>+</on> {c-name}{?level: ({c-level}/{c-ai-level}, {short-prof})}{?org:, {c-org}}',
		],
		exampleValues: self::EXAMPLE_TOKENS,
		help: 'tracker_format.aoxml',
	)]
	public string $trackerLogon = self::LOGON_FMT_NORMAL;

	/** Tracker logoff-message */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			self::LOGOFF_FMT_NORMAL,
			'{c-faction}: {c-name}{?tl:, TL<strong>{tl}</strong> {short-prof}} logged <off>off</off>',
			'<off>-</off> {c-name}',
		],
		exampleValues: self::EXAMPLE_TOKENS,
		help: 'tracker_format.aoxml',
	)]
	public string $trackerLogoff = self::LOGOFF_FMT_NORMAL;

	/** Use faction color for the name in the online list */
	#[NCA\Setting\Boolean]
	public bool $trackerUseFactionColor = true;

	/** Group online list by */
	#[NCA\Setting\Options(options: [
		'do not group' => self::GROUP_NONE,
		'title level' => self::GROUP_TL,
		'profession' => self::GROUP_PROF,
		'faction' => self::GROUP_FACTION,
		'org' => self::GROUP_ORG,
		'breed' => self::GROUP_BREED,
		'gender' => self::GROUP_GENDER,
	])]
	public int $trackerGroupBy = self::GROUP_NONE;

	/** Automatically track tower field attackers */
	#[NCA\Setting\Options(options: [
		'Off' => self::ATT_NONE,
		"Attacking my own org's tower fields" => self::ATT_OWN_ORG,
		'Attacking tower fields of bot members' => self::ATT_MEMBER_ORG,
		'Attacking Clan fields' => self::ATT_CLAN,
		'Attacking Omni fields' => self::ATT_OMNI,
		'Attacking Neutral fields' => self::ATT_NEUTRAL,
		'Attacking Non-Clan fields' => self::ATT_NEUTRAL|self::ATT_OMNI,
		'Attacking Non-Omni fields' => self::ATT_NEUTRAL|self::ATT_CLAN,
		'Attacking Non-Neutral fields' => self::ATT_CLAN|self::ATT_OMNI,
		'All' => self::ATT_NEUTRAL|self::ATT_CLAN|self::ATT_OMNI,
	])]
	public int $trackerAddAttackers = self::ATT_NONE;

	/** Time after which characters not logging on will be un-tracked */
	#[NCA\Setting\TimeOrOff(
		options: [
			'off',
			'1week',
			'2weeks',
			'3weeks',
			'1month',
			'2months',
			'3months',
			'6months',
			'1year',
		]
	)]
	public int $trackerAutoUntrack = 0;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private GuildManager $guildManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private FindOrgController $findOrgController;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Setup]
	public function setup(): void {
		$this->messageHub->registerMessageEmitter($this);
	}

	/** Adds all players on the track list to the buddy list */
	#[NCA\HandlesEvent]
	public function trackedUsersConnectEvent(ConnectEvent $eventObj): void {
		$this->db->table(TrackedUser::getTable())
			->asObj(TrackedUser::class)
			->each(function (TrackedUser $row): void {
				$this->buddylistManager->addName($row->name, static::REASON_TRACKER);
			});
		$this->db->table(TrackingOrgMember::getTable())
			->asObj(TrackingOrgMember::class)
			->each(function (TrackingOrgMember $row): void {
				$this->buddylistManager->addId($row->uid, static::REASON_ORG_TRACKER);
			});
	}

	/** Stop tracking inactive characters */
	#[NCA\Timer(interval: '24hrs')]
	public function untrackInactiveCharacters(): void {
		if ($this->trackerAutoUntrack === 0) {
			return;
		}

		$users = $this->db->table(TrackedUser::getTable())
			->asObj(TrackedUser::class)
			->keyByInt('uid');

		$query = $this->db->table(TrackedUser::getTable(), 't');
		$query->join(Tracking::getTable() . ' as ev', 'ev.uid', '=', 't.uid')
			->where('ev.event', 'logon')
			->groupBy('ev.uid')
			->select(['ev.uid', $query->raw($query->colFunc('max', 'ev.dt', 'dt'))])
			->asObj(LastLogin::class)
			->each(function (LastLogin $row) use (&$users): void {
				$age = time() - $row->dt;
				$this->untrackIfTooOld($row->uid, $age);
				$users->remove($row->uid);
			});
		$users->each(function (TrackedUser $user): void {
			$age = time() - $user->added_dt;
			$this->untrackIfTooOld($user->uid, $age);
		});
	}

	public function getChannelName(): string {
		return Source::SYSTEM . '(tracker)';
	}

	/** Download all tracked orgs' information */
	#[NCA\Timer(interval: '24hrs')]
	public function downloadOrgRostersEvent(TimerEvent $eventObj): void {
		$orgs = $this->db->table(TrackingOrg::getTable())->asObj(TrackingOrg::class);
		try {
			foreach ($orgs as $org) {
				$orgData = $this->guildManager->byId($org->org_id, $this->config->main->dimension, true);
				$this->updateRosterForOrg($orgData);
			}
		} catch (Throwable $e) {
			$this->logger->error('{error}', [
				'error' => $e->getMessage(),
				'exception' => $e->getPrevious(),
			]);
		}
		$this->logger->notice('Finished Tracker Roster update');
	}

	/** Automatically track tower field attackers */
	#[NCA\HandlesEvent]
	public function trackTowerAttacks(TowerAttackEvent $eventObj): void {
		$attacker = $eventObj->attack->attacker;
		if ($this->accessManager->checkAccess($attacker->name, AccessLevel::Member)) {
			// Don't add members of the bot to the tracker
			return;
		}
		$defGuild = $eventObj->attack->defender->name;
		$defFaction = $eventObj->attack->defender->faction;
		$trackWho = $this->trackerAddAttackers;
		if ($trackWho === self::ATT_NONE) {
			return;
		}
		if ($trackWho === self::ATT_OWN_ORG) {
			$attackingMyOrg = $defGuild === $this->config->general->orgName;
			if (!$attackingMyOrg) {
				return;
			}
		}
		if ($trackWho === self::ATT_MEMBER_ORG) {
			$isOurGuild = $this->playerManager->searchByColumn(
				$this->config->main->dimension,
				'guild',
				$defGuild
			)->contains(function (Player $player): bool {
				return $this->accessManager->getAccessLevelForCharacter($player->name) !== AccessLevel::All;
			});

			if (!$isOurGuild) {
				return;
			}
		}
		if ($trackWho >= self::ATT_CLAN) {
			if ($defFaction === Faction::Clan && ($trackWho & self::ATT_CLAN) === 0) {
				return;
			}
			if ($defFaction === Faction::Omni && ($trackWho & self::ATT_OMNI) === 0) {
				return;
			}
			if ($defFaction === Faction::Neutral && ($trackWho & self::ATT_NEUTRAL) === 0) {
				return;
			}
		}
		if (isset($attacker->character_id)) {
			$this->trackUid($attacker->character_id, $attacker->name);
			return;
		}
		$uid = $this->chatBot->getUid($attacker->name);
		if (isset($uid)) {
			$this->trackUid($uid, $attacker->name);
		}
	}

	/** Records a tracked user logging on */
	#[NCA\HandlesEvent]
	public function trackLogonEvent(LogonEvent $eventObj): void {
		if (!$this->chatBot->isReady()) {
			return;
		}
		$uid = $this->chatBot->getUid($eventObj->sender);
		if ($uid === null) {
			return;
		}
		if (!$this->buddylistManager->buddyHasType($uid, static::REASON_TRACKER)
			&& !$this->buddylistManager->buddyHasType($uid, static::REASON_ORG_TRACKER)
		) {
			return;
		}
		$this->db->insert(new Tracking(
			uid: $uid,
			dt: time(),
			event: 'logon',
		));

		$event = new TrackerLogonEvent(player: $eventObj->sender, uid: $uid);
		$this->eventManager->dispatch($event);

		$player = $this->playerManager->byName($eventObj->sender);

		$msg = $this->getLogonMessage($player, $eventObj->sender);
		$r = $this->markup->routableMessage($msg);
		$r->appendPath(new Source(Source::SYSTEM, 'tracker'));
		$this->messageHub->handle($r);
	}

	/** Get the message to show when a tracked player logs on */
	public function getLogonMessage(?Player $player, string $name): InlineContent {
		return $this->getLogMessage($player, $name, $this->trackerLogon);
	}

	/** Get the message to show when a tracked player logs off */
	public function getLogoffMessage(?Player $player, string $name): InlineContent {
		return $this->getLogMessage($player, $name, $this->trackerLogoff);
	}

	/** Records a tracked user logging off */
	#[NCA\HandlesEvent]
	public function trackLogoffEvent(LogoffEvent $eventObj): void {
		if (!$this->chatBot->isReady()) {
			return;
		}
		$uid = $this->chatBot->getUid($eventObj->sender);
		if ($uid === null) {
			return;
		}
		if (!$this->buddylistManager->buddyHasType($uid, static::REASON_TRACKER)
			&& !$this->buddylistManager->buddyHasType($uid, static::REASON_ORG_TRACKER)
		) {
			return;
		}

		// Prevent excessive "XXX logged off" messages after adding a whole org
		$orgMember = $this->db->table(TrackingOrgMember::getTable(), 'om')
			->join(TrackingOrg::getTable() . ' AS o', 'om.org_id', '=', 'o.org_id')
			->where('om.uid', $uid)
			->select('o.*')
			->firstObj(TrackingOrg::class);
		if (isset($orgMember) && (time() - $orgMember->added_dt->getTimestamp()) < 60) {
			return;
		}
		$this->db->insert(new Tracking(
			uid: $uid,
			dt: time(),
			event: 'logoff',
		));

		$event = new TrackerLogoffEvent(player: $eventObj->sender, uid: $uid);
		$this->eventManager->dispatch($event);

		$player = $this->playerManager->byName($eventObj->sender);
		$msg = $this->getLogoffMessage($player, $eventObj->sender);
		$r = $this->markup->routableMessage($msg);
		$r->appendPath(new Source(Source::SYSTEM, 'tracker'));
		$this->messageHub->handle($r);
	}

	/** See the list of users on the track list */
	#[NCA\HandlesCommand('track')]
	public function trackListCommand(CmdContext $context): void {
		$users = $this->db->table(TrackedUser::getTable())
			->select(['added_dt', 'added_by', 'name', 'uid'])
			->asObj(TrackedUser::class)
			->sortBy('name');
		$numrows = $users->count();
		if ($numrows === 0) {
			$context->reply('No characters are on the track list.');
			return;
		}
		$lines = [];
		foreach ($users as $user) {
			$lastState = $this->db->table(Tracking::getTable())
				->where('uid', $user->uid)
				->orderByDesc('id')
				->firstObj(Tracking::class);
			$lines []= self::renderTrackedUser($user, $lastState);
		}

		$context->reply(
			B::window("Tracklist ({$numrows})")
				->add(B::section('Tracked players', B::p(B::join($lines, B::br()))))
				->asDocument()
		);
	}

	/** A line of the track list, with the last thing the character did */
	public static function renderTrackedUser(TrackedUser $user, ?Tracking $lastState): InlineContent {
		return B::text(
			B::strong($user->name),
			' (',
			self::renderEvent($lastState?->event, 'None'),
			isset($lastState) ? B::text(' ', B::datetime($lastState->dt)) : null,
			') - [',
			B::cmd("track rem {$user->uid}", 'remove'),
			'] [',
			B::cmd("track show {$user->name}", 'history'),
			']',
		);
	}

	/** Remove a player from the track list */
	#[NCA\HandlesCommand('track')]
	public function trackRemoveNameCommand(
		CmdContext $context,
		#[Remove] string $action,
		PCharacter $char
	): void {
		$uid = $this->chatBot->getUid($char());
		if (!isset($uid)) {
			$context->reply(self::noSuchCharacter($char()));
			return;
		}
		$this->trackRemoveCommand($context, $char(), $uid);
	}

	/** Remove a player from the track list */
	#[NCA\HandlesCommand('track')]
	public function trackRemoveUidCommand(
		CmdContext $context,
		#[Remove] string $action,
		int $uid
	): void {
		$char = $this->chatBot->getName($uid);
		$this->trackRemoveCommand($context, $char ?? "UID {$uid}", $uid);
	}

	public function trackRemoveCommand(CmdContext $context, string $name, int $uid): void {
		$deleted = $this->db->table(TrackedUser::getTable())->where('uid', $uid)->delete();
		if ($deleted) {
			$this->buddylistManager->removeId($uid, static::REASON_TRACKER);
			$this->db->table(Tracking::getTable())->where('uid', $uid)->delete();

			$context->reply(B::formatSuccess('<kbd>{name}</kbd> has been removed from the track list.', name: $name));
			return;
		}

		$orgMember = $this->db->table(TrackingOrgMember::getTable())
			->where('uid', $uid)
			->firstObj(TrackingOrgMember::class);
		if (!isset($orgMember)) {
			$context->reply(B::formatError('<kbd>{name}</kbd> is not on the track list.', name: $name));
			return;
		}

		$deleted = $this->db->table(TrackingOrgMember::getTable())
			->where('uid', $uid)
			->delete();
		if ($deleted) {
			$this->buddylistManager->removeId($uid, static::REASON_ORG_TRACKER);
		}
		$org = $this->findOrgController->getByID($orgMember->org_id);
		$context->reply(self::renderOrgMemberRemoved($name, $orgMember->org_id, $org));
	}

	/** Explain that a removed character comes back, because their whole org is being tracked */
	public static function renderOrgMemberRemoved(string $name, int $orgId, ?Organization $org): InlineContent {
		$removed = 'Removed <kbd>{name}</kbd> from the tracklist, but they were tracked, because the whole org ';
		$command = B::strong(B::symbol(), "track remorg {$orgId}");
		if (!isset($org)) {
			return B::format(
				$removed . '{id} is being tracked, and will be re-added if they are still in this org. '.
				'In order to permanently remove {name} from the tracklist, you might need to remove '.
				'the org ID {id} from the tracker with {command}.',
				name: $name,
				id: $orgId,
				command: $command,
			);
		}
		return B::format(
			$removed . '{org} is being tracked. {name} will be re-added to the tracking list during '.
			'the next tracker roster update, unless they have left this org. '.
			'In order to permanently remove {name} from the tracklist, you might have to remove '.
			'the whole org {org} (ID {id}) from the tracker with {command}.',
			name: $name,
			org: $org->faction->styled($org->name),
			id: $orgId,
			command: $command,
		);
	}

	/** Add a player to the track list */
	#[NCA\HandlesCommand('track')]
	#[NCA\Help\Epilogue(
		"Tracked characters are announced via the source 'system(tracker)'\n".
		"Make sure you have routes in place to display these messages\n".
		'where you want to see them. See <cmd>help route</cmd> for more information.'
	)]
	public function trackAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter $char
	): void {
		$uid = $this->chatBot->getUid($char());
		if (!isset($uid)) {
			$context->reply(self::noSuchCharacter($char()));
			return;
		}
		if (!$this->trackUid($uid, $char(), $context->char->name)) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> is already on the track list.', name: $char()));
			return;
		}
		$context->reply(B::formatSuccess('Character <kbd>{name}</kbd> has been added to the track list.', name: $char()));
	}

	/** Add a whole organization to the track list */
	#[NCA\HandlesCommand('track')]
	public function trackAddOrgIdCommand(
		CmdContext $context,
		#[Str('addorg')] string $action,
		int $orgId
	): void {
		if (!$this->findOrgController->isReadyForIdLookups()) {
			$this->findOrgController->sendNotReadyError($context);
			return;
		}
		$org = $this->findOrgController->getByID($orgId);
		if (!isset($org)) {
			$context->reply(B::formatError('There is no org <kbd>#{id}</kbd>.', id: $orgId));
			return;
		}

		$orgName = $org->faction->styled($org->name);
		if ($this->db->table(TrackingOrg::getTable())->where('org_id', $orgId)->exists()) {
			$context->reply(B::formatError('The org {org} is already being tracked.', org: $orgName));
			return;
		}
		$this->db->insert(new TrackingOrg(
			org_id: $orgId,
			added_by: $context->char->name,
		));
		$context->reply(B::format('Adding {org} to the tracker.', org: $orgName));
		try {
			$guild = $this->guildManager->byId($orgId, $this->config->main->dimension, true);
			if (!isset($guild)) {
				$context->reply(B::formatError('No data found for {org}.', org: $orgName));
				return;
			}
			$this->updateRosterForOrg($guild);
		} catch (Throwable $e) {
			$this->logger->error('{error}', [
				'error' => $e->getMessage(),
				'exception' => $e->getPrevious(),
			]);
			$context->reply(B::error($e->getMessage()));
			return;
		}
		$context->reply(B::formatSuccess('Added all members of {org} to the roster.', org: $orgName));
	}

	/** Add a whole organization to the track list */
	#[NCA\HandlesCommand('track')]
	public function trackAddOrgNameCommand(
		CmdContext $context,
		#[Str('addorg')] string $action,
		#[NonNumberStr] string $orgName,
	): void {
		if (!$this->findOrgController->isReady()) {
			$this->findOrgController->sendNotReadyError($context);
			return;
		}
		$orgs = new Collection($this->findOrgController->lookupOrg($orgName));
		$count = $orgs->count();
		if ($count === 0) {
			$context->reply(B::error('No matches found.'));
			return;
		}
		$context->reply(
			B::window("Org Search Results for '{$orgName}' ({$count})")
				->add(self::formatOrglist(...$orgs->toList()))
				->asDocument()
		);
	}

	/** The section with the found orgs, sorted by name, with links to track them */
	public static function formatOrglist(Organization ...$organizations): SectionBuilder {
		$lines = (new Collection($organizations))
			->sortBy('name')
			->map(static fn (Organization $org): InlineContent => B::text(
				"{$org->name} (",
				$org->faction->styled(),
				"), ID {$org->id} - ",
				B::strong($org->num_members),
				' members [',
				B::cmd("track addorg {$org->id}", 'track'),
				']',
			))
			->toList();
		return B::section('Matching orgs', B::p(B::join($lines, B::br())));
	}

	/** Remove an organization from the track list */
	#[NCA\HandlesCommand('track')]
	public function trackRemOrgCommand(
		CmdContext $context,
		#[Regexp('(?:rem|del)org', example: 'remorg')] string $action,
		int $orgId
	): void {
		if (!$this->findOrgController->isReadyForIdLookups()) {
			$this->findOrgController->sendNotReadyError($context);
			return;
		}
		$org = $this->findOrgController->getByID($orgId);
		$orgName = isset($org) ? $org->faction->styled($org->name) : B::kbd("#{$orgId}");

		if ($this->db->table(TrackingOrg::getTable())->where('org_id', $orgId)->doesntExist()) {
			$context->reply(B::formatError('The org {org} is not being tracked.', org: $orgName));
			return;
		}
		$this->db->table(TrackingOrgMember::getTable())
			->where('org_id', $orgId)
			->asObj(TrackingOrgMember::class)
			->each(function (TrackingOrgMember $exMember): void {
				$this->buddylistManager->removeId($exMember->uid, static::REASON_ORG_TRACKER);
			});
		$this->db->table(TrackingOrgMember::getTable())
			->where('org_id', $orgId)
			->delete();
		$this->db->table(TrackingOrg::getTable())
			->where('org_id', $orgId)
			->delete();
		$context->reply(B::formatSuccess('The org {org} is no longer being tracked.', org: $orgName));
	}

	/** List the organizations on the track list */
	#[NCA\HandlesCommand('track')]
	public function trackListOrgsCommand(
		CmdContext $context,
		#[Regexp('orgs?', example: 'orgs')] string $action,
		#[Str('list')] ?string $subAction
	): void {
		$orgs = $this->db->table(TrackingOrg::getTable())
			->asObj(TrackingOrg::class);
		$orgIds = $orgs->whereNotNull('org_id')->pluckInts('org_id')->toList();
		$orgsByID = $this->findOrgController->getOrgsById(...$orgIds)
			->keyByInt('id');
		$orgs = $orgs->each(static function (TrackingOrg $o) use ($orgsByID): void {
			$o->org = $orgsByID->get($o->org_id);
		})->uasort(static function (TrackingOrg $o1, TrackingOrg $o2): int {
			return strcasecmp($o1->org->name??'', $o2->org->name??'');
		});

		$lines = $orgs->map(static function (TrackingOrg $o): ?InlineContent {
			if (!isset($o->org)) {
				return null;
			}
			return B::text(
				"{$o->org->name} (",
				$o->org->faction->styled(),
				') - ',
				B::strong($o->org->num_members),
				' members, added by ',
				B::strong($o->added_by),
				' [',
				B::cmd("track remorg {$o->org->id}", 'remove'),
				']',
			);
		})->filterNull()->toList();
		if (count($lines) === 0) {
			$context->reply('There are currently no orgs being tracked.');
			return;
		}
		$context->reply(
			B::window('Tracked orgs (' . count($lines) . ')')
				->add(B::section('Orgs being tracked', B::p(B::join($lines, B::br()))))
				->asDocument()
		);
	}

	/**
	 * Show a nice online list of everyone on your track list
	 * You can use any combination of filters to narrow down the list:
	 * - clan|neutral|omni
	 * - &lt;profession&gt;
	 * - tl1|tl2|tl3|tl4|tl5|tl6|tl7
	 * - &lt;level&gt;|&lt;min level&gt;-|-&lt;max level&gt;|&lt;min level&gt;-&lt;max level&gt;
	 *
	 * By default, this will not show chars hidden via '<symbol>track hide', unless you give 'all'
	 * To get links for removing and hiding/unhiding characters, add '--edit'
	 */
	#[NCA\HandlesCommand('track')]
	#[NCA\Help\Example('track online')]
	#[NCA\Help\Example('track online doc')]
	#[NCA\Help\Example('track online clan doc crat tl2-4')]
	#[NCA\Help\Example('track all --edit')]
	public function trackOnlineCommand(
		CmdContext $context,
		#[Str('online')] string $action,
		?string $filter,
	): bool {
		$filters = [];
		if (isset($filter)) {
			$parser = new TrackerOnlineParser();
			foreach ($parser->parse(strtolower($filter)) as $option) {
				$filters[$option->type] ??= [];
				$filters[$option->type] []= $option->value;
			}
		}
		$hiddenChars = $this->db->table(TrackingOrgMember::getTable())
			->select('name')
			->where('hidden', true)
			->union(
				$this->db->table(TrackedUser::getTable())
					->select('name')
					->where('hidden', true)
			)->pluckStrings('name')
			->unique()
			->mapToDictionary(static fn (string $s): array => [$s => true])
			->toArray();
		$data1 = $this->db->table(TrackingOrgMember::getTable())->select('name');
		$data2 = $this->db->table(TrackedUser::getTable())->select('name');
		if (!isset($filters['all'])) {
			$data1->where('hidden', false);
			$data2->where('hidden', false);
		}
		$trackedUsers = $data1
			->union($data2)
			->pluckStrings('name')
			->unique()
			->filter(function (string $name): bool {
				return $this->buddylistManager->isOnline($name) ?? false;
			})
			->toArray();

		/** @var Collection<int,OnlineTrackedUser> */
		$data = $this->playerManager->searchByNames($this->config->main->dimension, ...$trackedUsers)
			->sortBy('name')
			->map(static function (Player $p) use ($hiddenChars): OnlineTrackedUser {
				$op = OnlineTrackedUser::fromPlayer($p);
				$op->pmain ??= $op->name;
				$op->online = true;
				$op->hidden = isset($hiddenChars[$op->name]);
				return $op;
			});
		$data = $this->filterOnlineList($data, $filters);
		$hasFilters = array_diff(array_keys($filters), ['all', 'edit']);
		if ($data->isEmpty()) {
			if ($hasFilters) {
				$context->reply('No tracked players matching your filter are currently online.');
			} else {
				$context->reply('No tracked players are currently online.');
			}
			return true;
		}
		$title = $hasFilters ? 'Online tracked players matching your filter' : 'Online tracked players';
		$window = B::window("{$title} ({$data->count()})")
			->add(...$this->renderOnlineList($data->toList(), isset($filters['edit'])));
		$footNotes = [];
		if (!isset($filters['all'])) {
			$footNotes []= B::text('Use ', B::cmd("{$context->message} all"), ' to see hidden characters.');
		}
		if (!isset($filters['edit'])) {
			$footNotes []= B::text('Use ', B::cmd("{$context->message} --edit"), ' to see more options.');
		}
		if (count($footNotes) > 0) {
			$window->add(B::footer(B::join($footNotes, B::br())));
		}
		$context->reply($window->asDocument());
		return true;
	}

	/**
	 * Get the sections with details about the tracked players currently online
	 *
	 * @param list<OnlineTrackedUser> $players
	 *
	 * @return list<Content> A section for each group, with possible page breaks between them
	 */
	public function renderOnlineList(array $players, bool $edit): array {
		$groupBy = $this->trackerGroupBy;

		/** @var array<int|string,OnlineGroup> */
		$groups = [];
		if ($groupBy === static::GROUP_TL) {
			foreach ($players as $player) {
				$tl = TitleLevel::fromLevel($player->level ?? 1)->value;
				$groups[$tl] ??= new OnlineGroup(
					title: 'TL'.$tl,
					sort: $tl,
				);
				$groups[$tl]->members []= $player;
			}
		} elseif ($groupBy === static::GROUP_PROF) {
			foreach ($players as $player) {
				$prof = $player->profession->value ?? 'Unknown';
				$groups[$prof] ??= new OnlineGroup(
					title: B::text(self::profIcon($player->profession), ' ', $prof),
					sort: $prof,
				);
				$groups[$prof]->members []= $player;
			}
		} elseif ($groupBy === static::GROUP_FACTION) {
			foreach ($players as $player) {
				$faction = $player->faction->value;
				$groups[$faction] ??= new OnlineGroup(
					title: $faction,
					sort: $faction,
				);
				$groups[$faction]->members []= $player;
			}
		} elseif ($groupBy === static::GROUP_ORG) {
			foreach ($players as $player) {
				$org = $player->guild;
				if ($org === null || $org === '') {
					$org = '<None>';
				}
				$groups[$org] ??= new OnlineGroup(
					title: $org,
					sort: $org,
				);
				$groups[$org]->members []= $player;
			}
		} elseif ($groupBy === static::GROUP_BREED) {
			foreach ($players as $player) {
				$breed = $player->breed;
				$groups[$breed] ??= new OnlineGroup(
					title: $breed,
					sort: $breed,
				);
				$groups[$breed]->members []= $player;
			}
		} elseif ($groupBy === static::GROUP_GENDER) {
			foreach ($players as $player) {
				$gender = $player->gender;
				$groups[$gender] ??= new OnlineGroup(
					title: $gender,
					sort: $gender,
				);
				$groups[$gender]->members []= $player;
			}
		} else {
			$groups['all'] = new OnlineGroup(
				title: 'All tracked players',
				members: $players,
				sort: 0,
			);
		}
		usort($groups, static function (OnlineGroup $a, OnlineGroup $b): int {
			return $a->sort <=> $b->sort;
		});
		$blocks = [];
		foreach ($groups as $group) {
			array_push(
				$blocks,
				B::pagebreak(),
				B::section(
					B::text($group->title, ' (' . count($group->members) . ')'),
					$this->renderPlayerGroup($group->members, $groupBy, $edit),
				),
			);
		}

		return $blocks;
	}

	/**
	 * Return the content of the online list for one player group
	 *
	 * @param iterable<int,OnlineTrackedUser> $players The list of players in that group
	 */
	public function renderPlayerGroup(iterable $players, int $groupBy, bool $edit): Content {
		$lines = (new Collection($players))->uasort(
			static function (OnlineTrackedUser $p1, OnlineTrackedUser $p2): int {
				return strnatcmp($p1->name, $p2->name);
			}
		)->map(function (OnlineTrackedUser $player) use ($groupBy, $edit): InlineContent {
			return $this->renderPlayerLine($player, $groupBy, $edit);
		})->toList();
		return B::p(B::join($lines, B::br()));
	}

	/**
	 * Render a single online-line of a player
	 *
	 * @param OnlineTrackedUser $player  The player to render
	 * @param int               $groupBy Which grouping method to use. When grouping by prof, we don't show the prof icon
	 *
	 * @return InlineContent A single line without line breaks
	 */
	public function renderPlayerLine(OnlineTrackedUser $player, int $groupBy, bool $edit): InlineContent {
		$line = [];
		if ($groupBy !== static::GROUP_PROF) {
			array_push($line, self::profIcon($player->profession), ' ');
		}
		$line []= $this->trackerUseFactionColor
			? $player->faction->styled($player->name)
			: B::strong($player->name);
		$prof = $player->profession?->short() ?? 'Unknown';
		array_push($line, " ({$player->level}/", B::green($player->ai_level), ", {$prof})");
		if ($player->guild !== null && $player->guild !== '') {
			array_push($line, ' :: ', $player->faction->styled($player->guild), " ({$player->guild_rank})");
		}
		if ($edit) {
			array_push(
				$line,
				' [',
				B::cmd("track rem {$player->charid}", 'untrack'),
				'] [',
				B::cmd("track show {$player->name}", 'history'),
				'] [',
				self::hideLink($player->charid, $player->hidden),
				']',
			);
		}
		return B::text(...$line);
	}

	/** Hide a character from the '<symbol>track online' list */
	#[NCA\HandlesCommand('track')]
	public function trackHideUidCommand(
		CmdContext $context,
		#[Str('hide')] string $action,
		int $uid
	): void {
		$name = $this->chatBot->getName($uid);
		$this->trackHideCommand($context, $name ?? "UID {$uid}", $uid);
	}

	/** Hide a character from the '<symbol>track online' list */
	#[NCA\HandlesCommand('track')]
	public function trackHideNameCommand(
		CmdContext $context,
		#[Str('hide')] string $action,
		PCharacter $char
	): void {
		$uid = $this->chatBot->getUid($char());
		if (!isset($uid)) {
			$context->reply(self::noSuchCharacter($char()));
			return;
		}
		$this->trackHideCommand($context, $char(), $uid);
	}

	public function trackHideCommand(CmdContext $context, string $name, int $uid): void {
		$updated = $this->db->table(TrackedUser::getTable())
			->where('uid', $uid)
			->update(['hidden' => true]);
		if ($updated === 0) {
			$updated = $this->db->table(TrackingOrgMember::getTable())
			->where('uid', $uid)
			->update(['hidden' => true]);
		}
		if ($updated === 0) {
			$context->reply(B::formatError('<kbd>{name}</kbd> is not tracked.', name: $name));
			return;
		}
		$context->reply(B::formatSuccess(
			'<kbd>{name}</kbd> is no longer shown in <strong><symbol/>track online</strong>.',
			name: $name,
		));
	}

	/** Show a hidden a character on the '<symbol>track online' list again */
	#[NCA\HandlesCommand('track')]
	public function trackUnhideUidCommand(
		CmdContext $context,
		#[Str('unhide')] string $action,
		int $uid
	): void {
		$name = $this->chatBot->getName($uid);
		$this->trackUnhideCommand($context, $name ?? "UID {$uid}", $uid);
	}

	/** Show a hidden a character on the '<symbol>track online' list again */
	#[NCA\HandlesCommand('track')]
	public function trackUnhideNameCommand(
		CmdContext $context,
		#[Str('unhide')] string $action,
		PCharacter $char
	): void {
		$uid = $this->chatBot->getUid($char());
		if (!isset($uid)) {
			$context->reply(self::noSuchCharacter($char()));
			return;
		}
		$this->trackUnhideCommand($context, $char(), $uid);
	}

	public function trackUnhideCommand(CmdContext $context, string $name, int $uid): void {
		$updated = $this->db->table(TrackedUser::getTable())
			->where('uid', $uid)
			->update(['hidden' => false]);
		if ($updated === 0) {
			$updated = $this->db->table(TrackingOrgMember::getTable())
				->where('uid', $uid)
				->update(['hidden' => false]);
		}
		if ($updated === 0) {
			$context->reply(B::formatError('<kbd>{name}</kbd> is not tracked.', name: $name));
			return;
		}
		$context->reply(B::formatSuccess(
			'<kbd>{name}</kbd> is now shown in <strong><symbol/>track online</strong> again.',
			name: $name,
		));
	}

	/** See the track history of a given character */
	#[NCA\HandlesCommand('track')]
	public function trackShowCommand(
		CmdContext $context,
		#[Str('show', 'view')] string $action,
		PCharacter $char
	): void {
		$uid = $this->chatBot->getUid($char());
		if (!isset($uid)) {
			$context->reply(self::noSuchCharacter($char()));
			return;
		}

		$orgMember = null;

		$user = $this->db->table(TrackedUser::getTable())
			->where('uid', $uid)
			->firstObj(TrackedUser::class);

		if ($user === null) {
			$orgMember = $this->db->table(TrackingOrgMember::getTable())
				->where('uid', $uid)
				->firstObj(TrackingOrgMember::class);
			if ($orgMember === null) {
				$context->reply(B::formatError('<kbd>{name}</kbd> is not being tracked.', name: $char()));
				return;
			}
			$hidden = $orgMember->hidden;
		} else {
			$hidden = $user->hidden;
		}

		$events = $this->db->table(Tracking::getTable())
			->where('uid', $uid)
			->orderByDesc('id')
			->select(['event', 'dt'])
			->asObj(Tracking::class)
			->toList();
		$context->reply(
			B::window("Track History for {$char}")
				->add(...self::renderHistory($char(), $uid, $user, $hidden, $events))
				->asDocument()
		);
	}

	/**
	 * Everything we know about a tracked character
	 *
	 * @param ?TrackedUser   $user   null if they are only tracked, because their org is
	 * @param list<Tracking> $events The logons and logoffs, the latest first
	 *
	 * @return list<Content>
	 */
	public static function renderHistory(string $name, int $uid, ?TrackedUser $user, bool $hidden, array $events): array {
		$info = B::dl()
			->addField('Name', $name)
			->addField('Uid', $uid);
		if (isset($user)) {
			$info->add(B::dt('Added')->add(B::dd(
				B::text('By ', B::strong($user->added_by), ' on ', B::strong(B::datetime($user->added_dt))),
				emphasised: false,
			)));
		}
		$info->add(B::dt('Visible')->add(B::dd(
			B::text($hidden ? B::off('no') : B::on('yes'), ' [', self::hideLink($uid, $hidden), ']'),
			emphasised: false,
		)));

		$history = B::p(B::strong($name), ' has never logged on.');
		if (count($events) > 0) {
			$history = B::ol();
			foreach ($events as $event) {
				$history->addItem(self::renderEvent($event->event, 'unknown'), ' - ', B::datetime($event->dt));
			}
		}
		return [B::section('Info', $info), B::section("All events for {$name}", $history)];
	}

	protected function trackUid(int $uid, string $name, ?string $sender=null): bool {
		if ($this->db->table(TrackedUser::getTable())->where('uid', $uid)->exists()) {
			return false;
		}
		$this->db->insert(new TrackedUser(
			name: $name,
			uid: $uid,
			added_by: $sender ?? $this->config->main->character,
			added_dt: time(),
		));
		$this->buddylistManager->addId($uid, static::REASON_TRACKER);
		return true;
	}

	/** Get the message to show when a tracked player logs on or off, from an AoXml template */
	private function getLogMessage(?Player $player, string $name, string $format): InlineContent {
		$tokens = [
			'faction' => Faction::Unknown->value,
			'c-faction' => Faction::Unknown->styled(),
		];
		if (isset($player)) {
			$tokens = $player->getTokens();
			if (isset($player->level)) {
				$tokens['tl'] = TitleLevel::fromLevel($player->level)->value;
			}
			if (!isset($player->guild) || $player->guild === '') {
				$tokens['org'] = $tokens['c-org'] = $tokens['org-rank'] = null;
			}
		}
		$tokens['name'] = $name;
		$tokens['c-name'] = ($player->faction ?? Faction::Unknown)->styled($name);
		$tokens['dimension'] = $player->dimension ?? $this->config->main->dimension;
		return $this->markup->renderTemplate($format, TemplateFormat::AoXml, $tokens);
	}

	/** Check if $uid has logged in too long ago and un-track if so  */
	private function untrackIfTooOld(int $uid, int $age): void {
		if ($age <= $this->trackerAutoUntrack) {
			return;
		}
		$this->logger->notice("UID {uid} hasn't logged in for {duration} - untracking", [
			'uid' => $uid,
			'duration' => Util::unixtimeToReadable($age),
		]);
		$deleted = $this->db->table(TrackedUser::getTable())
			->where('uid', $uid)
			->delete();
		if ($deleted) {
			$this->buddylistManager->removeId($uid, static::REASON_TRACKER);
			$this->db->table(Tracking::getTable())->where('uid', $uid)->delete();
		}
	}

	private function updateRosterForOrg(?Guild $org): void {
		// Check if JSON file was downloaded properly
		if ($org === null) {
			throw new Exception('Error downloading the guild roster JSON file');
		}

		if (count($org->members) === 0) {
			$this->logger->error('The organisation {org_name} has no members. Not changing its roster', [
				'org_name' => $org->orgname,
			]);
			return;
		}

		// Save the current members in a hash for easy access
		$oldMembers = $this->db->table(TrackingOrgMember::getTable())
			->where('org_id', $org->guild_id)
			->asObj(TrackingOrgMember::class)
			->keyByInt('uid');
		$this->db->awaitBeginTransaction();
		$toInsert = [];
		$toInit = [];
		try {
			foreach ($org->members as $member) {
				$oldMember = $oldMembers->get($member->charid);
				if (isset($oldMember) && $oldMember->name === $member->name) {
					$oldMembers->remove((string)$oldMember->uid);
					continue;
				}
				if (isset($oldMember)) {
					$this->db->table(TrackingOrgMember::getTable())
						->where('uid', $oldMember->uid)
						->update(['name' => $member->name]);
					$oldMembers->remove((string)$oldMember->uid);
				} else {
					$toInsert []= [
						'org_id' => $org->guild_id,
						'uid' => $member->charid,
						'name' => $member->name,
					];
					$toInit []= [
						'id' => Uuid::uuid7(),
						'uid' => $member->charid,
						'dt' => time(),
						'event' => 'logoff',
					];
				}
			}
			if (count($toInsert)) {
				$maxBuddies = $this->chatBot->getBuddyListSize();
				$numBuddies = $this->buddylistManager->getUsedBuddySlots();
				if (count($toInsert) + $numBuddies > $maxBuddies) {
					$this->db->rollback();
					$this->db->table(TrackingOrg::getTable())->where('org_id', $org->guild_id)->delete();
					throw new Exception(
						'You cannot add ' . count($toInsert) . ' more '.
						'characters to the tracking list, you only have '.
						($maxBuddies - $numBuddies) . ' slots left. Please '.
						'install aochatproxy, or add more characters to your '.
						'existing configuration.'
					);
				}
				$this->logger->info('Adding {count} new orgmember(s) of {orgname} to tracker', [
					'count' => count($toInsert),
					'orgname' => $org->orgname,
				]);
				$this->db->table(TrackingOrgMember::getTable())
					->chunkInsert($toInsert);
				$this->db->table(Tracking::getTable())
					->chunkInsert($toInit);
				foreach ($toInsert as $buddy) {
					$this->logger->info('Adding {name} ({uid}) to tracker', [
						'name' => $buddy['name'],
						'uid' => $buddy['uid'],
					]);
					$this->chatBot->cacheUidNameMapping($buddy['name'], $buddy['uid']);
					$this->buddylistManager->addId($buddy['uid'], static::REASON_ORG_TRACKER);
				}
			}
			$this->logger->info('Removing {count} ex orgmember(s) of {orgname} from tracker', [
				'count' => $oldMembers->count(),
				'orgname' => $org->orgname,
			]);
			$oldMembers->each(function (TrackingOrgMember $exMember): void {
				$this->logger->info('Removing {name} ({uid}) from tracker', [
					'name' => $exMember->name,
					'uid' => $exMember->uid,
				]);
				$this->buddylistManager->removeId($exMember->uid, static::REASON_ORG_TRACKER);
				$this->db->table(TrackingOrgMember::getTable())
					->where('uid', $exMember->uid)
					->where('org_id', $exMember->org_id)
					->delete();
			});
		} catch (Throwable $e) {
			$this->db->rollback();
			throw new Exception("Error adding org members for {$org->orgname}: " . $e->getMessage(), 0, $e);
		}
		$this->db->commit();
	}

	/**
	 * @param Collection<int,OnlineTrackedUser> $data
	 * @param array<string,list<string>>        $filters
	 *
	 * @return Collection<int,OnlineTrackedUser>
	 */
	private function filterOnlineList(Collection $data, array $filters): Collection {
		if (isset($filters['profession'])) {
			$professions = [];
			foreach ($filters['profession'] as $prof) {
				$professions []= Profession::fromName($prof)->value;
			}
			$data = $data->whereIn('profession', $professions);
		}
		if (isset($filters['faction'])) {
			$factions = [];
			foreach ($filters['faction'] as $faction) {
				$factions []= Faction::fromName($faction)->value;
			}
			$data = $data->whereIn('faction', $factions);
		}
		if (isset($filters['titleLevelRange'])) {
			$filters['levelRange'] ??= [];
			foreach ($filters['titleLevelRange'] as $range) {
				$from = TitleLevel::from((int)substr($range, 2, 1))->toLevelRange();
				$to = TitleLevel::from((int)substr($range, 4, 1))->toLevelRange();
				$filters['levelRange'] []= "{$from->min}-{$to->max}";
			}
		}
		if (isset($filters['titleLevel'])) {
			$filters['levelRange'] ??= [];
			foreach ($filters['titleLevel'] as $tl) {
				$range = TitleLevel::from((int)substr($tl, 2))->toLevelRange();
				$filters['levelRange'] []= "{$range->min}-{$range->max}";
			}
		}
		if (isset($filters['level'])) {
			$filters['levelRange'] ??= [];
			foreach ($filters['level'] as $level) {
				$filters['levelRange'] []= "{$level}-{$level}";
			}
		}
		if (isset($filters['levelRange'])) {
			$ranges = [];
			foreach ($filters['levelRange'] as $range) {
				[$min, $max] = Safe::pregSplit("/\s*-\s*/", $range);
				$ranges []= [strlen($min) ? (int)$min : 1, strlen($max) ? (int)$max : 220];
			}
			$data = $data->filter(static function (OnlineTrackedUser $user) use ($ranges): bool {
				if (!isset($user->level)) {
					return true;
				}
				foreach ($ranges as $range) {
					if ($user->level >= $range[0] && $user->level <= $range[1]) {
						return true;
					}
				}
				return false;
			});
		}
		return $data;
	}

	private static function noSuchCharacter(string $name): InlineContent {
		return B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name);
	}

	/** Whether a character logged on or off, in color */
	private static function renderEvent(?string $event, string $unknown): InlineContent {
		return match ($event) {
			'logon' => B::on('logon'),
			'logoff' => B::off('logoff'),
			default => B::grey($unknown),
		};
	}

	/** The link to hide a character from the online list, or to show them again */
	private static function hideLink(int $uid, bool $hidden): InlineContent {
		return $hidden
			? B::cmd("track unhide {$uid}", 'unhide')
			: B::cmd("track hide {$uid}", 'hide');
	}

	/** The icon of a profession, or a question mark if it is unknown */
	private static function profIcon(?Profession $profession): InlineContent {
		$number = $profession?->toNumber();
		$icon = isset($number) ? B::img("tdb:GFX_GUI_ICON_PROFESSION_{$number}") : null;
		return $icon ?? B::text('?');
	}
}
