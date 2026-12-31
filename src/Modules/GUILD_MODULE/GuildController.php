<?php declare(strict_types=1);

namespace Nadybot\Modules\GUILD_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Node\Align;
use AO\Utils;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	BuddylistManager,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	DBSchema\Player,
	Events\ConnectEvent,
	Events\Event,
	Events\LogoffEvent,
	Events\LogonEvent,
	Events\OrgMsgChannelMsgEvent,
	Markup,
	Markup\StoredText,
	MessageHub,
	ModuleInstance,
	Modules\ALTS\AltInfo,
	Modules\ALTS\AltsController,
	Modules\PLAYER_LOOKUP\Guild,
	Modules\PLAYER_LOOKUP\GuildManager,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Modules\PREFERENCES\Preferences,
	MyOrg,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PDuration,
	Routing\Character,
	Routing\Events\Base,
	Routing\Events\Online,
	Routing\RoutableEvent,
	Routing\Source,
	Safe,
	SettingManager,
	Types\AccessLevel,
	Types\SettingMode,
	Types\TitleLevel,
};
use Nadybot\Core\SettingHandlers\ColorSettingHandler;
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Modules\ONLINE_MODULE\{Online as DBOnline, OnlineController};
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

/**
 * @author Tyrence (RK2)
 * @author Mindrila (RK1)
 * @author Derroylo (RK2)
 */
#[
	NCA\Instance,
	NCA\Preference(name: 'logon-msg', perCharacter: true),
	NCA\Preference(name: 'logoff-msg', perCharacter: true),
	NCA\HasTests,
	NCA\HasMigrations('Migrations/Base'),
	NCA\DefineCommand(
		command: 'logon',
		accessLevel: AccessLevel::Guild,
		description: 'Set logon message',
	),
	NCA\DefineCommand(
		command: 'logoff',
		accessLevel: AccessLevel::Guild,
		description: 'Set logoff message',
	),
	NCA\DefineCommand(
		command: 'lastseen',
		accessLevel: AccessLevel::Guild,
		description: 'Shows the last logoff time of a character',
	),
	NCA\DefineCommand(
		command: 'recentseen',
		accessLevel: AccessLevel::Guild,
		description: 'Shows org members who have logged off recently',
	),
	NCA\DefineCommand(
		command: 'notify',
		accessLevel: AccessLevel::Mod,
		description: 'Adds a character to the notify list manually',
	),
	NCA\DefineCommand(
		command: 'updateorg',
		accessLevel: AccessLevel::Mod,
		description: 'Force an update of the org roster',
	),
	NCA\DefineCommand(
		command: 'orgstats',
		accessLevel: AccessLevel::Guild,
		description: 'Get statistics about the organization',
	),
]
class GuildController extends ModuleInstance {
	private const int CONSECUTIVE_BAD_UPDATES = 2;

	/** Maximum characters a logon message can have */
	#[NCA\Setting\Number(options: [100, 200, 300, 400])]
	public int $maxLogonMsgSize = 200;

	/** Maximum characters a logoff message can have */
	#[NCA\Setting\Number(options: [100, 200, 300, 400])]
	public int $maxLogoffMsgSize = 200;

	/** Suppress alt logon/logoff messages during the interval */
	#[NCA\Setting\TimeOrOff(
		options: ['off', '5m', '15m', '1h', '1d'],
	)]
	public int $suppressLogonLogoff = 0;

	/** Message when an org member logs off */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{c-name} logged off{?logoff-msg: - {logoff-msg}}{!logoff-msg:.}',
		],
		help: 'org_logon_message.aoxml'
	)]
	public string $orgLogoffMessage = '{c-name} logged off{?logoff-msg: - {logoff-msg}}{!logoff-msg:.}';

	/** Message when an org member logs on */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{whois} logged on{?main:. {alt-of}}{?logon-msg: - {logon-msg}}',
			'{whois} logged on{?alt-list:. {alt-list}}{?logon-msg: - {logon-msg}}',
			'{c-name}{?main: ({main})}{?level: - {c-level}/{c-ai-level} {short-prof}} logged on{?logon-msg: - {logon-msg}}{!logon-msg:.}',
			'{c-name}{?nick: ({c-nick})}{!nick:{?main: ({main})}}{?level: - {c-level}/{c-ai-level} {short-prof}} logged on{?logon-msg: - {logon-msg}}{!logon-msg:.}',
			'<on>+</on> {c-name}{?main: ({main})}{?level: - {c-level}/{c-ai-level} {short-prof}}{?org: - {org-rank} of {c-org}}{?admin-level: :: {c-admin-level}}',
			'<on>+</on> {c-name}{?nick: ({c-nick})}{!nick:{?main: ({main})}}{?level: - {c-level}/{c-ai-level} {short-prof}}{?org: - {org-rank} of {c-org}}{?admin-level: :: {c-admin-level}}',
			'{name}{?level: :: {c-level}/{c-ai-level} {short-prof}}{?org: :: {c-org}} logged on{?admin-level: :: {c-admin-level}}{?main: :: {c-main}}{?logon-msg: :: {logon-msg}}',
		],
		help: 'org_logon_message.aoxml'
	)]
	public string $orgLogonMessage = '{whois} logged on{?alt-list:. {alt-list}}{?logon-msg: - {logon-msg}}';

	/** @var array<string,int> */
	public array $lastLogonMsgs = [];

	/** @var array<string,int> */
	public array $lastLogoffMsgs = [];

	/** The last detected org name */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $lastOrgName = Nadybot::UNKNOWN_ORG;

	/** Number of skipped roster updates, because they were likely bad */
	#[NCA\Setting\Number(mode: SettingMode::NoEdit)]
	public int $numOrgUpdatesSkipped = 0;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private OnlineController $onlineController;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private GuildManager $guildManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private Preferences $preferences;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Setup]
	public function setup(): void {
		$this->loadGuildMembers();
	}

	/** See your current logon message */
	#[NCA\HandlesCommand('logon')]
	public function logonMessageShowCommand(CmdContext $context): void {
		$logonMessage = $this->preferences->get($context->char->name, 'logon-msg');

		$message = $this->userMessage($logonMessage);
		if ($message === null) {
			$context->reply(B::text('Your logon message has not been set.'));
			return;
		}
		$context->reply(B::text("{$context->char->name} logon: ", $message));
	}

	/** Set your new logon message. 'clear' to remove it */
	#[NCA\HandlesCommand('logon')]
	public function logonMessageSetCommand(CmdContext $context, InlineContent $logonMessage): void {
		$logonMessage = StoredText::fromContentWithTags($logonMessage);
		if ($logonMessage === 'clear') {
			$this->preferences->save($context->char->name, 'logon-msg', '');
			$msg = B::success('Your logon message has been cleared.');
		} elseif (strlen($logonMessage) <= $this->maxLogonMsgSize) {
			$this->preferences->save($context->char->name, 'logon-msg', $logonMessage);
			$msg = B::success('Your logon message has been set.');
		} else {
			$msg = B::formatError(
				'Your logon message is too large. Your logon message may contain a maximum of <strong>{max}</strong> characters.',
				max: $this->maxLogonMsgSize,
			);
		}
		$context->reply($msg);
	}

	/** See your current logon message */
	#[NCA\HandlesCommand('logoff')]
	public function logoffMessageShowCommand(CmdContext $context): void {
		$logoffMessage = $this->preferences->get($context->char->name, 'logoff-msg');

		$message = $this->userMessage($logoffMessage);
		if ($message === null) {
			$context->reply(B::text('Your logoff message has not been set.'));
			return;
		}
		$context->reply(B::text("{$context->char->name} logoff: ", $message));
	}

	/** Set your new logoff message. 'clear' to remove it */
	#[NCA\HandlesCommand('logoff')]
	public function logoffMessageSetCommand(CmdContext $context, InlineContent $logoffMessage): void {
		$logoffMessage = StoredText::fromContentWithTags($logoffMessage);
		if ($logoffMessage === 'clear') {
			$this->preferences->save($context->char->name, 'logoff-msg', '');
			$msg = B::success('Your logoff message has been cleared.');
		} elseif (strlen($logoffMessage) <= $this->maxLogoffMsgSize) {
			$this->preferences->save($context->char->name, 'logoff-msg', $logoffMessage);
			$msg = B::success('Your logoff message has been set.');
		} else {
			$msg = B::formatError(
				'Your logoff message is too large. Your logoff message may contain a maximum of <strong>{max}</strong> characters.',
				max: $this->maxLogoffMsgSize,
			);
		}
		$context->reply($msg);
	}

	/** Check when a member of your org was last seen online by the bot */
	#[NCA\HandlesCommand('lastseen')]
	public function lastSeenCommand(CmdContext $context, PCharacter $name): void {
		$uid = $this->chatBot->getUid($name());
		if ($uid === null) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name()));
			return;
		}
		$altInfo = $this->altsController->getAltInfo($name());
		$onlineAlts = $altInfo->getOnlineAlts();

		$list = B::ul();
		foreach ($onlineAlts as $onlineAlt) {
			$list->addItem(B::strong($onlineAlt), ' is currently online.');
		}

		$alts = $altInfo->getAllAlts();

		$data = $this->db->table(OrgMember::getTable())
			->whereIn('name', $alts)
			->where('mode', '!=', 'del')
			->orderByDesc('logged_off')
			->asObj(OrgMember::class);

		foreach ($data as $row) {
			if (in_array($row->name, $onlineAlts, true)) {
				// skip
				continue;
			} elseif (!isset($row->logged_off) || $row->logged_off === 0) {
				$list->addItem(B::strong($row->name), ' has never logged on.');
			} else {
				$list->addItem(B::strong($row->name), ' last seen at ', B::datetime($row->logged_off), '.');
			}
		}

		if ($data->count() === 0) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> is not a member of the org.', name: $name()));
			return;
		}
		$context->reply(B::window("Last Seen Info for {$altInfo->main}")->add($list)->asDocument());
	}

	/**
	 * Show all org members who have logged on within a specified amount of time
	 *
	 * This will take into account each member's alts when reporting their last logon time
	 */
	#[NCA\HandlesCommand('recentseen')]
	#[NCA\Help\Example(
		command: 'recentseen 1d',
		description: 'List all org members who logged on within 1 day'
	)]
	public function recentSeenCommand(CmdContext $context, PDuration $duration): void {
		if (!$this->isGuildBot()) {
			$context->reply(B::error('The bot must be in an org.'));
			return;
		}

		$time = $duration->toSecs();
		if ($time < 1) {
			$context->reply(B::error('You must enter a valid time parameter.'));
			return;
		}

		$duration = $time;
		$time = time() - $time;

		$members = $this->db->table(OrgMember::getTable())
			->where('mode', '!=', 'del')
			->where('logged_off', '>', $time)
			->orderByDesc('logged_off')
			->asObj(OrgMember::class)
			->map(function (OrgMember $member): RecentOrgMember {
				return new RecentOrgMember(
					main: $this->altsController->getMainOf($member->name),
					name: $member->name,
					mode: $member->mode,
					logged_off: $member->logged_off,
				);
			});

		if ($members->count() === 0) {
			$context->reply(B::text('No members recorded.'));
			return;
		}

		$members = $members->groupByString('main');

		$numRecentCount = 0;
		$list = B::ul();

		$prevToon = '';
		foreach ($members as $main => $memberAlts) {
			$member = $memberAlts->firstOrFail();

			if ($member->main === $prevToon) {
				continue;
			}
			$prevToon = $member->main;
			$numRecentCount++;
			$list->addItem(
				B::strong($member->main),
				' [',
				B::cmd("alts {$member->main}", 'alts'),
				']',
				B::br(),
				"Last seen as {$member->name} on ",
				B::datetime($member->logged_off ?? time()),
			);
		}
		$window = B::window("{$numRecentCount} recently seen org members")->add(
			B::p(
				'Org members who have logged off within the last ',
				B::strong(B::duration($duration)),
				'.',
			),
			$list,
		);
		$context->reply($window->asDocument());
	}

	/**
	 * Manually add a character to the notify list
	 *
	 * Do this if someone is an org member, but not in the org roster yet
	 */
	#[NCA\HandlesCommand('notify')]
	public function notifyAddCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('on', 'add')] string $action,
		PCharacter $char
	): void {
		$name = $char();
		$uid = $this->chatBot->getUid($name);

		if ($uid === null) {
			$context->reply(B::formatError('<kbd>{name}</kbd> does not exist.', name: $name));
			return;
		}

		$mode = $this->db->table(OrgMember::getTable())
			->where('name', $name)
			->select('mode')
			->pluckStrings('mode')->first();

		if ($mode !== null && $mode !== 'del') {
			$context->reply(B::formatError('<kbd>{name}</kbd> is already on the Notify list.', name: $name));
			return;
		}
		$this->db->upsert(new OrgMember(
			name: $name,
			mode: 'add'
		));

		if ($this->buddylistManager->isOnline($name)) {
			$this->db->insert(new DBOnline(
				name: $name,
				channel: $this->db->getMyguild(),
				channel_type: 'guild',
				added_by: $this->db->getBotname(),
				dt: time(),
			));
		}
		$this->buddylistManager->addName($name, 'org');
		$this->myOrg->setMemberLevel($name, 6);
		$msg = B::formatSuccess('<kbd>{name}</kbd> has been added to the Notify list.', name: $name);

		$context->reply($msg);
	}

	/** Manually remove a character from the notify list */
	#[NCA\HandlesCommand('notify')]
	public function notifyRemoveCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action,
		PCharacter $char
	): void {
		$name = $char();
		$uid = $this->chatBot->getUid($name);

		if ($uid === null) {
			$context->reply(B::formatError('<kbd>{name}</kbd> does not exist.', name: $name));
			return;
		}

		$mode = $this->db->table(OrgMember::getTable())
			->where('name', $name)
			->select('mode')
			->pluckStrings('mode')->first();

		if ($mode === null) {
			$msg = B::formatError('<kbd>{name}</kbd> is not on the guild roster.', name: $name);
		} elseif ($mode === 'del') {
			$msg = B::formatError('<kbd>{name}</kbd> has already been removed from the Notify list.', name: $name);
		} else {
			$this->db->table(OrgMember::getTable())
				->where('name', $name)
				->update(['mode' => 'del']);
			$this->delMemberFromOnline($name);
			$this->buddylistManager->remove($name, 'org');
			$this->myOrg->delMember($name);
			$msg = B::formatSuccess('Removed <kbd>{name}</kbd> from the Notify list.', name: $name);
		}

		$context->reply($msg);
	}

	/** Force an update of the org roster */
	#[NCA\HandlesCommand('updateorg')]
	#[NCA\Untestable]
	public function updateorgCommand(CmdContext $context): void {
		$context->reply(B::text('Starting Roster update'));
		try {
			$this->updateMyOrgRoster(true);
		} catch (Throwable $e) {
			$context->reply(B::error('There was an error during the roster update: ', $e->getMessage()));
			return;
		}
		$context->reply(B::success('Finished Roster update'));
	}

	public function updateMyOrgRoster(bool $forceUpdate=false): void {
		if (!$this->isGuildBot() || !isset($this->config->orgId)) {
			return;
		}
		$this->logger->notice('Starting Roster update');
		$org = $this->guildManager->byId($this->config->orgId, $this->config->main->dimension, $forceUpdate);
		$this->updateRosterForGuild($org);
	}

	public function dispatchRoutableEvent(Base $event): void {
		$abbr = $this->settingManager->getString('relay_guild_abbreviation');
		$re = new RoutableEvent(
			type: RoutableEvent::TYPE_EVENT,
			path: [new Source(
				Source::ORG,
				$this->config->general->orgName,
				($abbr === 'none') ? null : $abbr
			)],
			data: $event,
		);
		$this->messageHub->handle($re);
	}

	/** Get statistics about the organization */
	#[NCA\HandlesCommand('orgstats')]
	public function orgstatsCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('online')] ?string $onlineOnly,
	): void {
		if (!$this->isGuildBot() || !isset($this->config->orgId)) {
			$context->reply(B::error('The bot must be in an org.'));
			return;
		}

		$org = $this->guildManager->byId($this->config->orgId, $this->config->main->dimension, false);
		$members = $this->db->table(OrgMember::getTable(), 'om')
			->join(Player::getTable(as: 'p'), 'om.name', '=', 'p.name')
			->select('p.*')
			->asObj(Player::class);
		if ($members->isEmpty()) {
			$context->reply(B::text("I don't have data for any of our fellow org members."));
			return;
		}
		if (isset($onlineOnly)) {
			$members = $members->filter(function (Player $player): bool {
				return $this->buddylistManager->isOnline($player->name) ?? false;
			});
			if ($members->isEmpty()) {
				$context->reply(B::text("There's no one online but me right now."));
				return;
			}
		}

		$window = B::window('Org statistics')
			->add(...self::orgStats($org, $org->orgname ?? $this->config->general->orgName, $members));
		$context->reply($window->asDocument());
	}

	/** Download guild roster XML and update guild members */
	#[NCA\Timer(interval: '24hrs')]
	public function downloadOrgRosterEvent(Event $eventObj): void {
		$this->updateMyOrgRoster(false);
	}

	/** Automatically update guild roster as characters join and leave the guild */
	#[NCA\HandlesEvent]
	public function autoNotifyOrgMembersEvent(OrgMsgChannelMsgEvent $eventObj): void {
		$message = $eventObj->message;
		if (count($arr = Safe::pregMatch('/^(.+) invited (.+) to your organization.$/', $message))) {
			$this->handleInvitation($arr[2]);
			return;
		}
		if (
			count($arr = Safe::pregMatch('/^(.+) kicked (?<char>.+) from your organization.$/', $message))
			|| count($arr = Safe::pregMatch('/^(.+) removed inactive character (?<char>.+) from your organization.$/', $message))
			|| count($arr = Safe::pregMatch('/^(?<char>.+) just left your organization.$/', $message))
			|| count($arr = Safe::pregMatch('/^(?<char>.+) kicked from organization \\(alignment changed\\).$/', $message))
		) {
			$this->handleOrgMemberRemoved($arr['char']);
			return;
		}
	}

	public function canShowLogonMessageForChar(string $char): bool {
		if ($this->suppressLogonLogoff === 0) {
			return true;
		}
		$altInfo = $this->altsController->getAltInfo($char);

		$alreadyLoggedIn = $this->numAltsOnline($char) > 1;
		if (!$alreadyLoggedIn) {
			return true;
		}
		$lastAccountLogonMsg = $this->lastLogonMsgs[$altInfo->main]??0;
		$lastLogonMsgTooRecent = (time() - $lastAccountLogonMsg) < $this->suppressLogonLogoff;
		return $lastLogonMsgTooRecent === false;
	}

	public function getLogonMessage(string $player): ?InlineContent {
		if (!$this->canShowLogonMessageForChar($player)) {
			return null;
		}
		$whois = $this->playerManager->byName($player);
		return $this->getLogonMessageForPlayer($whois, $player);
	}

	public function getLogonMessageForPlayer(?Player $whois, string $player): InlineContent {
		$tokens = $this->getTokensForLogonLogoff($player, $whois, null);
		return $this->markup->renderTemplate($this->orgLogonMessage, TemplateFormat::AoXml, $tokens);
	}

	/** Shows an org member logon in chat */
	#[NCA\HandlesEvent]
	public function orgMemberLogonMessageEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->myOrg->isMember($sender)
			|| !$this->chatBot->isReady()
			|| $eventObj->wasOnline !== false) {
			return;
		}
		$msg = $this->getLogonMessage($sender);
		$uid = $this->chatBot->getUid($sender);
		$eMain = $this->altsController->getMainOf($sender);
		$e = new Online(
			char: new Character($sender, $uid),
			main: $eMain,
			online: true,
			message: isset($msg) ? B::document($msg) : null,
		);
		$this->dispatchRoutableEvent($e);
		if (isset($msg)) {
			$this->chatBot->sendGuild($msg, true);
			$this->lastLogonMsgs[$eMain] = time();
		}
	}

	public function canShowLogoffMessageForChar(string $char): bool {
		if ($this->suppressLogonLogoff === 0) {
			return true;
		}
		$altInfo = $this->altsController->getAltInfo($char);
		$stillLoggedIn = $this->numAltsOnline($char) > 0;
		if (!$stillLoggedIn) {
			return true;
		}
		$lastAccountLogoffMsg = $this->lastLogoffMsgs[$altInfo->main]??0;
		$lastLogoffMsgTooRecent = (time() - $lastAccountLogoffMsg) < $this->suppressLogonLogoff;
		return $lastLogoffMsgTooRecent === false;
	}

	public function getLogoffMessage(string $player): ?InlineContent {
		if (!$this->canShowLogoffMessageForChar($player)) {
			return null;
		}
		$altInfo = $this->altsController->getAltInfo($player);
		$whois = $this->playerManager->byName($player);

		$tokens = $this->getTokensForLogonLogoff($player, $whois, $altInfo);
		return $this->markup->renderTemplate($this->orgLogoffMessage, TemplateFormat::AoXml, $tokens);
	}

	/** Shows an org member logoff in chat */
	#[NCA\HandlesEvent]
	public function orgMemberLogoffMessageEvent(LogoffEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->myOrg->isMember($sender)
			|| !$this->chatBot->isReady()
			|| $eventObj->wasOnline !== true) {
			return;
		}

		$uid = $this->chatBot->getUid($sender);

		$msg = $this->getLogoffMessage($sender);
		$eMain = $this->altsController->getMainOf($sender);
		$e = new Online(
			char: new Character($sender, $uid),
			main: $eMain,
			online: false,
			message: isset($msg) ? B::document($msg) : null,
		);
		$this->dispatchRoutableEvent($e);
		$this->lastLogoffMsgs[$eMain] = time();
		if ($msg === null) {
			return;
		}

		$this->chatBot->sendGuild($msg, true);
	}

	/** Record org member logoff for the !lastseen-command */
	#[NCA\HandlesEvent]
	public function orgMemberLogoffRecordEvent(LogoffEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->myOrg->isMember($sender)
			|| !$this->chatBot->isReady()
		) {
			return;
		}
		$this->db->table(OrgMember::getTable())
			->where('name', $sender)
			->update(['logged_off' => time()]);
	}

	public function isGuildBot(): bool {
		return strlen($this->config->general->orgName) > 0
			&& isset($this->config->orgId);
	}

	/** Verifies that org name is correct */
	#[NCA\HandlesEvent]
	public function verifyOrgNameEvent(ConnectEvent $eventObj): void {
		if ($this->config->general->orgName === '') {
			return;
		}
		if (!isset($this->config->orgId)) {
			$this->logger->warning("Org name '{org_name}' specified, but bot does not appear to belong to an org", [
				'org_name' => $this->config->general->orgName,
			]);
			return;
		}
		$orgChannel = $this->chatBot->getOrgGroup();
		if (isset($orgChannel) && $orgChannel->name !== Nadybot::UNKNOWN_ORG && $orgChannel->name !== $this->config->general->orgName) {
			$this->logger->warning("Org name '{org_name}' specified, but bot belongs to org '{org_channel}'", [
				'org_name' => $this->config->general->orgName,
				'org_channel' => $orgChannel,
			]);
		}
	}

	/** A logon or logoff message a player set for themselves, stored as AoXML, or null if none */
	public function userMessage(?string $message): ?InlineContent {
		if (!isset($message) || $message === '') {
			return null;
		}
		return StoredText::display($this->markup, $message);
	}

	/** @return array{"admin-level": ?string, "c-admin-level": ?InlineContent, "access-level": ?string} */
	protected function getRankTokens(string $player): array {
		$tokens = [
			'access-level' => null,
			'admin-level' => null,
			'c-admin-level' => null,
		];
		$alRank = $this->accessManager->getAccessLevelForCharacter($player);
		$alName = $alRank->displayName();
		$colors = $this->onlineController;
		$color = null;
		if ($alRank === AccessLevel::Superadmin) {
			$color = $colors->rankColorSuperadmin;
		} elseif ($alRank === AccessLevel::Admin) {
			$color = $colors->rankColorAdmin;
		} elseif ($alRank === AccessLevel::Mod) {
			$color = $colors->rankColorMod;
		}
		if (isset($color)) {
			$tokens['admin-level'] = $alName;
			$tokens['c-admin-level'] = B::color(ColorSettingHandler::hexOf($color) ?? '#FFFFFF', $alName);
		}
		$tokens['access-level'] = $alName;
		return $tokens;
	}

	/** @return array<string,null|string|int|InlineContent> */
	protected function getTokensForLogonLogoff(string $player, ?Player $whois, ?AltInfo $altInfo): array {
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
		$tokens['channel-name'] = ($this->chatBot->guildChannelStatus === false) ? B::myname() : 'the private channel';
		$tokens['nick'] = $altInfo->getNick();
		$tokens['c-nick'] = $altInfo->getDisplayNick();
		$tokens['main'] = null;
		$tokens['c-main'] = null;
		$tokens['alt-of'] = null;
		$tokens['alt-list'] = null;
		$tokens['logon-msg'] = $this->userMessage($this->preferences->get($player, 'logon-msg'));
		$tokens['logoff-msg'] = $this->userMessage($this->preferences->get($player, 'logoff-msg'));
		$tokens = array_merge($tokens, $this->getRankTokens($player));

		if ($altInfo->main !== $player) {
			$tokens['main'] = $altInfo->main;
			$tokens['c-main'] = B::strong($altInfo->main);
			$tokens['alt-of'] = B::format('Alt of <strong>{main}</strong>', main: $tokens['c-nick'] ?? $altInfo->main);
		}
		if (count($altInfo->getAllValidatedAlts()) > 0) {
			$tokens['alt-list'] = $altInfo->getAltsLink(compact: true);
		}
		return $tokens;
	}

	/** Remove someone from the online list that we added for "guild" */
	protected function delMemberFromOnline(string $member): int {
		return $this->db->table(DBOnline::getTable())
			->where('name', $member)
			->where('channel_type', 'guild')
			->where('added_by', $this->db->getBotname())
			->delete();
	}

	/**
	 * The sections of the org statistics: the org, then the members by breed,
	 * profession, gender and title level
	 *
	 * @param Collection<int,Player> $members
	 *
	 * @return list<Content>
	 */
	private static function orgStats(?Guild $org, string $orgName, Collection $members): array {
		$info = B::dl();
		if (isset($org)) {
			$info->addField('Faction', $org->orgside->styled())
				->addField('Government', $org->governing_form->value);
		}
		$info->addField('Members', $members->count())
			->addField('Min level', (int)$members->min('level'))
			->addField('Avg level', round($members->avg('level') ?? 0, 0))
			->addField('Max level', (int)$members->max('level'));
		$sections = [B::section($orgName, $info)];

		$groups = [
			'breed' => $members->sortBy('breed')->groupByString('breed'),
			'profession' => $members
				->sortUsing(static fn (Player $p): string => $p->profession->value ?? '')
				->groupByString('profession'),
			'gender' => $members->sortBy('gender')->groupByString('gender'),
			'title level' => $members->sortBy('level')->groupByString(
				static fn (Player $p): string => 'TL ' . TitleLevel::fromLevel($p->level ?? 1)->value
			),
		];
		foreach ($groups as $name => $group) {
			$table = B::table();
			foreach ($group as $key => $players) {
				$count = $players->count();
				$table->addRow(
					B::td((int)round($count * 100 / $members->count(), 0) . ' %', align: Align::Right),
					B::text(
						B::strong($key),
						': ',
						B::count($count, 'member'),
						', level ',
						(int)$players->min('level'),
						' / ',
						B::strong(round($players->avg('level') ?? 0, 0)),
						' / ',
						(int)$players->max('level'),
					),
				);
			}
			$sections []= B::section("Numbers by {$name}", $table);
		}
		return $sections;
	}

	/** Someone was kicked from/has left our org */
	private function handleOrgMemberRemoved(string $name): void {
		$name = Utils::normalizeCharacter($name);

		$this->db->table(OrgMember::getTable())
			->where('name', $name)
			->update(['mode' => 'del']);
		$this->delMemberFromOnline($name);

		$this->myOrg->delMember($name);
		$this->buddylistManager->remove($name, 'org');
	}

	/** Someone was invited to our org */
	private function handleInvitation(string $name): void {
		$name = Utils::normalizeCharacter($name);

		if (
			$this->buddylistManager->isOnline($name) === true
			&& $this->db->table(DBOnline::getTable())
				->where('name', $name)
				->where('channel_type', 'guild')
				->where('added_by', $this->db->getBotname())
				->doesntExist()
		) {
			$this->db->insert(new DBOnline(
				name: $name,
				channel: $this->db->getMyguild(),
				channel_type: 'guild',
				added_by: $this->db->getBotname(),
				dt: time(),
			));
		}
		$this->db->table(OrgMember::getTable())
			->upsert(['mode' => 'add', 'name' => $name], 'name');
		$this->buddylistManager->addName($name, 'org');
		$this->myOrg->setMemberLevel($name, 6);

		// update character info
		$this->playerManager->byName($name);
	}

	/**
	 * Count the number of alts of 1 player that are in the private chat or
	 * in this bot's org and online
	 *
	 * @param string $char Any char to test for
	 *
	 * @return int Number of total characters online, including $char
	 */
	private function numAltsOnline(string $char): int {
		$altInfo = $this->altsController->getAltInfo($char);

		/**
		 * All alts/main of $char that are in the private channel
		 *
		 * @var list<string>
		 */
		$altsInChat = array_values(
			array_filter(
				$altInfo->getAllValidatedAlts(),
				$this->chatBot->inChatlist(...),
			)
		);

		/** @var list<string> */
		$altsInOrgOnline = [];
		if ($this->isGuildBot()) {
			$altsInOrgOnline = array_values(
				array_filter(
					$altInfo->getOnlineAlts(),
					$this->myOrg->isMember(...),
				)
			);
		}
		$altsInOrgOnline = array_unique([...$altsInOrgOnline, ...$altsInChat]);
		return count($altsInOrgOnline);
	}

	private function loadGuildMembers(): void {
		$this->myOrg->clearMembers();
		$members = $this->db->table(OrgMember::getTable())
			->where('mode', '!=', 'del')
			->orderBy('name')
			->asObj(OrgMember::class);
		$players = $this->playerManager
			->searchByNames($this->db->getDim(), ...$members->pluckStrings('name')->toList());
		$players->each(function (Player $player): void {
			$this->myOrg->setMemberLevel($player->name, $player->guild_rank_id ?? 6);
		});
	}

	private function updateRosterForGuild(?Guild $org): void {
		// Check if guild XML file is correct if not abort
		if ($org === null) {
			$this->logger->error('Error downloading the guild roster xml file');
			return;
		}

		if (count($org->members) === 0) {
			$this->logger->error('Guild xml file has no members! Aborting roster update.');
			return;
		}
		$dbEntries = [];

		// Save the current org_members table in a var
		$data = $this->db->table(OrgMember::getTable())->asObj(OrgMember::class);

		// If the update would remove over 30% of the org members,
		// only do this, if this happens 2 times in a row.
		// This way, we avoid deleting our guild members if
		// Funcom sends us incomplete data
		$removedPercent = 0;
		if ($data->count() > 0) {
			$removedPercent = (int)floor(100 - (count($org->members) / $data->count()) * 100);
		}
		if ($removedPercent > 30 && $this->numOrgUpdatesSkipped < self::CONSECUTIVE_BAD_UPDATES) {
			$this->logger->warning(
				'Org update would remove {percent}% of the org members - skipping for now',
				[
					'percent' => $removedPercent,
				]
			);
			$this->settingManager->save(
				'num_org_updates_skipped',
				$this->numOrgUpdatesSkipped + 1
			);
			return;
		}
		$this->settingManager->save('num_org_updates_skipped', 0);

		/**
		 * @mago-ignore analysis:redundant-logical-operation,impossible-type-comparison
		 *
		 * @phpstan-ignore-next-line
		 */
		if ($data->count() > 0 || (count($org->members) === 0)) {
			foreach ($data as $row) {
				$dbEntries[$row->name] = [
					'name' => $row->name,
					'mode' => $row->mode,
				];
			}
		}

		$this->db->awaitBeginTransaction();

		$this->chatBot->setReady(false);
		try {
			// Going through each member of the org and add or update his/her
			foreach ($org->members as $member) {
				// don't do anything if $member is the bot itself
				if (strtolower($member->name) === strtolower($this->config->main->character)) {
					continue;
				}

				// If there exists already data about the character just update him/her
				if (isset($dbEntries[$member->name])) {
					if ($dbEntries[$member->name]['mode'] === 'del') {
						// members who are not on notify should not be on the buddy list but should remain in the database
						$this->buddylistManager->remove($member->name, 'org');
						$this->myOrg->delMember($member->name);
					} else {
						// add org members who are on notify to buddy list
						EventLoop::queue($this->buddylistManager->addName(...), $member->name, 'org');
						$this->myOrg->setMemberLevel($member->name, $member->guild_rank_id ?? 0);

						// if member was added to notify list manually, switch mode to org and let guild roster update from now on
						if ($dbEntries[$member->name]['mode'] === 'add') {
							$this->db->table(OrgMember::getTable())
								->where('name', $member->name)
								->update(['mode' => 'org']);
						}
					}
					// else insert his/her data
				} else {
					// add new org members to buddy list
					EventLoop::queue($this->buddylistManager->addName(...), $member->name, 'org');
					$this->myOrg->setMemberLevel($member->name, $member->guild_rank_id ?? 0);

					$this->db->insert(new OrgMember(
						name: $member->name,
						mode: 'org',
					));
				}
				unset($dbEntries[$member->name]);
			}

			$this->db->commit();

			// remove buddies who are no longer org members
			foreach ($dbEntries as $buddy) {
				if ($buddy['mode'] !== 'add') {
					$this->delMemberFromOnline($buddy['name']);
					$this->db->table(OrgMember::getTable())
						->where('name', $buddy['name'])
						->delete();
					$this->buddylistManager->remove($buddy['name'], 'org');
					$this->myOrg->delMember($buddy['name']);
				}
			}
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		} finally {
			$this->chatBot->setReady(true);
		}
		$this->logger->notice('Finished Roster update');
	}
}
