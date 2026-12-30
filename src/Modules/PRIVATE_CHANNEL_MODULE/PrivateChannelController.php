<?php declare(strict_types=1);

namespace Nadybot\Modules\PRIVATE_CHANNEL_MODULE;

use Amp\File\FilesystemException;
use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Node\Align;
use AO\{Package, Utils};
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Regexp,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	AuditAction,
	BuddylistManager,
	CmdContext,
	Collection,
	CommandAlias,
	Config\BotConfig,
	DB,
	DBSchema\Audit,
	DBSchema\LastOnline,
	DBSchema\Member,
	DBSchema\Player,
	EventManager,
	Events\ConnectEvent,
	Events\JoinMyPrivEvent,
	Events\LeaveMyPrivEvent,
	Events\LogonEvent,
	Events\SyncEvent,
	Exceptions\UserException,
	Markup,
	Markup\DocumentFiles,
	Markup\StoredText,
	MessageHub,
	ModuleInstance,
	Modules\ALTS\AltInfo,
	Modules\ALTS\AltsController,
	Modules\BAN\BanController,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Modules\PREFERENCES\Preferences,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PDuration,
	Registry,
	Routing\Character,
	Routing\Events\Base,
	Routing\Events\Online,
	Routing\RoutableEvent,
	Routing\Source,
	Safe,
	SettingManager,
	Text,
	Types\AccessLevel,
	Types\AccessLevelProvider,
	Types\Profession,
	Types\SettingMode,
};
use Nadybot\Core\SettingHandlers\ColorSettingHandler;
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Modules\{
	GUILD_MODULE\GuildController,
	ONLINE_MODULE\OfflineEvent,
	ONLINE_MODULE\OnlineController,
	ONLINE_MODULE\OnlineEvent,
	ONLINE_MODULE\OnlinePlayer,
	RAID_MODULE\RaidController,
	RAID_MODULE\RaidRankController,
	WEBSERVER_MODULE\StatsController,
};
use Psr\Log\LoggerInterface;

use Revolt\EventLoop;
use stdClass;
use Throwable;

/**
 * @author Tyrence (RK2)
 * @author Mindrila (RK1)
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'members',
		accessLevel: AccessLevel::Member,
		description: 'Member list',
		alias: 'member',
	),
	NCA\DefineCommand(
		command: 'members inactive',
		accessLevel: AccessLevel::Guild,
		description: "List members who haven't logged in for some time",
	),
	NCA\DefineCommand(
		command: 'members add/remove',
		accessLevel: AccessLevel::Guild,
		description: 'Adds or removes a player to/from the members list',
	),
	NCA\DefineCommand(
		command: 'invite',
		accessLevel: AccessLevel::Guild,
		description: 'Invite players to the private channel',
		alias: 'inviteuser'
	),
	NCA\DefineCommand(
		command: 'kick',
		accessLevel: AccessLevel::Guild,
		description: 'Kick players from the private channel',
		alias: 'kickuser'
	),
	NCA\DefineCommand(
		command: 'autoinvite',
		accessLevel: AccessLevel::Member,
		description: 'Enable or disable autoinvite',
	),
	NCA\DefineCommand(
		command: 'count',
		accessLevel: AccessLevel::Guest,
		description: 'Shows how many characters are in the private channel',
	),
	NCA\DefineCommand(
		command: 'kickall',
		accessLevel: AccessLevel::Guild,
		description: 'Kicks all from the private channel',
	),
	NCA\DefineCommand(
		command: 'join',
		accessLevel: AccessLevel::Member,
		description: 'Join command for characters who want to join the private channel',
	),
	NCA\DefineCommand(
		command: 'leave',
		accessLevel: AccessLevel::All,
		description: 'Leave command for characters in private channel',
	),
	NCA\DefineCommand(
		command: 'lock',
		accessLevel: AccessLevel::Superadmin,
		description: 'Kick everyone and lock the private channel',
	),
	NCA\DefineCommand(
		command: 'unlock',
		accessLevel: AccessLevel::Superadmin,
		description: 'Allow people to join the private channel again',
	),
	NCA\DefineCommand(
		command: 'lastonline',
		accessLevel: AccessLevel::Member,
		description: 'Shows the last logon-times of a character',
	),

	NCA\EmitsMessages(Source::SYSTEM, 'lock-reminder')
]
class PrivateChannelController extends ModuleInstance implements AccessLevelProvider {
	/** Automatically add player as member when they join */
	#[NCA\Setting\Boolean]
	public bool $addMemberOnJoin = false;

	/** Enable auto-invite for new members by default */
	#[NCA\Setting\Boolean]
	public bool $autoinviteDefault = true;

	/** Show profs with 0 people in '<symbol>count profs' */
	#[NCA\Setting\Boolean]
	public bool $countEmptyProfs = true;

	/** Faction allowed on the bot - auto-ban everything else */
	#[NCA\Setting\Options(options: [
		'all', 'Omni', 'Neutral', 'Clan', 'not Omni', 'not Neutral', 'not Clan',
	])]
	public string $onlyAllowFaction = 'all';

	/** Message when someone joins the private channel */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{whois} has joined {channel-name}. {alt-of}',
			'{whois} has joined {channel-name}. {alt-list}',
			'{c-name}{?main: ({main})}{?level: - {c-level}/{c-ai-level} {short-prof}} has joined.',
			'{c-name}{?nick: ({c-nick})}{!nick:{?main: ({main})}}{?level: - {c-level}/{c-ai-level} {short-prof}} has joined.',
			'<on>+</on> {c-name}{?main: ({main})}{?level: - {c-level}/{c-ai-level} {short-prof}}{?org: - {org-rank} of {c-org}}{?admin-level: :: {c-admin-level}}',
			'<on>+</on> {c-name}{?nick: ({c-nick})}{!nick:{?main: ({main})}}{?level: - {c-level}/{c-ai-level} {short-prof}}{?org: - {org-rank} of {c-org}}{?admin-level: :: {c-admin-level}}',
			'{name}{?level: :: {c-level}/{c-ai-level} {short-prof}}{?org: :: {c-org}} joined us{?admin-level: :: {c-admin-level}}{?main: :: {c-main}}',
			'{c-name}{?level: ({c-level}/{c-ai-level} {c-faction} {c-profession}{?org:, <strong>{org}</strong>})} has joined <myname/>{?main: (alt of {main})}',
		],
		help: 'priv_join_message.aoxml'
	)]
	public string $privJoinMessage = '{whois} has joined {channel-name}. {alt-list}';

	/** Message when someone leaves the private channel */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-name} has left {channel-name}.',
			'{c-name}{?main: ({main})} has left {channel-name}.',
			'<off>-</off> {c-name}{?main: ({main})}{?level: - {c-level}/{c-ai-level} {short-prof}}{?org: - {org-rank} of {c-org}}{?admin-level: :: {c-admin-level}}',
		],
		help: 'priv_join_message.aoxml'
	)]
	public string $privLeaveMessage = '{c-name} has left {channel-name}.';

	/** Should the bot allow inviting banned characters? */
	#[NCA\Setting\Boolean]
	public bool $inviteBannedChars = false;

	/** Message to send when welcoming new members */
	#[NCA\Setting\Template(
		options: [
			'<link>Welcome to <myname/></link>!',
			'Welcome to <myname/>! Here is some <link>information to get you started</link>.',
		],
		help: 'welcome_msg.aoxml',
		exampleValues: [],
		format: TemplateFormat::AoXml,
	)]
	public string $welcomeMsgString = '<link>Welcome to <myname/></link>!';

	/** Minimum rank allowed to join private channel during a lock */
	#[NCA\Setting\Rank(accessLevel: AccessLevel::Superadmin)]
	public AccessLevel $lockMinrank = AccessLevel::Superadmin;

	/** If set, the private channel is currently locked for this reason, stored as AoXML */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $lockReason = '';

	/** @var array<string,Member> */
	protected array $members = [];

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
	private Preferences $preferences;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private GuildController $guildController;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private DocumentFiles $files;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private BanController $banController;

	#[NCA\Inject]
	private OnlineController $onlineController;

	#[NCA\Inject]
	private StatsController $statsController;

	#[NCA\Inject]
	private RaidRankController $raidRankController;

	#[NCA\Inject]
	private RaidController $raidController;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Setup]
	public function setup(): void {
		$this->accessManager->registerProvider($this);
		$this->commandAlias->register(
			$this->moduleName,
			'members add',
			'adduser'
		);
		$this->commandAlias->register(
			$this->moduleName,
			'members del',
			'deluser'
		);
		$this->commandAlias->register(
			$this->moduleName,
			'members del',
			'remuser'
		);
		$lockStats = new PrivLockStats();
		Registry::injectDependencies($lockStats);
		$this->statsController->registerProvider($lockStats, 'states');
		$this->cacheMembers();
	}

	public function cacheMembers(): void {
		$this->members = $this->db->table(Member::getTable())
			->asObj(Member::class)
			->keyByString('name')
			->toArray();
	}

	/** @return array<string,Member> */
	public function getMembers(): array {
		return $this->members;
	}

	public function getSingleAccessLevel(string $sender): ?AccessLevel {
		$isMember = isset($this->members[$sender]);
		if ($isMember) {
			return AccessLevel::Member;
		}
		if ($this->chatBot->inChatlist($sender)) {
			return AccessLevel::Guest;
		}
		return null;
	}

	#[NCA\SettingChangeHandler('welcome_msg_string')]
	public function validateWelcomeMsg(string $setting, string $old, string $new): void {
		if (!Safe::pregMatches('|<link>.+?</link>|', $new)) {
			throw new UserException(
				B::format(
					'Your message must contain a block of {tags} which will '.
					'then be a popup with the actual welcome message. The link text sits between '.
					'the tags, e.g. {example}.',
					tags: B::strong('<link></link>'),
					example: B::strong('<link>click me</link>'),
				)
			);
		}
		if (substr_count($new, '<link>') > 1 || substr_count($new, '</link>') > 1) {
			throw new UserException(
				B::format('Your message can only contain a single block of {tags}.', tags: B::strong('<link></link>'))
			);
		}
		[$template, $label] = self::splitWelcomeMsg($new);
		if ($this->markup->parseValid($template) === null
			|| $this->markup->parseValid($label) === null
			|| $this->markup->inlineAoXml($label) === null
		) {
			throw new UserException('Your text seems to be invalid AoXML.');
		}
	}

	/** Show who is a member of the bot */
	#[NCA\HandlesCommand('members')]
	#[NCA\Help\Group('private-channel')]
	public function membersCommand(CmdContext $context): void {
		$members = $this->db->table(Member::getTable())
			->orderBy('name')
			->asObj(Member::class);
		$count = $members->count();
		if ($count === 0) {
			$context->reply(B::text('This bot has no members.'));
			return;
		}
		$lines = [];
		foreach ($members as $member) {
			$online = $this->buddylistManager->isOnline($member->name);
			if ($this->chatBot->inChatlist($member->name)) {
				$status = B::on('Online and in channel');
			} elseif ($online === true) {
				$status = B::on('Online');
			} elseif ($online === false) {
				$status = B::off('Offline');
			} else {
				$status = B::orange('Unknown');
			}
			$lines []= B::text($member->name, ' (', $status, ')');
		}
		$window = B::window("Members ({$count})")->add(
			B::section("Members of {$this->config->main->character}")->add(B::join($lines, B::br()))
		);
		$context->reply($window->asDocument());
	}

	/** Show members who have not logged on for a specified amount of time */
	#[NCA\HandlesCommand('members inactive')]
	#[NCA\Help\Group('private-channel')]
	public function inactiveMembersCommand(
		CmdContext $context,
		#[Str('inactive')] string $action,
		?PDuration $duration
	): void {
		$duration ??= new PDuration('1y');
		$time = $duration->toSecs();
		if ($time < 1) {
			$context->reply(B::error('You must enter a valid time parameter.'));
			return;
		}

		$members = $this->db->table(Member::getTable())->asObj(Member::class);
		if ($members->isEmpty()) {
			$context->reply(B::text('This bot has no members.'));
			return;
		}

		$durationText = B::duration($time);
		$time = time() - $time;

		/** Main char => information about the char last online of the main */
		$lastOnline = $this->db->table(LastOnline::getTable())
			->orderBy('dt')
			->asObj(LastOnline::class)
			->each(function (LastOnline $member): void {
				$member->main = $this->altsController->getMainOf($member->name);
			})
			->keyByString('main');
		$lastOnline = $lastOnline->filter(function (LastOnline $member, string $main): bool {
			return $this->accessManager->checkSingleAccess($main, AccessLevel::Member);
		});

		$groupedMembers = $members->keyByUsing(function (Member $member): string {
			return $this->altsController->getMainOf($member->name);
		});

		/** @var Collection<int,InactiveMember> */
		$inactiveMembers = $groupedMembers->map(
			static function (Member $member, string $main) use ($lastOnline): InactiveMember {
				return new InactiveMember(
					name: $member->name,
					last_online: $lastOnline->get($main, null),
				);
			}
		)->filter(static function (InactiveMember $member) use ($time): bool {
			return (int)$member->last_online?->dt < $time;
		})->ksort()
		->values();

		if ($inactiveMembers->isEmpty()) {
			$context->reply(B::text('There are no inactive members in the database.'));
			return;
		}

		$section = B::section('Inactive bot members');
		foreach ($inactiveMembers as $inactiveMember) {
			$lastSeen = isset($inactiveMember->last_online)
				? B::text(
					B::strong(B::datetime($inactiveMember->last_online->dt)),
					' on ',
					$inactiveMember->last_online->name,
				)
				: B::strong('never');
			$section->add(
				B::pagebreak(),
				B::p(
					B::text(
						$inactiveMember->name,
						' - last seen: ',
						$lastSeen,
						' [',
						B::cmd('member remall ' . $inactiveMember->name, 'kick'),
						']',
					)
				)
			);
		}
		$window = B::window('Inactive Org Members (' . $inactiveMembers->count() . ')')->add(
			B::p('Members who have not logged on for ', $durationText, '.'),
			$section,
		);
		$context->reply($window->asDocument());
	}

	/**
	 * Make someone a member of this bot
	 * They will get auto-invited after logging in
	 */
	#[NCA\HandlesCommand('members add/remove')]
	#[NCA\Help\Group('private-channel')]
	public function addUserCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter $char
	): void {
		$context->reply($this->addUser($char(), $context->char->name));
	}

	/** Remove someone from the bot's member list */
	#[NCA\HandlesCommand('members add/remove')]
	#[NCA\Help\Group('private-channel')]
	public function remUserCommand(
		CmdContext $context,
		#[Remove] string $action,
		PCharacter $member
	): void {
		$context->reply($this->removeUser($member(), $context->char->name, typedName: true));
	}

	/** Remove someone and all their alts from the bot's member list */
	#[NCA\HandlesCommand('members add/remove')]
	#[NCA\Help\Group('private-channel')]
	public function remallUserCommand(
		CmdContext $context,
		#[Str('remall', 'delall')] string $action,
		PCharacter $member
	): void {
		$main = $this->altsController->getMainOf($member());
		$alts = $this->altsController->getAltsOf($main);
		$list = B::ul();
		foreach ($alts as $alt) {
			$list->addItem($this->removeUser($alt, $context->char->name));
		}

		$context->reply(
			B::window('Removed alts of ' . $main . ' (' . count($alts) . ')')
				->add(B::section('Alts of ' . $main)->add($list))
				->asDocument()
		);
	}

	/**
	 * Invite someone to the bot's private channel. This won't make
	 * them a member, but they will have access level 'guest'
	 */
	#[NCA\HandlesCommand('invite')]
	#[NCA\Help\Group('private-channel')]
	public function inviteCommand(CmdContext $context, PCharacter $char): void {
		$name = $char();
		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name));
			return;
		}
		if ($this->config->main->character === $name) {
			$context->reply(B::formatError('You cannot invite the bot to its own private channel.'));
			return;
		}
		if ($this->chatBot->inChatlist($name)) {
			$context->reply(B::formatError('<kbd>{name}</kbd> is already in the private channel.', name: $name));
			return;
		}
		if ($this->isLockedFor($context->char->name)) {
			$context->reply(B::formatError(
				'The private channel is currently <off>locked</off>: {reason}',
				reason: StoredText::display($this->markup, $this->lockReason),
			));
			return;
		}
		if (!$this->inviteBannedChars && ($this->banController->isOnBanlist($uid))) {
			$context->reply(B::formatError(
				'<kbd>{name}</kbd> is banned from <strong>{myname}</strong>.',
				name: $name,
				myname: B::myname(),
			));
			return;
		}
		$this->inviteChar($name);
		$audit = new Audit(
			actor: $context->char->name,
			actee: $name,
			action: AuditAction::Invite,
		);
		$this->accessManager->addAudit($audit);
		$this->chatBot->sendMassTell(B::format(
			'You have been invited to the {myname} channel by {name}.',
			myname: B::strong(B::myname()),
			name: B::strong($context->char->name),
		), $name);

		$context->reply(B::formatSuccess('Invited <kbd>{name}</kbd> to this channel.', name: $name));
	}

	/**
	 * Kick someone off the bot's private channel. This won't remove
	 * their membership status (if any)
	 */
	#[NCA\HandlesCommand('kick')]
	#[NCA\Help\Group('private-channel')]
	public function kickCommand(CmdContext $context, PCharacter $char, ?InlineContent $reason): void {
		$name = $char();
		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			$msg = B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name);
		} elseif (!$this->chatBot->inChatlist($name)) {
			$msg = B::formatError('Character <kbd>{name}</kbd> is not in the private channel.', name: $name);
		} else {
			if ($this->accessManager->compareCharacterAccessLevels($context->char->name, $name) > 0) {
				$msg = B::format(
					'{name} has been kicked from the private channel{reason}',
					name: B::strong($name),
					reason: isset($reason) ? B::text(': ', B::strong($reason)) : '.',
				);
				$this->chatBot->sendPrivate($msg);
				$this->kickChar($name);
				$audit = new Audit(
					actor: $context->char->name,
					actee: $name,
					action: AuditAction::Kick,
					value: isset($reason) ? $this->markup->plain($reason) : null,
				);
				$this->accessManager->addAudit($audit);
			} else {
				$msg = B::formatError(
					'You do not have the required access level to kick <kbd>{name}</kbd>.',
					name: $name
				);
			}
		}
		if ($context->isDM()) {
			$context->reply($msg);
		}
	}

	/** Change your auto invite preference */
	#[NCA\HandlesCommand('autoinvite')]
	public function autoInviteCommand(CmdContext $context, bool $status): void {
		if ($status) {
			$onOrOff = 1;
			$this->buddylistManager->addName($context->char->name, 'member');
		} else {
			$onOrOff = 0;
		}

		if (!$this->db->table(Member::getTable())->where('name', $context->char->name)->exists()) {
			$memberObj = new Member(
				name: $context->char->name,
				added_by: $context->char->name,
				autoinv: $onOrOff,
			);
			$this->db->insert($memberObj);
			$this->members[$context->char->name] = $memberObj;
			$msg = B::formatSuccess(
				'You have been added as a member of this bot. '.
				'Use {syntax} to control your auto invite preference.',
				syntax: B::strong(B::symbol(), 'autoinvite'),
			);
			$event = new MemberAddEvent(sender: $context->char->name);
			$this->eventManager->dispatch($event);
		} else {
			$this->db->table(Member::getTable())
				->where('name', $context->char->name)
				->update(['autoinv' => $onOrOff]);
			$msg = B::formatSuccess('Your auto invite preference has been updated.');
		}

		$context->reply($msg);
	}

	/** Show how many people are in the private channel, grouped by level */
	#[NCA\HandlesCommand('count')]
	public function countLevelCommand(
		CmdContext $context,
		#[Str('raid')] ?string $raidOnly,
		#[Regexp('levels?|lvls?', example: 'lvl')] string $action
	): void {
		$tl1 = 0;
		$tl2 = 0;
		$tl3 = 0;
		$tl4 = 0;
		$tl5 = 0;
		$tl6 = 0;
		$tl7 = 0;

		$chars = $this->onlineController->getPlayers('priv', $this->config->main->character);
		if (isset($raidOnly)) {
			try {
				$chars = $this->filterRaid($chars);
			} catch (NoRaidException) {
				$context->reply(B::error(RaidController::ERR_NO_RAID));
				return;
			}
		}
		$numonline = count($chars);
		foreach ($chars as $char) {
			if (!isset($char->level)) {
				continue;
			}
			if ($char->level > 1 && $char->level <= 14) {
				$tl1++;
			} elseif ($char->level <= 49) {
				$tl2++;
			} elseif ($char->level <= 99) {
				$tl3++;
			} elseif ($char->level <= 149) {
				$tl4++;
			} elseif ($char->level <= 189) {
				$tl5++;
			} elseif ($char->level <= 204) {
				$tl6++;
			} else {
				$tl7++;
			}
		}
		$context->reply(B::format(
			'<strong>{n}</strong> in total: '.
			'TL1: <strong>{tl1}</strong>, '.
			'TL2: <strong>{tl2}</strong>, '.
			'TL3: <strong>{tl3}</strong>, '.
			'TL4: <strong>{tl4}</strong>, '.
			'TL5: <strong>{tl5}</strong>, '.
			'TL6: <strong>{tl6}</strong>, '.
			'TL7: <strong>{tl7}</strong>',
			n: $numonline,
			tl1: $tl1,
			tl2: $tl2,
			tl3: $tl3,
			tl4: $tl4,
			tl5: $tl5,
			tl6: $tl6,
			tl7: $tl7,
		));
	}

	/** Show how many people are in the private channel, grouped by profession */
	#[NCA\HandlesCommand('count')]
	public function countProfessionCommand(
		CmdContext $context,
		#[Str('raid')] ?string $raidOnly,
		#[Regexp('all|profs?', example: 'profs')] string $action
	): void {
		$chars = $this->onlineController->getPlayers('priv', $this->config->main->character);
		if (isset($raidOnly)) {
			try {
				$chars = $this->filterRaid($chars);
			} catch (NoRaidException) {
				$context->reply(B::error(RaidController::ERR_NO_RAID));
				return;
			}
		}
		$chars = new Collection($chars);

		$online = $chars->countByUsing(
			static function (OnlinePlayer $player): string {
				return $player->profession->value ?? '';
			}
		)->toArray();
		$numOnline = $chars->count();
		if (!$this->countEmptyProfs && !$numOnline) {
			$context->reply(B::format('<strong>0</strong> in total.'));
			return;
		}
		$parts = [];
		foreach (Profession::cases() as $prof) {
			$count = $online[$prof->value] ?? 0;
			if ($count === 0 && !$this->countEmptyProfs) {
				continue;
			}
			$parts []= B::text(B::strong((string)$count), ' ', $prof->short());
		}

		$context->reply(B::text(
			B::strong((string)$numOnline),
			' in total: ',
			B::join($parts, ', '),
		));
	}

	/** Show how many people are in the private channel, grouped by organization */
	#[NCA\HandlesCommand('count')]
	public function countOrganizationCommand(
		CmdContext $context,
		#[Str('raid')] ?string $raidOnly,
		#[Regexp('orgs?', example: 'orgs')] string $action
	): void {
		$online = $this->onlineController->getPlayers('priv', $this->config->main->character);
		if (isset($raidOnly)) {
			try {
				$online = $this->filterRaid($online);
			} catch (NoRaidException) {
				$context->reply(B::error(RaidController::ERR_NO_RAID));
				return;
			}
		}
		$online = new Collection($online);

		if ($online->isEmpty()) {
			$msg = 'No characters in channel.';
			if (isset($raidOnly)) {
				$msg = 'No characters in the raid.';
			}
			$context->reply($msg);
			return;
		}

		/** @var Collection<string,Collection<int,OnlinePlayer>> */
		$byOrg = $online->groupByString('guild');

		/** @var Collection<string,OrgCount> */
		$orgStats = $byOrg->map(static function (Collection $chars, string $orgName): OrgCount {
			return new OrgCount(
				avgLevel: $chars->avg('level') ?? 0,
				numPlayers: $chars->count(),
				orgName: strlen($orgName) ? $orgName : null,
			);
		});
		$orgStats = $orgStats->flatten()->sortByDesc('avgLevel')->sortByDesc('numPlayers');

		/** @var Collection<int,OrgCount> $orgStats */

		$table = B::table(border: false);
		foreach ($orgStats as $org) {
			$percent = (int)round($org->numPlayers * 100 / $online->count(), 0);
			$avgLevel = round($org->avgLevel, 1);
			$guild = $org->orgName ?? '(none)';
			$table->addRow(
				B::td($percent . '%', align: Align::Right),
				B::text(B::strong($guild), ' - ', $org->numPlayers, ' member(s), average level ', $avgLevel),
			);
		}
		$window = B::window('Organizations (' . $orgStats->count() . ')')->add(
			B::section('Org statistics', $table)
		);
		$context->reply($window->asDocument());
	}

	/** Show how many people are in the private channel of a given profession */
	#[NCA\HandlesCommand('count')]
	public function countCommand(
		CmdContext $context,
		#[Str('raid')] ?string $raidOnly,
		string $profession
	): void {
		try {
			$prof = Profession::fromName($profession);
		} catch (Throwable) {
			$msg = B::formatError(
				'Please choose one of these professions: {professions}',
				professions: Text::enumerateOr(...[...Profession::shortNames(), 'all']),
			);
			$context->reply($msg);
			return;
		}

		$data = (new Collection($this->onlineController->getPlayers('priv', $this->config->main->character)))
			->where('profession', $prof);
		if (isset($raidOnly)) {
			try {
				$data = $this->filterRaid($data->toArray());
			} catch (NoRaidException) {
				$context->reply(B::error(RaidController::ERR_NO_RAID));
				return;
			}
			$data = new Collection($data);
		}
		$numOnline = $data->count();
		if ($numOnline === 0) {
			$context->reply(B::format('<strong>{n}</strong> {prof}s.', n: $numOnline, prof: $prof->value));
			return;
		}
		$msg = B::text(B::strong((string)$numOnline), ' ', $prof->value, ':');

		foreach ($data as $row) {
			/** @var OnlinePlayer $row */
			if ($row->afk !== '') {
				$afk = B::text(' ', B::red('*AFK*'));
			} else {
				$afk = null;
			}
			$msg = B::text($msg, ' [', B::strong($row->name), ' - ', $row->level, $afk, ']');
		}
		$context->reply($msg);
	}

	/** Immediately kick everyone off the bot's private channel */
	#[NCA\HandlesCommand('kickall')]
	public function kickallNowCommand(CmdContext $context, #[Str('now')] string $action): void {
		$this->chatBot->sendPackage(
			package: new Package\Out\PrivateChannelKickAll()
		);
	}

	/** Kick everyone off the bot's private channel after 10 seconds */
	#[NCA\HandlesCommand('kickall')]
	public function kickallCommand(CmdContext $context): void {
		$this->chatBot->sendPrivate(B::format(
			'Everyone will be kicked from this channel in 10 seconds. [by {name}]',
			name: B::strong($context->char->name),
		));
		EventLoop::delay(10, function (string $callbackId): void {
			$this->chatBot->sendPackage(
				package: new Package\Out\PrivateChannelKickAll()
			);
		});
	}

	/** Join this bot's private channel (if you have the permission) */
	#[NCA\HandlesCommand('join')]
	#[NCA\Help\Group('private-channel')]
	public function joinCommand(CmdContext $context): void {
		if ($this->isLockedFor($context->char->name)) {
			$context->reply(B::formatError(
				'The private channel is currently <off>locked</off>: {reason}',
				reason: StoredText::display($this->markup, $this->lockReason),
			));
			return;
		}
		if ($this->chatBot->inChatlist($context->char->name)) {
			$context->reply(B::formatError('You are already in the private channel.'));
			return;
		}
		$this->inviteChar($context->char->name);
		if (!$this->addMemberOnJoin) {
			return;
		}
		if ($this->db->table(Member::getTable())->where('name', $context->char->name)->exists()) {
			return;
		}
		$autoInvite = $this->autoinviteDefault;
		$memberObj = new Member(
			name: $context->char->name,
			added_by: $context->char->name,
			autoinv: $autoInvite ? 1 : 0,
		);
		$this->db->insert($memberObj);
		$this->members[$context->char->name] = $memberObj;
		$msg = B::formatSuccess(
			'You have been added as a member of this bot. '.
			'Use {syntax} to control your auto invite preference.',
			syntax: B::strong(B::symbol(), 'autoinvite'),
		);
		$event = new MemberAddEvent(sender: $context->char->name);
		$this->eventManager->dispatch($event);
		$context->reply($msg);
	}

	/** Leave this bot's private channel */
	#[NCA\HandlesCommand('leave')]
	#[NCA\Help\Group('private-channel')]
	public function leaveCommand(CmdContext $context): void {
		$this->kickChar($context->char->name);
	}

	/**
	 * Lock the private channel, forbidding anyone to join
	 *
	 * Locking the private channel is persistent across bot restarts
	 */
	#[NCA\HandlesCommand('lock')]
	#[NCA\Help\Group('lock')]
	public function lockCommand(CmdContext $context, InlineContent $reason): bool {
		$reason = StoredText::fromContent($reason);
		if (!strlen($reason)) {
			return false;
		}
		if (strlen($this->lockReason)) {
			$this->settingManager->save('lock_reason', $reason);
			$context->reply(B::formatSuccess('Lock reason changed.'));
			return true;
		}
		$this->settingManager->save('lock_reason', $reason);
		$this->chatBot->sendPrivate(B::format(
			'The private chat has been <off>locked</off> by {name}: {reason}',
			name: B::strong($context->char->name),
			reason: StoredText::display($this->markup, $this->lockReason),
		));
		foreach ($this->chatBot->getChatlist() as $char => $online) {
			$alChar = $this->accessManager->getAccessLevelForCharacter($char);
			if ($alChar->lowerThan($this->lockMinrank)) {
				$this->kickChar($char);
			}
		}
		$context->reply(B::formatSuccess(
			'You <off>locked</off> the private channel: {reason}',
			reason: StoredText::display($this->markup, $this->lockReason),
		));
		$audit = new Audit(
			actor: $context->char->name,
			action: AuditAction::Lock,
			value: StoredText::plain($this->lockReason),
		);
		$this->accessManager->addAudit($audit);
		return true;
	}

	/** Open the private channel again */
	#[NCA\HandlesCommand('unlock')]
	#[NCA\Help\Group('lock')]
	public function unlockCommand(CmdContext $context): void {
		if (!$this->isLocked()) {
			$context->reply(B::formatError('The private channel is currently not locked.'));
			return;
		}
		$this->settingManager->save('lock_reason', '');
		$this->chatBot->sendPrivate(B::format('The private chat is now <on>open</on> again.'));
		$context->reply(B::formatSuccess('You <on>unlocked</on> the private channel.'));
		$audit = new Audit(
			actor: $context->char->name,
			action: AuditAction::Unlock,
		);
		$this->accessManager->addAudit($audit);
	}

	/** Send reminder if the private channel is locked */
	#[NCA\Timer(interval: '5m')]
	public function remindOfLock(): void {
		if (!$this->isLocked()) {
			return;
		}
		$msg = $this->markup->routableMessage(
			B::format('Reminder: the private channel is currently <off>locked</off>!')
		);
		$msg->prependPath(new Source(Source::SYSTEM, 'lock-reminder'));
		$this->messageHub->handle($msg);
	}

	/** Adds all members as buddies */
	#[NCA\HandlesEvent]
	public function connectEvent(ConnectEvent $eventObj): void {
		$this->db->table(Member::getTable())
			->asObj(Member::class)
			->each(function (Member $member): void {
				$this->buddylistManager->addName($member->name, 'member');
			});
	}

	/** Auto-invite members on logon */
	#[NCA\HandlesEvent]
	public function logonAutoinviteEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;

		$data = $this->db->table(Member::getTable())
			->where('name', $sender)
			->where('autoinv', 1)
			->asObj(Member::class);
		if ($data->isEmpty()) {
			return;
		}
		$uid = $this->chatBot->getUid($eventObj->sender);
		if ($uid === null) {
			return;
		}
		if ($this->isLockedFor($sender)) {
			return;
		}
		if ($this->banController->isOnBanlist($uid)) {
			return;
		}
		$myname = B::strong(B::myname());
		$channelName = B::text('the ', $myname, ' channel');
		if ($this->chatBot->guildChannelStatus === false) {
			$channelName = $myname;
		}
		$msg = B::format(
			'You have been auto invited to {channel}. '.
			'Use {syntax} to control your auto invite preference.',
			channel: $channelName,
			syntax: B::strong(B::symbol(), 'autoinvite'),
		);
		$this->inviteChar($uid);
		$this->chatBot->sendMassTell($msg, $sender);
	}

	public function getLogonMessage(string $player): ?InlineContent {
		if (!$this->guildController->canShowLogonMessageForChar($player)) {
			return null;
		}
		$altInfo = $this->altsController->getAltInfo($player);
		$whois = $this->playerManager->byName($player);
		return $this->getLogonMessageForPlayer($whois, $player, $altInfo);
	}

	public function dispatchRoutableEvent(Base|SyncEvent|stdClass $event): void {
		$label = null;
		if (strlen($this->config->general->orgName)) {
			$label = 'Guest';
		}
		$re = new RoutableEvent(
			type: RoutableEvent::TYPE_EVENT,
			data: $event,
			path: [new Source(Source::PRIV, $this->config->main->character, $label)],
		);
		$this->messageHub->handle($re);
	}

	/** Displays a message when a character joins the private channel */
	#[NCA\HandlesEvent]
	public function joinPrivateChannelMessageEvent(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;

		$msg = $this->getLogonMessage($sender);
		if (!isset($msg)) {
			return;
		}
		$uid = $this->chatBot->getUid($sender);
		$eMain = $this->altsController->getMainOf($sender);
		$e = new Online(
			char: new Character($sender, $uid),
			main: $eMain,
			online: true,
			message: B::document($msg),
		);
		$this->dispatchRoutableEvent($e);
		$this->chatBot->sendPrivate(message: $msg, disableRelay: true);
		$this->guildController->lastLogonMsgs[$eMain] = time();

		$whois = $this->playerManager->byName($sender);
		if (!isset($whois)) {
			return;
		}
		$player = OnlinePlayer::fromPlayer($whois);
		$player::fromPlayer($whois);
		$player->online = true;
		$altInfo = $this->altsController->getAltInfo($sender);
		$player->pmain = $altInfo->main;
		$event = new OnlineEvent(
			player: $player,
			channel: 'priv',
		);
		$this->eventManager->dispatch($event);
	}

	/** Automatically ban players of unwanted factions when they join the bot */
	#[NCA\HandlesEvent]
	public function autobanOnJoin(JoinMyPrivEvent $eventObj): void {
		$reqFaction = $this->onlyAllowFaction;
		if ($reqFaction === 'all') {
			return;
		}
		$player = $this->playerManager->byName($eventObj->sender);
		$this->autobanUnwantedFactions($player);
	}

	/** Automatically ban players if they are not of the wanted faction */
	public function autobanUnwantedFactions(?Player $whois): void {
		if (!isset($whois)) {
			return;
		}
		$reqFaction = $this->onlyAllowFaction;
		if ($reqFaction === 'all') {
			return;
		}
		// check faction limit
		if (
			in_array($reqFaction, ['Omni', 'Clan', 'Neutral'], true)
			&& $reqFaction === $whois->faction->value
		) {
			return;
		}
		if (in_array($reqFaction, ['not Omni', 'not Clan', 'not Neutral'], true)) {
			$tmp = explode(' ', $reqFaction);
			if ($tmp[1] !== $whois->faction->value) {
				return;
			}
		}
		// Ban
		$faction = $whois->faction->lower();
		$this->banController->add(
			$whois->charid,
			$this->config->main->character,
			null,
			sprintf(
				'Autoban, because %s %s %s',
				$whois->getPronoun(),
				$whois->getIsAre(),
				$faction
			)
		);
		$this->chatBot->sendPrivate(B::format(
			'{name} has been auto-banned. Reason: {faction}.',
			name: B::strong($whois->name),
			faction: B::style($faction, $faction),
		));
		$this->kickChar($whois->name);
		$audit = new Audit(
			actor: $this->config->main->character,
			actee: $whois->name,
			action: AuditAction::Kick,
			value: 'auto-ban',
		);
		$this->accessManager->addAudit($audit);
	}

	public function getLogoffMessage(string $player): ?InlineContent {
		$whois = $this->playerManager->byName($player);
		$altInfo = $this->altsController->getAltInfo($player);
		if (!$this->guildController->canShowLogoffMessageForChar($player)) {
			return null;
		}

		$tokens = $this->getTokensForJoinLeave($player, $whois, $altInfo);
		return $this->markup->renderTemplate($this->privLeaveMessage, TemplateFormat::AoXml, $tokens);
	}

	/** Displays a message when a character leaves the private channel */
	#[NCA\HandlesEvent]
	public function leavePrivateChannelMessageEvent(LeaveMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;

		$msg = $this->getLogoffMessage($sender);

		$event = new OfflineEvent(
			player: $sender,
			channel: 'priv',
		);
		$this->eventManager->dispatch($event);

		$uid = $this->chatBot->getUid($sender);
		$eMain = $this->altsController->getMainOf($sender);
		$e = new Online(
			char: new Character($sender, $uid),
			main: $eMain,
			online: false,
			message: isset($msg) ? B::document($msg) : null,
		);
		$this->dispatchRoutableEvent($e);
		$this->guildController->lastLogoffMsgs[$eMain] = time();
	}

	/** Updates the database when a character joins the private channel */
	#[NCA\HandlesEvent]
	public function joinPrivateChannelRecordEvent(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;
		$this->onlineController->addPlayerToOnlineList(
			$sender,
			$this->config->general->orgName . ' Guests',
			'priv'
		);
	}

	/** Updates the database when a character leaves the private channel */
	#[NCA\HandlesEvent]
	public function leavePrivateChannelRecordEvent(LeaveMyPrivEvent $eventObj): void {
		$this->onlineController->removePlayerFromOnlineList($eventObj->sender, 'priv');
	}

	/** Sends the online list to people as they join the private channel */
	#[NCA\HandlesEvent]
	public function joinPrivateChannelShowOnlineEvent(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;
		$msg = $this->onlineController->getOnlineList();
		$this->chatBot->sendMassTell($msg, $sender);
	}

	/** Send welcome message data/welcome.aoxml or data/welcome.txt to new members */
	#[NCA\HandlesEvent]
	public function sendWelcomeMessage(MemberAddEvent $event): void {
		$welcomeFile = "{$this->config->paths->data}/welcome";
		try {
			$file = $this->files->find($welcomeFile);
			if (!isset($file)) {
				return;
			}
			$content = $this->files->load($file);
		} catch (FilesystemException $e) {
			$this->logger->error('Error reading {file}: {error}', [
				'file' => $file ?? $welcomeFile,
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		}
		$this->chatBot->sendMassTell($this->renderWelcomeMsg($content), $event->sender);
	}

	public function removeUser(string $name, string $sender, bool $typedName=false): InlineContent {
		$name = Utils::normalizeCharacter($name);

		if (!$this->db->table(Member::getTable())->where('name', $name)->delete()) {
			return B::formatError('{name} is not a member of this bot.', name: self::namePiece($name, $typedName));
		}
		unset($this->members[$name]);
		$this->buddylistManager->remove($name, 'member');
		$event = new MemberRemoveEvent(sender: $name);
		$this->eventManager->dispatch($event);
		$audit = new Audit(
			actor: $sender,
			actee: $name,
			action: AuditAction::DelRank,
			value: (string)AccessLevel::Member->toInt(),
		);
		$this->accessManager->addAudit($audit);
		return B::formatSuccess(
			'{name} has been removed as a member of this bot.',
			name: self::namePiece($name, $typedName),
		);
	}

	/** Check if the private channel is currently locked */
	public function isLocked(): bool {
		return strlen($this->lockReason) > 0;
	}

	/** Check if the private channel is currently locked for a character */
	public function isLockedFor(string $sender): bool {
		if (!strlen($this->lockReason)) {
			return false;
		}
		$alSender = $this->accessManager->getAccessLevelForCharacter($sender);
		return $alSender->lowerThan($this->lockMinrank);
	}

	#[NCA\HandlesCommand('lastonline')]
	#[NCA\Help\Group('private-channel')]
	/** Check when a character and their alts were seen online for the last time */
	public function lastOnlineCommand(CmdContext $context, PCharacter $char): void {
		$uid = $this->chatBot->getUid($char());
		if ($uid === null) {
			$context->reply(B::formatError("Character <kbd>{name}</kbd> doesn't exist.", name: (string)$char));
			return;
		}
		$main = $this->altsController->getMainOf($char());

		$lastSeen = $this->db->table(LastOnline::getTable())
			->whereIn('name', $this->altsController->getAltsOf($main))
			->orderByDesc('dt')
			->asObj(LastOnline::class);
		if ($lastSeen->isEmpty()) {
			$context->reply(B::formatError('<kbd>{name}</kbd> has never logged in.', name: (string)$char));
			return;
		}
		$rows = [];
		foreach ($lastSeen as $info) {
			$online = $this->buddylistManager->isOnline($info->name);
			if ($online) {
				$row = B::text(B::strong($info->name), ' is currently ', B::on('online'));
			} else {
				$row = B::text(B::strong($info->name), ' last seen at ', B::datetime($info->dt));
			}
			$rows []= ['online' => $online, 'row' => $row];
		}
		usort($rows, static fn (array $row1, array $row2): int =>
			$row1['online'] === $row2['online'] ? 0 : ($row1['online'] ? -1 : 1));
		$lines = array_map(static fn (array $row): InlineContent => $row['row'], $rows);
		$window = B::window('Last Logon Info for ' . (string)$char)->add(
			B::p(B::join($lines, B::br()))
		);
		$context->reply($window->asDocument());
	}

	/** @return array{"admin-level": ?string, "c-admin-level": ?InlineContent, "access-level": ?string} */
	protected function getRankTokens(string $player): array {
		$tokens = [
			'access-level' => null,
			'admin-level' => null,
			'c-admin-level' => null,
		];
		$alRank = $this->accessManager->getAccessLevelForCharacter($player);
		$alName = $alRank->displayNameUC();
		$colors = $this->onlineController;
		$color = null;
		if ($alRank === AccessLevel::Superadmin) {
			$color = $colors->rankColorSuperadmin;
		} elseif ($alRank === AccessLevel::Admin) {
			$color = $colors->rankColorAdmin;
		} elseif ($alRank === AccessLevel::Mod) {
			$color = $colors->rankColorMod;
		}
		$rankName = $alName;
		if (!isset($color)) {
			$raidRank = $this->raidRankController->getSingleAccessLevel($player);
			if (isset($raidRank)) {
				$color = $colors->rankColorRaid;
				$rankName = $raidRank->displayNameUC();
			}
		}
		if (isset($color)) {
			$tokens['admin-level'] = $alName;
			$tokens['c-admin-level'] = B::color(ColorSettingHandler::hexOf($color) ?? '#FFFFFF', $rankName);
		}
		$tokens['access-level'] = $alName;
		return $tokens;
	}

	/** @return array<string,null|string|int|InlineContent> */
	protected function getTokensForJoinLeave(string $player, ?Player $whois, ?AltInfo $altInfo): array {
		$altInfo ??= $this->altsController->getAltInfo($player);
		$tokens = [
			'name' => $player,
			'c-name' => B::strong($player),
			'first-name' => null,
			'last-name' => null,
			'level' => null,
			'c-level' => null,
			'ai-level' => null,
			'c-ai-level' => null,
			'prof' => null,
			'c-prof' => null,
			'profession' => null,
			'c-profession' => null,
			'org' => null,
			'c-org' => null,
			'org-rank' => null,
			'breed' => null,
			'faction' => null,
			'c-faction' => null,
			'gender' => null,
			'whois' => $player,
			'short-prof' => null,
			'c-short-prof' => null,
		];
		if (isset($whois)) {
			$tokens = array_merge($tokens, $whois->getTokens(), ['name' => $player, 'c-name' => B::strong($player)]);
		}
		$displayNick = $altInfo->getDisplayNick();
		$tokens['channel-name'] = ($this->chatBot->guildChannelStatus === false) ? B::myname() : 'the private channel';
		$tokens['nick'] = $altInfo->getNick();
		$tokens['c-nick'] = isset($displayNick) ? B::strong($displayNick) : null;
		$tokens['main'] = null;
		$tokens['c-main'] = null;
		$tokens['alt-of'] = null;
		$tokens['alt-list'] = null;
		$tokens['logon-msg'] = $this->guildController->userMessage($this->preferences->get($player, 'logon-msg'));
		$tokens['logoff-msg'] = $this->guildController->userMessage($this->preferences->get($player, 'logoff-msg'));
		$tokens = array_merge($tokens, $this->getRankTokens($player));

		if ($altInfo->main !== $player) {
			$tokens['main'] = $altInfo->main;
			$tokens['c-main'] = B::strong($altInfo->main);
			$tokens['c-nick'] ??= $tokens['c-main'];
			$tokens['alt-of'] = B::format('Alt of {main}', main: $tokens['c-nick']);
		}
		if (count($altInfo->getAllValidatedAlts()) > 0) {
			$tokens['alt-list'] = $altInfo->getAltsLink(compact: true);
		}
		return $tokens;
	}

	protected function getLogonMessageForPlayer(?Player $whois, string $player, AltInfo $altInfo): InlineContent {
		$tokens = $this->getTokensForJoinLeave($player, $whois, $altInfo);
		return $this->markup->renderTemplate($this->privJoinMessage, TemplateFormat::AoXml, $tokens);
	}

	/** The welcome message of the settings, with a link that opens the given text */
	private function renderWelcomeMsg(Document $content): Content {
		[$template, $label] = self::splitWelcomeMsg($this->welcomeMsgString);
		if ($label === '') {
			return B::window('Welcome to ' . $this->config->main->character . '!')
				->add($content)
				->asDocument();
		}
		$link = $this->markup->renderTemplate($label, TemplateFormat::AoXml, []);
		$window = B::window($this->markup->plain($link))->add($content);
		return B::document(
			$this->markup->renderTemplate($template, TemplateFormat::AoXml, ['link' => $window->link($link)])
		);
	}

	/**
	 * Split the template of the welcome message
	 *
	 * @return array{string,string} The template with {link} instead of the <link>,
	 *                              and the text of the link, or an empty string without a link
	 */
	private static function splitWelcomeMsg(string $template): array {
		if (count($matches = Safe::pregMatch('|^(.*?)<link>(.+?)</link>(.*)$|s', $template)) !== 4) {
			return [$template, ''];
		}
		return ["{$matches[1]}{link}{$matches[3]}", $matches[2]];
	}

	/**
	 * Only keep characters currently in the raid
	 *
	 * @param OnlinePlayer[] $chars
	 *
	 * @return OnlinePlayer[]
	 *
	 * @psalm-return list<OnlinePlayer>
	 *
	 * @throws NoRaidException if no raid is running
	 */
	private function filterRaid(array $chars): array {
		$raid = $this->raidController->raid;
		if (!isset($raid)) {
			throw new NoRaidException();
		}
		return array_values(
			array_filter(
				$chars,
				static function (OnlinePlayer $char) use ($raid): bool {
					return isset($raid->raiders[$char->name])
						&& !isset($raid->raiders[$char->name]->left);
				}
			)
		);
	}

	/** The name of a character, typed by the user or read back from the database */
	private static function namePiece(string $name, bool $typed): InlineContent {
		return $typed ? B::kbd($name) : B::strong($name);
	}

	private function addUser(string $name, string $sender): InlineContent {
		$autoInvite = $this->autoinviteDefault;
		$name = Utils::normalizeCharacter($name);
		$uid = $this->chatBot->getUid($name);
		if ($this->config->main->character === $name) {
			throw new UserException('You cannot add the bot as a member of itself.');
		} elseif ($uid === null) {
			throw new UserException(
				B::format('Character <kbd>{name}</kbd> does not exist.', name: $name)
			);
		}
		$maxBuddies = $this->chatBot->getBuddyListSize();
		$numBuddies = $this->buddylistManager->getUsedBuddySlots();
		if ($autoInvite && $numBuddies >= $maxBuddies) {
			throw new UserException(
				B::format(
					'The buddylist already contains '.
					'{num}/{max} characters. '.
					'In order to be able to add more members, you need '.
					'to setup AOChatProxy (https://github.com/Nadybot/aochatproxy).',
					num: $numBuddies,
					max: $maxBuddies,
				)
			);
		}
		// always add in case they were removed from the buddy list for some reason
		$this->buddylistManager->addName($name, 'member');
		if ($this->db->table(Member::getTable())->where('name', $name)->exists()) {
			throw new UserException(
				B::format('{name} is already a member of this bot.', name: B::kbd($name))
			);
		}
		$memberObj = new Member(
			name: $name,
			added_by: $sender,
			autoinv: $autoInvite ? 1 : 0,
		);
		$this->db->insert($memberObj);
		$this->members[$name] = $memberObj;
		$event = new MemberAddEvent(sender: $name);
		$this->eventManager->dispatch($event);
		$audit = new Audit(
			actor: $sender,
			actee: $name,
			action: AuditAction::AddRank,
			value: (string)AccessLevel::Member->toInt(),
		);
		$this->accessManager->addAudit($audit);
		return B::formatSuccess(
			'{name} has been added as a member of this bot.',
			name: B::kbd($name),
		);
	}

	private function kickChar(string $name): void {
		if (null === ($uid = $this->chatBot->getUid($name))) {
			return;
		}
		$this->chatBot->sendPackage(
			package: new Package\Out\PrivateChannelKick(charId: $uid)
		);
	}

	private function inviteChar(int|string $name): void {
		if (is_int($name)) {
			$uid = $name;
		} elseif (null === ($uid = $this->chatBot->getUid($name))) {
			return;
		}

		/** @psalm-suppress MixedArgument */
		$this->chatBot->sendPackage(
			package: new Package\Out\PrivateChannelInvite(charId: $uid)
		);
	}
}
