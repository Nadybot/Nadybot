<?php declare(strict_types=1);

namespace Nadybot\Modules\ONLINE_MODULE;

use Amp\Http\Server\{Request, Response};
use AO\Markup\{Build as B, Content, InlineContent, Node\Image};
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Http,
	Attributes\Parameter\Str,
	BuddylistManager,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	DBSchema\Player,
	EventManager,
	Events\Event,
	Events\GuildChannelMsgEvent,
	Events\LogoffEvent,
	Events\LogonEvent,
	Events\MyPrivateChannelMsgEvent,
	Exceptions\StopExecutionException,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\ALTS\NickController,
	Modules\PLAYER_LOOKUP\PlayerManager,
	MyOrg,
	Nadybot,
	ParamClass\PUuid,
	QueryBuilder,
	Registry,
	Safe,
	SettingHandlers\ColorSettingHandler,
	SettingManager,
	Types\AccessLevel,
	Types\Profession,
	Util,
};
use Nadybot\Core\Attributes\ExposeToAI;
use Nadybot\Core\Markup;
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Modules\{
	DISCORD_GATEWAY_MODULE\DiscordGatewayController,
	RAID_MODULE\RaidController,
	RAID_MODULE\RaidRankController,
	RELAY_MODULE\Relay,
	RELAY_MODULE\RelayController,
	WEBSERVER_MODULE\ApiResponse,
	WEBSERVER_MODULE\StatsController,
};

use Psr\Log\LoggerInterface;

/**
 * @author Tyrence (RK2)
 * @author Mindrila (RK1)
 * @author Naturarum (Paradise, RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'online',
		accessLevel: AccessLevel::Guest,
		description: 'Shows who is online',
		alias: ['o', 'sm'],
	),
	NCA\DefineCommand(
		command: OnlineController::CMD_MANAGE_HIDDEN,
		accessLevel: AccessLevel::Mod,
		description: 'Manage hidden characters from the online list',
	),
]
class OnlineController extends ModuleInstance {
	public const string CMD_MANAGE_HIDDEN = 'online manage hidden users';

	/** @var int */
	protected const int GROUP_OFF = 0;

	/** @var int */
	protected const int GROUP_BY_PLAYER = 1;

	/** @var int */
	protected const int GROUP_BY_ORG = 1;

	/** @var int */
	protected const int GROUP_BY_PROFESSION = 2;

	/** @var int */
	protected const int GROUP_BY_FACTION = 3;

	/** @var int */
	protected const int GROUP_BY_MAIN = 4;

	/** @var int */
	protected const int GROUP_BY_ORG_THEN_MAIN = 5;

	/** @var int */
	protected const int RELAY_OFF = 0;

	/** @var int */
	protected const int RELAY_YES = 1;

	/** @var int */
	protected const int RELAY_SEPARATE = 2;

	/** @var int */
	protected const int RAID_OFF = 0;

	/** @var int */
	protected const int RAID_IN = 1;

	/** @var int */
	protected const int RAID_NOT_IN = 2;

	/** @var int */
	protected const int RAID_COMPACT = 4;

	/** How long to wait before clearing online list */
	#[NCA\Setting\Time(options: ['2m', '5m', '10m', '15m', '20m'])]
	public int $onlineExpire = 15*60;

	/** Include players from your relay(s) by default */
	#[NCA\Setting\Options(options: [
		'No' => 0,
		'Always' => 1,
		'In a separate message' => 2,
	])]
	public int $onlineShowRelay = 0;

	/** Show org/rank for players in guild channel */
	#[NCA\Setting\Options(options: [
		'Show org and rank' => 2,
		'Show rank only' => 1,
		'Show org only' => 3,
		'Show no org info' => 0,
	])]
	public int $onlineShowOrgGuild = 1;

	/** Show org/rank for players in your relays */
	#[NCA\Setting\Options(options: [
		'Show org and rank' => 2,
		'Show rank only' => 1,
		'Show org only' => 3,
		'Show no org info' => 0,
	])]
	public int $onlineShowOrgGuildRelay = 0;

	/** Show org/rank for players in private channel */
	#[NCA\Setting\Options(options: [
		'Show org and rank' => 2,
		'Show rank only' => 1,
		'Show org only' => 3,
		'Show no org info' => 0,
	])]
	public int $onlineShowOrgPriv = 2;

	/** Show admin levels in online list */
	#[NCA\Setting\Boolean]
	public bool $onlineAdmin = false;

	/** Show raid participation in online list */
	#[NCA\Setting\Options(options: [
		'off' => 0,
		'in raid' => 1,
		'not in raid' => 2,
		'both' => 3,
		'both, but compact' => 7,
	])]
	public int $onlineRaid = 0;

	/** Group online list by */
	#[NCA\Setting\Options(options: [
		'do not group' => self::GROUP_OFF,
		'player' => self::GROUP_BY_PLAYER,
		'profession' => self::GROUP_BY_PROFESSION,
		'faction' => self::GROUP_BY_FACTION,
	])]
	public int $onlineGroupBy = 1;

	/** Group relay online list by */
	#[NCA\Setting\Options(options: [
		'do not group' => self::GROUP_OFF,
		'org' => self::GROUP_BY_ORG,
		'profession' => self::GROUP_BY_PROFESSION,
		'player' => self::GROUP_BY_MAIN,
		'org/player' => self::GROUP_BY_ORG_THEN_MAIN,
	])]
	public int $onlineRelayGroupBy = self::GROUP_BY_ORG;

	/** Use this bot's main-character for grouping relayed online lists by player */
	#[NCA\Setting\Boolean]
	public bool $onlineRelayUseLocalMain = false;

	/** Show players in discord voice channels */
	#[NCA\Setting\Boolean]
	public bool $onlineShowDiscord = false;

	/** React to afk and brb even without command prefix */
	#[NCA\Setting\Boolean]
	public bool $afkBrbWithoutSymbol = true;

	/** Rank color for superadmin */
	#[NCA\Setting\Color]
	public string $rankColorSuperadmin = '#FF0000';

	/** Rank color for admin */
	#[NCA\Setting\Color]
	public string $rankColorAdmin = '#FF0000';

	/** Rank color for mod */
	#[NCA\Setting\Color]
	public string $rankColorMod = '#00DE42';

	/** Rank color for rl */
	#[NCA\Setting\Color]
	public string $rankColorRL = '#FCA712';

	/** Rank color for raid leaders/admins */
	#[NCA\Setting\Color]
	public string $rankColorRaid = '#FCA712';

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
	private EventManager $eventManager;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private DiscordGatewayController $discordGatewayController;

	#[NCA\Inject]
	private RaidController $raidController;

	#[NCA\Inject]
	private RaidRankController $raidRankController;

	#[NCA\Inject]
	private RelayController $relayController;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private NickController $nickController;

	#[NCA\Inject]
	private StatsController $statsController;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->table(Online::getTable())
			->where('added_by', $this->db->getBotname())
			->delete();

		$onlineOrg = new OnlineOrgStats();
		$onlinePriv = new OnlinePrivStats();
		Registry::injectDependencies($onlineOrg);
		Registry::injectDependencies($onlinePriv);
		$this->statsController->registerProvider($onlineOrg, 'online');
		$this->statsController->registerProvider($onlinePriv, 'online');
	}

	public function buildOnlineQuery(string $sender, string $channelType): QueryBuilder {
		return $this->db->table(Online::getTable())
			->where('name', $sender)
			->where('channel_type', $channelType)
			->where('added_by', $this->db->getBotname());
	}

	/** Show a list of hidden characters */
	#[NCA\HandlesCommand(self::CMD_MANAGE_HIDDEN)]
	public function onlineShowHiddenCommand(
		CmdContext $context,
		#[Str('hidden', 'hide')] string $action
	): void {
		$masks = new Collection($this->getHiddenPlayerMasks());
		$masks = $masks->sortBy('mask');
		if (!count($masks)) {
			$context->reply('Currently, no characters are hidden.');
			return;
		}
		$list = B::ul();
		foreach ($masks as $mask) {
			$list->addItem(
				B::strong($mask->mask),
				' (added by ',
				$mask->created_by,
				' on ',
				B::date($mask->created_on->getTimestamp()),
				') ',
				B::cmd("online hide del {$mask->id}", '[remove]'),
			);
		}
		$window = B::window('Hidden characters (' . count($masks) . ')')
			->add(
				B::section('Hidden characters')->add($list),
			);
		$context->reply($window->asDocument());
	}

	/**
	 * Add a character/character mask to the list of hidden characters
	 * You can use * as a wildcard that matches anything and the dot (.)
	 * if you only want to match a character in a specific org/private chat.
	 */
	#[NCA\HandlesCommand(self::CMD_MANAGE_HIDDEN)]
	#[NCA\Help\Example('online hide nady')]
	#[NCA\Help\Example('online hide nady*', 'Hide all characters starting with nady')]
	#[NCA\Help\Example('online hide troet.nady', "Hide Nady when he's on Troet")]
	#[NCA\Help\Example('online hide nbt guest.*', 'Hide the whole NBT Guest channel')]
	public function onlineAddHiddenCommand(
		CmdContext $context,
		#[Str('hide')] string $action,
		string $mask
	): void {
		$mask = strtolower($mask);

		$masks = new Collection($this->getHiddenPlayerMasks());
		if ($masks->where('mask', $mask)->isNotEmpty()) {
			$context->reply(B::formatError('The mask <kbd>{mask}</kbd> is already hidden.', mask: $mask));
			return;
		}
		if (strlen($mask) > 100) {
			$context->reply(B::formatError('The mask <kbd>{mask}</kbd> is too long.', mask: $mask));
			return;
		}
		$hidden = new OnlineHide(
			mask: $mask,
			created_by: $context->char->name,
		);
		$this->db->insert($hidden);
		$context->reply(
			B::formatSuccess(
				'<kbd>{mask}</kbd> added to the online hidden mask list.',
				mask: $mask,
			)
		);
	}

	/** Remove a character/character mask from the list of hidden characters */
	#[NCA\HandlesCommand(self::CMD_MANAGE_HIDDEN)]
	public function onlineDelHiddenByIDCommand(
		CmdContext $context,
		#[Str('show', 'unhide')] string $action,
		PUuid $id
	): void {
		$id = $id();
		if ($this->db->table(OnlineHide::getTable())->delete($id) === 0) {
			$context->reply(B::formatError('The mask <kbd>{mask}</kbd> is not hidden.', mask: $id));
		} else {
			$context->reply(
				B::formatSuccess('<kbd>{mask}</kbd> removed from the online hidden mask list.', mask: $id)
			);
		}
	}

	/** Remove a character/character mask from the list of hidden characters */
	#[NCA\HandlesCommand(self::CMD_MANAGE_HIDDEN)]
	public function onlineDelHiddenCommand(
		CmdContext $context,
		#[Str('show', 'unhide')] string $action,
		string $mask
	): void {
		$mask = strtolower($mask);
		if ($this->db->table(OnlineHide::getTable())
			->where('mask', $mask)
			->delete() === 0
		) {
			$context->reply(B::formatError('The mask <kbd>{mask}</kbd> is not hidden.', mask: $mask));
		} else {
			$context->reply(
				B::formatSuccess('<kbd>{mask}</kbd> removed from the online hidden mask list.', mask: $mask)
			);
		}
	}

	/** Show a full list of players online with their alts */
	#[NCA\HandlesCommand('online')]
	public function onlineCommand(CmdContext $context): void {
		$msg = $this->getOnlineList();
		$context->reply($msg);
	}

	/** Show a full list of players online, including other bots you share online list with */
	#[NCA\HandlesCommand('online')]
	public function onlineAllCommand(CmdContext $context, #[Str('all')] string $action): void {
		$msg = $this->getOnlineList(1);
		$context->reply($msg);
	}

	/** Show a list of players that have the specified profession as an alt */
	#[NCA\HandlesCommand('online')]
	public function onlineProfCommand(CmdContext $context, string $profName): void {
		$profession = Profession::tryFromName($profName);
		if (!isset($profession)) {
			$context->reply(
				B::formatError('<kbd>{prof}</kbd> is not a recognized profession.', prof: $profName)
			);
			return;
		}

		$onlineChars = $this->db->table(Online::getTable())->asObj(Online::class);
		$onlineByName = $onlineChars->keyByString('name');

		$mains = $onlineChars->map(function (Online $online): string {
			return $this->altsController->getMainOf($online->name);
		})->unique();

		/** @var Collection<int,OnlinePlayer> */
		$players = new Collection();
		foreach ($mains as $main) {
			$alts = $this->altsController->getAltsOf($main);
			$chars = $this->playerManager->searchByNames($this->db->getDim(), ...$alts)
				->where('profession', $profession);
			if ($chars->isEmpty()) {
				continue;
			}
			foreach ($chars as $char) {
				$onlineChar = OnlinePlayer::fromPlayer($char, $onlineByName->get($char->name));
				$onlineChar->pmain = $main;
				$onlineChar->nick = $this->nickController->getNickname($main);
				$players->push($onlineChar);
			}
		}
		$players = $players->sortBy('name')
			->sortUsing(static function (OnlinePlayer $op, int $index): string {
				return strtolower($op->nick ?? $op->pmain);
			});

		if ($players->count() === 0) {
			$context->reply("{$profession->value} Search Results (0)");
			return;
		}

		$mainCount = 0;
		$currentMain = '';

		/** @var list<InlineContent> */
		$rows = [];

		/** @var list<Content> */
		$sections = [];
		foreach ($players as $player) {
			/** @var OnlinePlayer $player */
			if ($currentMain !== $player->pmain) {
				$mainCount++;
				if (count($rows)) {
					$sections []= B::pagebreak();
					$sections []= B::section($currentMain . ' has')
						->add(B::p(B::join($rows, B::br())));
					$rows = [];
				}
				$currentMain = $player->pmain;
			}

			$playerName = $player->online
				? B::client('/tell ' . $player->name, $player->name)
				: $player->name;
			if ($player->profession === null) {
				$row = B::text('(', $playerName, ')');
			} else {
				$row = B::text(
					$this->profIcon($player->profession),
					' ',
					$playerName,
					' - ',
					$player->level,
					'/',
					B::green($player->ai_level),
					' ',
					$player->profession->short(),
				);
			}
			if ($player->online) {
				$row = B::text($row, ' ', B::on('Online'));
			}
			$rows []= $row;
		}
		if (count($rows)) {
			$sections []= B::pagebreak();
			$sections []= B::section($currentMain . ' has')
				->add(B::p(B::join($rows, B::br())));
		}

		$window = B::window("{$profession->value} Search Results ({$mainCount})")
			->add(...$sections)
			->add(B::footer('Originally written by Naturarum (RK2)'));
		$context->reply($window->asDocument());
	}

	/** Records an org member login in db */
	#[NCA\HandlesEvent]
	public function recordLogonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->myOrg->isMember($sender)) {
			return;
		}
		$player = $this->addPlayerToOnlineList($sender, $this->config->general->orgName, 'guild');
		$event = new OnlineEvent(
			channel: 'org',
			player: $player,
		);
		$this->eventManager->dispatch($event);
	}

	/** Records an org member logoff in db */
	#[NCA\HandlesEvent]
	public function recordLogoffEvent(LogoffEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->myOrg->isMember($sender)) {
			return;
		}
		$this->removePlayerFromOnlineList($sender, 'guild');
		$event = new OfflineEvent(
			player: $sender,
			channel: 'org'
		);
		$this->eventManager->dispatch($event);
	}

	/** Sends a tell to players on logon showing who is online in org */
	#[NCA\HandlesEvent]
	public function showOnlineOnLogonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->myOrg->isMember($sender)
			|| !$this->chatBot->isReady()
			|| $eventObj->wasOnline !== false
		) {
			return;
		}
		$msg = $this->getOnlineList();
		$this->chatBot->sendMassTell($msg, $sender);
	}

	/** Online check */
	#[NCA\Timer(interval: '10mins')]
	public function onlineCheckEvent(Event $eventObj): void {
		if (!$this->chatBot->isReady()) {
			return;
		}

		$data = $this->db->table(Online::getTable())
			->asObj(Online::class);

		$guildArray = [];
		$privArray = [];

		foreach ($data as $row) {
			switch ($row->channel_type) {
				case 'guild':
					$guildArray []= $row->name;
					break;
				case 'priv':
					$privArray []= $row->name;
					break;
				default:
					$this->logger->warning("Unknown channel type: '{channel_type}'. Expected: 'guild' or 'priv'", [
						'channel_type' => $row->channel_type,
					]);
			}
		}

		$time = time();

		foreach ($this->myOrg->getMembers() as $name => $rank) {
			if ($this->buddylistManager->isOnline($name)) {
				if (in_array($name, $guildArray, true)) {
					$this->buildOnlineQuery($name, 'guild')
						->update(['dt' => $time]);
				} else {
					$this->db->insert(new Online(
						name: $name,
						channel: $this->db->getMyguild(),
						channel_type: 'guild',
						added_by: $this->db->getBotname(),
						dt: $time,
					));
				}
			}
		}

		foreach ($this->chatBot->getChatlist() as $name => $value) {
			if (in_array($name, $privArray, true)) {
				$this->buildOnlineQuery($name, 'priv')
						->update(['dt' => $time]);
			} else {
				$this->db->insert(new Online(
					name: $name,
					channel: $this->db->getMyguild() . ' Guests',
					channel_type: 'priv',
					added_by: $this->db->getBotname(),
					dt: $time,
				));
			}
		}

		$this->db->table(Online::getTable())
			->where(function (QueryBuilder $query) use ($time): void {
				$query->where('dt', '<', $time)
					->where('added_by', $this->db->getBotname());
			})->orWhere('dt', '<', $time - $this->onlineExpire)
			->delete();
	}

	/** Afk check */
	#[NCA\HandlesEvent(help: 'afk')]
	public function afkCheckPrivateChannelEvent(MyPrivateChannelMsgEvent $eventObj): void {
		$this->afkCheck($eventObj->sender, $eventObj->message, 'priv');
	}

	/** Afk check */
	#[NCA\HandlesEvent(help: 'afk')]
	public function afkCheckGuildChannelEvent(GuildChannelMsgEvent $eventObj): void {
		if (isset($eventObj->sender)) {
			$this->afkCheck($eventObj->sender, $eventObj->message, 'guild');
		}
	}

	/** Sets a member afk */
	#[NCA\HandlesEvent(help: 'afk')]
	public function afkPrivateChannelEvent(MyPrivateChannelMsgEvent $eventObj): void {
		$this->afk($eventObj->sender, $eventObj->message, 'priv');
	}

	/** Sets a member afk */
	#[NCA\HandlesEvent(help: 'afk')]
	public function afkGuildChannelEvent(GuildChannelMsgEvent $eventObj): void {
		if (!is_string($eventObj->sender)) {
			return;
		}
		$this->afk($eventObj->sender, $eventObj->message, 'guild');
	}

	/** Set someone back from afk if needed */
	public function afkCheck(int|string $sender, string $message, string $type): void {
		// to stop raising and lowering the cloak messages from triggering afk check
		if (!is_string($sender) || !Util::isValidSender($sender)) {
			return;
		}

		$symbol = $this->settingManager->getString('symbol');
		if (Safe::pregMatches("/^\Q{$symbol}\E?afk(.*)$/i", $message)) {
			return;
		}

		/** @var ?string */
		$afk = $this->buildOnlineQuery($sender, $type)
			->select('afk')
			->pluckStrings('afk')->first();

		if ($afk === null || $afk === '') {
			return;
		}
		$time = explode('|', $afk)[0];
		// $sender is back
		$this->buildOnlineQuery($sender, $type)
			->update(['afk' => '']);
		$msg = B::text(
			B::strong($sender),
			' is back after ',
			B::duration(time() - (int)$time),
			'.',
		);

		if ('priv' === $type) {
			$this->chatBot->sendPrivate($msg);
		} elseif ('guild' === $type) {
			$this->chatBot->sendGuild($msg);
		}
	}

	public function afk(string $sender, string $message, string $type): void {
		$msg = null;
		$symbol = $this->settingManager->getString('symbol');
		$symbolModifier = '';
		if ($this->afkBrbWithoutSymbol) {
			$symbolModifier = '?';
		}
		if (Safe::pregMatches("/^\Q{$symbol}\E{$symbolModifier}afk$/i", $message)) {
			$reason = (string)time();
			$this->buildOnlineQuery($sender, $type)->update(['afk' => $reason]);
			$msg = B::text(B::strong($sender), ' is now AFK.');
		} elseif (count($arr = Safe::pregMatch("/^\Q{$symbol}\E{$symbolModifier}brb(.*)$/i", $message))) {
			$reason = time() . '|brb ' . trim($arr[1]);
			$this->buildOnlineQuery($sender, $type)->update(['afk' => $reason]);
		} elseif (count($arr = Safe::pregMatch("/^\Q{$symbol}\E{$symbolModifier}afk[, ]+(.*)$/i", $message))) {
			$reason = time() . '|' . $arr[1];
			$this->buildOnlineQuery($sender, $type)->update(['afk' => $reason]);
			$msg = B::text(B::strong($sender), ' is now AFK.');
		}

		if ($msg !== null) {
			if ('priv' === $type) {
				$this->chatBot->sendPrivate($msg);
			} elseif ('guild' === $type) {
				$this->chatBot->sendGuild($msg);
			}

			// if 'afk' was used as a command, throw StopExecutionException to prevent
			// normal command handling from occurring
			if ($message[0] === $symbol) {
				throw new StopExecutionException();
			}
		}
	}

	public function addPlayerToOnlineList(string $sender, string $channel, string $channelType): OnlinePlayer {
		$exists = $this->buildOnlineQuery($sender, $channelType)->exists();
		if (!$exists) {
			$this->db->insert(new Online(
				name: $sender,
				channel: $channel,
				channel_type: $channelType,
				added_by: $this->db->getBotname(),
				dt: time(),
			));
		}
		$player = $this->playerManager->findInDb($sender, $this->config->main->dimension);
		if (!isset($player)) {
			$player = new Player(
				charid: 0,
				name: $sender,
			);
		}
		$op = OnlinePlayer::fromPlayer($player);
		$op->online = true;
		$op->pmain = $this->altsController->getMainOf($sender);
		$op->nick = $this->nickController->getNickname($sender);
		return $op;
	}

	public function removePlayerFromOnlineList(string $sender, string $channelType): void {
		$this->buildOnlineQuery($sender, $channelType)->delete();
	}

	/** @return list<OnlineHide> */
	public function getHiddenPlayerMasks(): array {
		return $this->db->table(OnlineHide::getTable())
			->asObjArr(OnlineHide::class);
	}

	/**
	 * Remove all hidden characters from the list
	 *
	 * @param iterable<OnlinePlayer> $characters
	 *
	 * @return list<OnlinePlayer>
	 */
	public function filterHiddenCharacters(iterable $characters, string $group): array {
		$hiddenMasks = $this->getHiddenPlayerMasks();
		$visibleCharacters = [];
		foreach ($characters as $char) {
			if (!$this->charOnHiddenList($group, $char, $hiddenMasks)) {
				$visibleCharacters []= $char;
			}
		}
		return $visibleCharacters;
	}

	/**
	 * Get a page or multiple pages with the online list
	 *
	 * @return list<Content|string>
	 */
	public function getOnlineList(?int $includeRelay=null): array {
		$includeRelay ??= $this->onlineShowRelay;
		$orgData = $this->filterHiddenCharacters($this->getPlayers('guild'), $this->config->general->orgName);
		$orgList = $this->formatData($orgData, $this->onlineShowOrgGuild);

		$privData = $this->filterHiddenCharacters($this->getPlayers('priv'), $this->config->main->character);
		$privList = $this->formatData($privData, $this->onlineShowOrgPriv);

		$relayGroups = $this->groupRelayList($this->relayController->relays);
		$relayOrgInfo = $this->onlineShowOrgGuildRelay;
		$relayList = [];
		foreach ($relayGroups as $group) {
			$groupBy = static::GROUP_OFF;
			if ($this->onlineRelayGroupBy === self::GROUP_BY_ORG_THEN_MAIN) {
				$groupBy = static::GROUP_BY_PLAYER;
			}
			$chars = $this->filterHiddenCharacters($group->chars, $group->label);
			$relayList []= [$group, $this->formatData($chars, $relayOrgInfo, $groupBy)];
		}

		$discData = [];
		if ($this->onlineShowDiscord) {
			$discData = $this->discordGatewayController->getPlayersInVoiceChannels();
		}

		/** @var list<Content> */
		$blocks = [];

		/** @var list<Content> */
		$allianceBlocks = [];
		$totalCount = $orgList->count + $privList->count;
		$totalMain = $orgList->countMains + $privList->countMains;
		$mains = [...$orgList->mains, ...$privList->mains];

		if ($orgList->count > 0) {
			$blocks []= B::section(
				'Org Channel (' . $orgList->countMains . ')'
			)->add(...$orgList->blocks);
		}
		if ($privList->count > 0) {
			$blocks []= B::section(
				'Private Channel (' . $privList->countMains . ')'
			)->add(...$privList->blocks);
		}
		foreach ($discData as $serverName => $channels) {
			$guildCount = 0;
			$serverBlocks = [];
			foreach ($channels as $channel => $users) {
				$channelBlocks = [];
				foreach ($users as $user) {
					$channelBlocks []= $user;
					$guildCount++;
					$totalCount++;
					$totalMain++;
					$mains []= $user;
				}
				if (count($channelBlocks)) {
					$serverBlocks []= B::section($channel)->add(B::p(B::join($channelBlocks, B::br())));
				}
			}
			$blocks []= B::section("{$serverName} ({$guildCount})")->add(...$serverBlocks);
		}

		$allianceTotalCount = 0;
		$allianceTotalMain = 0;
		$allianceMains = [];
		if ($includeRelay !== self::RELAY_OFF) {
			foreach ($relayList as $group) {
				[$relayGroup, $chanList] = $group;
				if ($chanList->count === 0) {
					continue;
				}
				if ($this->onlineRelayGroupBy === self::GROUP_BY_MAIN) {
					$part = B::section(
						B::text(B::strong($relayGroup->label), ' on')
					)->add(...$chanList->blocks);
					$allianceMains []= $relayGroup->label;
					$allianceBlocks []= $part;
				} else {
					$part = B::section(
						...$this->relayTitle($relayGroup, $chanList->count)
					)->add(...$chanList->blocks);
					$allianceMains = [...$allianceMains, ...$chanList->mains];
					if ($includeRelay === self::RELAY_YES) {
						$blocks []= $part;
					} elseif ($includeRelay === self::RELAY_SEPARATE) {
						$allianceBlocks []= $part;
					}
				}
				$allianceTotalCount += $chanList->count;
				$allianceTotalMain += $chanList->countMains;
			}
		}
		if ($this->onlineRelayGroupBy === self::GROUP_BY_MAIN
			&& $includeRelay === self::RELAY_YES
			&& $allianceTotalMain > 0
		) {
			$blocks []= B::section('Alliance (' . $allianceTotalMain . ')')->add(...$allianceBlocks);
		}
		if ($includeRelay !== self::RELAY_SEPARATE) {
			$totalCount += $allianceTotalCount;
			$totalMain += $allianceTotalMain;
			$mains = [...$mains, ...$allianceMains];
		}

		/** @var list<Content|string> */
		$msg = [];
		if ($this->onlineGroupBy === self::GROUP_BY_PLAYER) {
			$totalMain = count(array_unique($mains));
		}
		if ($totalCount > 0) {
			$msg []= B::window('Players Online (' . $totalMain . ')')
				->add(...$blocks)
				->add(B::footer('Originally written by Naturarum (RK2)'))
				->asDocument();
		}
		if ($allianceTotalCount > 0 && $includeRelay === self::RELAY_SEPARATE) {
			$msg []= B::window('Players Online in alliance (' . $allianceTotalMain . ')')
				->add(...$allianceBlocks)
				->asDocument();
		}
		if (!count($msg)) {
			$msg = ['Players Online (0)'];
		}

		/** @var list<Content|string> $msg */
		return $msg;
	}

	public function getOrgInfo(int $showOrgInfo, string $fancyColon, string $guild, string $guild_rank): ?InlineContent {
		return match ($showOrgInfo) {
			3 => B::text(' ', $fancyColon, ' ', $guild !== '' ? $guild : 'Not in an org'),
			2 => $guild !== ''
				? B::text(' ', $fancyColon, ' ', $guild, ' (', $guild_rank, ')')
				: B::text(' ', $fancyColon, ' ', 'Not in an org'),
			1 => $guild !== '' ? B::text(' ', $fancyColon, ' ', $guild_rank) : null,
			default => null,
		};
	}

	/**
	 * Get a colourful representation of the given character's access level,
	 * if the bot is configured to do so.
	 *
	 * Something like `" - Superadmin"` in the Superadmin rank colour
	 *
	 * @param string $name       Character name to get info on
	 * @param string $fancyColon Separator to display in front of the rank color
	 *                           if ranks shall be shown
	 */
	public function getRankInfo(string $name, string $fancyColon): ?InlineContent {
		if (!$this->onlineAdmin) {
			return null;
		}

		$accessLevel = $this->accessManager->getAccessLevelForCharacter($name);
		$displayName = $accessLevel->displayNameUC();
		switch ($accessLevel) {
			case AccessLevel::Superadmin:
				return $this->getRankPiece($this->rankColorSuperadmin, $fancyColon, $displayName);
			case AccessLevel::Admin:
				return $this->getRankPiece($this->rankColorAdmin, $fancyColon, $displayName);
			case AccessLevel::Mod:
				return $this->getRankPiece($this->rankColorMod, $fancyColon, $displayName);
			case AccessLevel::RaidLeader:
				return $this->getRankPiece($this->rankColorRL, $fancyColon, $displayName);
		}
		$raidRank = $this->raidRankController->getSingleAccessLevel($name);
		if (isset($raidRank)) {
			return $this->getRankPiece($this->rankColorRaid, $fancyColon, $raidRank->displayNameUC());
		}
		return null;
	}

	public function getRaidInfo(string $name, string $fancyColon): RaidInfo {
		$mode = $this->onlineRaid;
		if ($mode === 0) {
			return new RaidInfo();
		}
		if (!isset($this->raidController->raid)) {
			return new RaidInfo();
		}
		$inRaid = isset($this->raidController->raid->raiders[$name])
			&& $this->raidController->raid->raiders[$name]->left === null;

		if (($mode & static::RAID_IN) && $inRaid) {
			if ($mode & static::RAID_COMPACT) {
				return new RaidInfo(pre: B::text('[', B::on('R'), '] '));
			}
			return new RaidInfo(post: B::text(' ', $fancyColon, ' ', B::on('in raid')));
		} elseif (($mode & static::RAID_NOT_IN) && !$inRaid) {
			if ($mode & static::RAID_COMPACT) {
				return new RaidInfo(pre: B::text('[', B::off('R'), '] '));
			}
			return new RaidInfo(post: B::text(' ', $fancyColon, ' ', B::off('not in raid')));
		}
		return new RaidInfo();
	}

	public function getAfkInfo(string $afk, string $fancyColon): ?InlineContent {
		if ($afk === '') {
			return null;
		}
		$props = explode('|', $afk, 2);
		// unixtimeToReadable() without seconds: sub-minute remainders are dropped
		$seconds = time() - (int)$props[0];
		$afkTime = B::duration($seconds < 60 ? $seconds : $seconds - $seconds % 60);
		if (!isset($props[1]) || !strlen($props[1])) {
			return B::text(' ', $fancyColon, ' ', B::strong('AFK for ', $afkTime));
		}
		// The reason is stored like the client sent it: escaped, and with links to pasted items
		$reason = StoredText::display($this->markup, StoredText::fromAoml($props[1]));
		return B::text(' ', $fancyColon, ' ', B::strong('AFK for ', $afkTime, ': ', $reason));
	}

	/** @param iterable<array-key,OnlinePlayer> $players */
	public function formatData(iterable $players, int $showOrgInfo, ?int $groupBy=null): OnlineList {
		/** @var Collection<array-key,OnlinePlayer> */
		$players = new Collection($players);
		// false: no group yet, null: the group of the characters without a profession
		$currentGroup = false;
		$separator = '-';
		$list = new OnlineList(
			count: count($players),
			countMains: 0,
			blocks: [],
			mains: [],
		);

		/** @var array<string,int> $factions */
		$factions = [];
		if ($list->count === 0) {
			return $list;
		}
		$groupBy ??= $this->onlineGroupBy;
		if ($groupBy === static::GROUP_BY_FACTION) {
			foreach ($players as $player) {
				$factions[$player->faction->value] ??= 0;
				$factions[$player->faction->value]++;
			}
		}

		/** @var list<Content> */
		$blocks = [];

		/** @var list<InlineContent> */
		$rows = [];

		/** @var null|string|InlineContent $title The rich title of the current group, or null for flat rows */
		$title = null;
		$flushGroup = static function () use (&$blocks, &$rows, &$title): void {
			if (!count($rows)) {
				return;
			}
			$paragraph = B::p(B::join($rows, B::br()));
			if (isset($title)) {
				$blocks []= B::pagebreak();
				$blocks []= B::section($title)->add($paragraph);
				$title = null;
			} else {
				$blocks []= $paragraph;
			}
			$rows = [];
		};
		foreach ($players as $player) {
			if ($groupBy === static::GROUP_BY_PLAYER) {
				if ($currentGroup !== $player->pmain) {
					$flushGroup();
					$list->mains []= $player->pmain;
					$list->countMains++;
					if (isset($player->nick)) {
						$nick = $this->markup->renderTemplate(
							$this->nickController->nickFormat,
							TemplateFormat::AoXml,
							['nick' => $player->nick, 'main' => $player->pmain]
						);
						$title = B::text($nick, ' on');
					} else {
						$title = B::text($player->pmain, ' on');
					}
					$currentGroup = $player->pmain;
				}
			} elseif ($groupBy === static::GROUP_BY_PROFESSION) {
				$list->countMains++;
				if ($currentGroup !== $player->profession?->value) {
					$flushGroup();
					$profIcon = $this->profIcon($player->profession) ?? '? ';
					$title = B::text($profIcon, B::strong($player->profession->value ?? 'Unknown'));
					$currentGroup = $player->profession?->value;
				}
			} elseif ($groupBy === static::GROUP_BY_FACTION) {
				$list->countMains++;
				if ($currentGroup !== $player->faction->value) {
					$flushGroup();
					$factionName = $player->faction->value . ' (' . ($factions[$player->faction->value] ?? 1) . ')';
					$title = B::text(B::style($player->faction->lower(), $factionName));
					$currentGroup = $player->faction->value;
				}
			} else {
				$list->mains []= $player->name;
				$list->countMains++;
			}

			$rankInfo = $this->getRankInfo($player->name, $separator);
			$raidInfo = $this->getRaidInfo($player->name, $separator);
			$afk = $this->getAfkInfo($player->afk ?? '', $separator);

			/** @var list<null|string|InlineContent> */
			$row = [];
			if ($player->profession === null) {
				$row = ['? ', $raidInfo->pre, $player->name];
			} else {
				$orgRank = null;
				if (isset($player->guild, $player->guild_rank)) {
					$orgRank = $this->getOrgInfo($showOrgInfo, $separator, $player->guild, $player->guild_rank);
				}
				if ($groupBy !== static::GROUP_BY_PROFESSION) {
					$row []= $this->profIcon($player->profession);
					$row []= ' ';
				}
				$row []= $raidInfo->pre;
				$row []= $player->name;
				$row []= " - {$player->level}/";
				$row []= B::green($player->ai_level);
				$row []= ' ';
				$row []= $player->profession->short();
				$row []= $orgRank;
			}
			$row = [...$row, $rankInfo, $raidInfo->post, $afk];
			$rows []= B::text(...$row);
		}
		$flushGroup();

		$list->blocks = $blocks;
		return $list;
	}

	/**
	 * Get a list of all online players in a channel
	 *
	 * @return list<OnlinePlayer>
	 */
	public function getPlayers(string $channelType, ?string $limitToBot=null): array {
		$query = $this->db->table(Online::getTable(), 'o')
			->where('o.channel_type', $channelType);
		if (isset($limitToBot)) {
			$query->where('o.added_by', strtolower($limitToBot));
		}
		$online = $query->asObj(Online::class);
		$playersByName = $this->playerManager->searchByNames(
			$this->config->main->dimension,
			...$online->pluckStrings('name')->toList()
		)->keyByString('name');
		$op = $online->map(function (Online $o) use ($playersByName): OnlinePlayer {
			$p = $playersByName->get($o->name);
			$op = OnlinePlayer::fromPlayer($p, $o);
			$op->pmain = $this->altsController->getMainOf($o->name);
			$op->nick = $this->nickController->getNickname($o->name);
			return $op;
		});

		$groupBy = $this->onlineGroupBy;
		if ($groupBy === static::GROUP_BY_PLAYER) {
			$op = $op->sortUsing(static function (OnlinePlayer $op, int $index): string {
				return strtolower($op->nick ?? $op->pmain);
			});
		} elseif ($groupBy === static::GROUP_BY_PROFESSION) {
			$op = $op->sortBy('name')->sortBy('profession');
		} elseif ($groupBy === static::GROUP_BY_FACTION) {
			$op = $op->sortBy('name')->sortBy('faction');
		} else {
			$op = $op->sortBy('name');
		}
		return $op->values()->toList();
	}

	/** Get a list of all people online in all linked channels */
	#[
		Http\Api('/online'),
		Http\GET,
		Http\AccessLevelFrom('online'),
		Http\ApiResult(code: 200, class: 'OnlinePlayers', desc: 'A list of online players')
	]
	public function apiOnlineEndpoint(Request $request): Response {
		$result = new OnlinePlayers(
			org: $this->getPlayers('guild'),
			private_channel: $this->getPlayers('priv'),
		);
		return ApiResponse::create($result);
	}

	/** Get a list of all people online in all linked channels */
	#[ExposeToAI('online_list')]
	public function llmOnlineEndpoint(): OnlinePlayers {
		return new OnlinePlayers(
			org: $this->getPlayers('guild'),
			private_channel: $this->getPlayers('priv'),
		);
	}

	/** The piece showing the access level with its rank colour, or null if the colour is invalid */
	protected function getRankPiece(string $rankColor, string $fancyColon, string $displayName): ?InlineContent {
		$color = ColorSettingHandler::hexOf($rankColor);
		if (!isset($color)) {
			return null;
		}
		return B::text(' ', $fancyColon, ' ', B::color($color, $displayName));
	}

	/**
	 * The icon for a player's profession as a semantic image, or null
	 * if the profession is unknown
	 */
	protected function profIcon(?Profession $profession): ?Image {
		$number = $profession?->toNumber();
		if (!isset($number)) {
			return null;
		}
		return B::img('tdb:GFX_GUI_ICON_PROFESSION_' . $number);
	}

	/**
	 * Group the relay online list as configured
	 *
	 * @param array<string,Relay> $relays
	 *
	 * @return list<OnlineRelayGroup>
	 */
	protected function groupRelayList(array $relays): array {
		$groupBy = $this->onlineRelayGroupBy;

		/** @var array<string,array{icon:?Image,chars:array<string,OnlinePlayer>}> */
		$byLabel = [];
		foreach ($relays as $relayKey => $relay) {
			$this->logger->info('Getting online list for relay {relay}', [
				'relay' => $relay->getName(),
			]);
			$online = $relay->getOnlineList();
			if ($this->onlineRelayUseLocalMain) {
				$online = $this->getLocalAltsForRemote($online);
			}
			$this->logger->info('Got {numOnline} characters online in total on {relay}', [
				'numOnline' => array_sum(array_map('count', array_values($online))),
				'relay' => $relay->getName(),
			]);
			foreach ($online as $chanName => $onlineChars) {
				$this->logger->info('{numOnline} characters online in {relay}.{channel}', [
					'relay' => $relay->getName(),
					'channel' => $chanName,
					'numOnline' => count($onlineChars),
					'characters' => $onlineChars,
				]);
				$label = 'Alliance';
				$icon = null;
				if ($groupBy === self::GROUP_BY_ORG || $groupBy === self::GROUP_BY_ORG_THEN_MAIN) {
					$label = $chanName;
				}
				$chars = array_values($onlineChars);
				foreach ($chars as $char) {
					if ($groupBy === self::GROUP_BY_PROFESSION) {
						$label = $char->profession->value ?? 'Unknown';
						$icon = $this->profIcon($char->profession);
					} elseif ($groupBy === self::GROUP_BY_MAIN) {
						/** @var string */
						$label = $char->nick ?? $char->pmain ?? $char->name;
					}
					$byLabel[$label] ??= ['icon' => $icon, 'chars' => []];
					if (!isset($byLabel[$label]['icon'])) {
						$byLabel[$label]['icon'] = $icon;
					}
					$byLabel[$label]['chars'][$char->name] = $char;
				}
			}
		}

		/** @var list<OnlineRelayGroup> */
		$result = [];
		foreach ($byLabel as $label => ['icon' => $icon, 'chars' => $chars]) {
			$groupChars = array_values($chars);
			usort($groupChars, static function (OnlinePlayer $a, OnlinePlayer $b): int {
				return strcasecmp($a->name, $b->name);
			});
			$result []= new OnlineRelayGroup(icon: $icon, label: $label, chars: $groupChars);
		}
		uasort($result, static function (OnlineRelayGroup $a, OnlineRelayGroup $b): int {
			return strcasecmp($a->label, $b->label);
		});

		return array_values($result);
	}

	/**
	 * The title pieces of a relay group's section
	 *
	 * @return list<string|InlineContent>
	 */
	private function relayTitle(OnlineRelayGroup $group, int $count): array {
		$pieces = [];
		if (isset($group->icon)) {
			$pieces []= $group->icon;
			$pieces []= ' ';
		} elseif ($this->onlineRelayGroupBy === self::GROUP_BY_PROFESSION) {
			// characters without a known profession had a literal "?" icon
			$pieces []= '?';
			$pieces []= ' ';
		}
		$pieces []= $group->label;
		$pieces []= ' (' . $count . ')';
		return $pieces;
	}

	/**
	 * Replace the main of each character in a relay online list with
	 * this bot's known main of that main.
	 *
	 * @param iterable<string,iterable<string,OnlinePlayer>> $onlineChars
	 *
	 * @return array<string,array<string,OnlinePlayer>>
	 */
	private function getLocalAltsForRemote(iterable $onlineChars): array {
		$result = [];
		foreach ($onlineChars as $relay => $charLists) {
			$result[$relay] = [];
			foreach ($charLists as $name => $char) {
				$newChar = clone $char;
				$main = $this->altsController->getMainOf($char->pmain);
				$newChar->pmain = $main;
				$newChar->nick = $this->nickController->getNickname($main);
				$result[$relay][$name] = $newChar;
			}
		}
		return $result;
	}

	/** @param iterable<OnlineHide> $hiddenMasks */
	private function charOnHiddenList(string $group, OnlinePlayer $char, iterable $hiddenMasks): bool {
		foreach ($hiddenMasks as $mask) {
			$fullName = $char->name;
			if (str_contains($mask->mask, '.') && isset($char->guild)) {
				$fullName = "{$group}.{$fullName}";
			}
			$matches = fnmatch($mask->mask, $fullName, \FNM_CASEFOLD);
			$this->logger->info('Checking mask {mask} against {fullName}: {result}', [
				'mask' => $mask->mask,
				'fullName' => $fullName,
				'result' => $matches ? 'match' : 'no match',
			]);
			if ($matches) {
				return true;
			}
		}
		return false;
	}
}
