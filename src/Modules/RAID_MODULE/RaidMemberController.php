<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE;

use function Amp\async;
use function Amp\Future\await;

use Amp\Sync\KeyedMutex;
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Package;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	DB,
	DBSchema\Player,
	EventManager,
	Events\LeaveMyPrivEvent,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	ParamClass\PCharacter,
	RouteResult,
	Routing\Source,
	Types\AccessLevel,
};

#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Member'),
	NCA\DefineCommand(
		command: RaidMemberController::CMD_RAID_JOIN_LEAVE,
		accessLevel: AccessLevel::Member,
		description: 'Join or leave the raid',
	),
	NCA\DefineCommand(
		command: RaidMemberController::CMD_RAID_KICK_ADD,
		accessLevel: AccessLevel::RaidLeader1,
		description: 'Add or remove someone from/to the raid',
	),

	NCA\EmitsMessages('raid', 'join'),
	NCA\EmitsMessages('raid', 'leave'),
	NCA\EmitsMessages('raid', 'kick'),
]
class RaidMemberController extends ModuleInstance {
	public const string CMD_RAID_JOIN_LEAVE = 'raid join/leave';
	public const string CMD_RAID_KICK_ADD = 'raid kick/add';

	public const int ANNOUNCE_OFF = 0;
	public const int ANNOUNCE_RAID_FULL = 1;
	public const int ANNOUNCE_RAID_OPEN = 2;

	/** Send a tell to people being added/removed to/from the raid */
	#[NCA\Setting\Boolean]
	public bool $raidInformMemberBeingAdded = true;

	/** Allow people to join the raids on more than one character */
	#[NCA\Setting\Boolean(help: 'multijoin.aoxml')]
	public bool $raidAllowMultiJoining = true;

	/** Announce that the raid is full when max members is set */
	#[NCA\Setting\Options(
		options: [
			'Off' => self::ANNOUNCE_OFF,
			'When raid is full' => self::ANNOUNCE_RAID_FULL,
			'When raid is full and has space again' => self::ANNOUNCE_RAID_FULL|self::ANNOUNCE_RAID_OPEN,
		],
		accessLevel: AccessLevel::RaidAdmin2,
	)]
	public int $raidAnnounceFull = 0;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private RaidController $raidController;

	#[NCA\Inject]
	private RaidBlockController $raidBlockController;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private KeyedMutex $mutex;

	/** Resume an old raid after a bot restart */
	public function resumeRaid(Raid $raid): void {
		$this->db->table(RaidMember::getTable())
			->where('raid_id', $raid->raid_id)
			->whereNull('left')
			->update(['left' => time()]);

		$raid->raiders = $this->db->table(RaidMember::getTable())
			->where('raid_id', $raid->raid_id)
			->asObj(RaidMember::class)
			->keyByString('player')->toArray();
	}

	/** Add player $player to the raid by player $sender */
	public function joinRaid(string $sender, string $player, ?string $source, bool $force=false): ?Content {
		$raid = $this->raidController->raid;
		if ($raid === null || !isset($raid->raid_id)) {
			return B::error(RaidController::ERR_NO_RAID);
		}
		if (isset($raid->raiders[$player])
			&& $raid->raiders[$player]->left === null) {
			if ($sender !== $player) {
				return B::formatError('{player} is already in the raid.', player: $player);
			}
			return B::error('You are already in the raid.');
		}
		if (!$this->chatBot->inChatlist($player)) {
			if ($sender !== $player) {
				return B::formatError('{player} is not in the private group.', player: $player);
			}
			return B::error('You are not in the private group.');
		}
		$isBlocked = $this->raidBlockController->isBlocked($player, RaidBlockController::JOIN_RAIDS);
		if ($isBlocked && $sender === $player && !$force) {
			return B::error('You are currently blocked from joining raids.');
		}
		if (!$this->raidAllowMultiJoining) {
			$alts = $this->altsController->getAltInfo($player)->getAllValidated($player);
			foreach ($alts as $alt) {
				if (isset($raid->raiders[$alt])
					&& $raid->raiders[$alt]->left === null) {
					if ($sender !== $player) {
						return B::formatError('{player} is already in the raid with {alt}.', player: $player, alt: $alt);
					}
					return B::formatError('You are already in the raid with {alt}.', alt: $alt);
				}
			}
		}
		$numRaiders = $raid->numActiveRaiders();
		$raidIsFull = isset($raid->max_members) && $raid->max_members > 0 && $numRaiders >= $raid->max_members;
		$slots = '';
		if (isset($raid->max_members) && $raid->max_members > 0) {
			$slots = ' (' . ($numRaiders + 1) . "/{$raid->max_members} slots)";
		}
		if (($raid->locked || $raidIsFull) && $sender === $player && !$force) {
			$admin = null;
			if (isset($source) && strncmp($source, 'aopriv', 6) === 0) {
				$admin = B::text(
					' [',
					B::window('Admin controls')
						->add(B::p(B::cmd("raid add {$player}", "Add {$player} to the raid")))
						->link('admin'),
					']',
				);
			}
			if ($raid->locked) {
				return B::formatError('The raid is currently <off>locked</off>.{admin}', admin: $admin);
			}
			return B::formatError(
				'The raid is currently <off>full</off> with {raiders}/{max} players.{admin}',
				raiders: $numRaiders,
				max: $raid->max_members,
				admin: $admin,
			);
		}
		if (!isset($raid->raiders[$player])) {
			$raider = new RaidMember(
				player: $player,
				raid_id: $raid->raid_id,
			);
			$raid->raiders[$player] = $raider;
		} else {
			$raid->raiders[$player]->joined = time();
			$raid->raiders[$player]->left = null;
		}
		$this->eventManager->dispatch(new RaidJoinEvent(raid: $raid, player: $player));
		$this->db->insert(new RaidMember(
			raid_id: $raid->raid_id,
			player: $player,
			joined: time(),
		));
		$msg = null;
		if ($force) {
			if ($this->raidInformMemberBeingAdded) {
				$this->chatBot->sendMassTell(B::format('You were <on>added</on> to the raid by {sender}.', sender: $sender), $player);
			}
			$routed = $this->routeMessage('join', B::format(
				'<strong>{player}</strong> was <on>added</on> to the raid by {sender}{slots}.',
				player: $player,
				sender: $sender,
				slots: $slots,
			));
			if ($routed !== RouteResult::Delivered) {
				$msg = B::format('<strong>{player}</strong> was <on>added</on> to the raid{slots}.', player: $player, slots: $slots);
			}
		} else {
			$this->routeMessage('join', B::format(
				'<strong>{player}</strong> has <on>joined</on> the raid{slots} :: {link}',
				player: $player,
				slots: $slots,
				link: $this->raidController->raidInformationLink($raid),
			));
			$this->chatBot->sendMassTell(B::format('You have <strong>joined</strong> the raid.'), $player);
		}
		$numRaiders++;
		if ($numRaiders === $raid->max_members && ($this->raidAnnounceFull & self::ANNOUNCE_RAID_FULL)) {
			$fullMsg = B::format(
				'The raid is now <off>full</off> with {raiders}/{max} members.',
				raiders: $numRaiders,
				max: $raid->max_members,
			);
			$routed = $this->routeMessage('join', $fullMsg);
			if ($routed !== RouteResult::Delivered) {
				return isset($msg) ? B::text($msg, B::br(), $fullMsg) : $fullMsg;
			}
		}
		return $msg;
	}

	/** Remove player $player from the raid by player $sender */
	public function leaveRaid(?string $sender, string $player): ?Content {
		$raid = $this->raidController->raid;
		if ($raid === null) {
			return B::error(RaidController::ERR_NO_RAID);
		}
		if (!isset($raid->raiders[$player])
			|| $raid->raiders[$player]->left !== null) {
			if ($sender !== $player) {
				return B::formatError('{player} is currently not in the raid.', player: $player);
			}
			return B::error('You are currently not in the raid.');
		}
		$numRaiders = $raid->numActiveRaiders();
		$slots = '';
		if (isset($raid->max_members) && $raid->max_members > 0) {
			$slots = ' (' . ($numRaiders - 1) . "/{$raid->max_members} slots)";
		}
		$raid->raiders[$player]->left = time();
		$this->db->table(RaidMember::getTable())
			->where('raid_id', $raid->raid_id)
			->where('player', $player)
			->whereNull('left')
			->update(['left' => $raid->raiders[$player]->left]);
		$msg = null;
		if ($sender !== $player) {
			if ($this->raidInformMemberBeingAdded && isset($sender)) {
				$this->chatBot->sendMassTell(B::format('You were <off>removed</off> from the raid by {sender}.', sender: $sender), $player);
			}
			$leaveType = isset($sender) ? 'kick' : 'leave';
			$removed = B::format('<strong>{player}</strong> was <off>removed</off> from the raid{slots}.', player: $player, slots: $slots);
			$routed = $this->routeMessage($leaveType, $removed);
			if ($routed !== RouteResult::Delivered) {
				$msg = $removed;
			}
		} else {
			$this->routeMessage('leave', B::format('<strong>{player}</strong> has <off>left</off> the raid{slots}.', player: $player, slots: $slots));
		}
		$this->eventManager->dispatch(new RaidLeaveEvent(raid: $raid, player: $player));
		if ($numRaiders === $raid->max_members && ($this->raidAnnounceFull & self::ANNOUNCE_RAID_OPEN)) {
			$openMsg = B::format('The raid is <on>no longer full</on>!');
			$routed = $this->routeMessage('leave', $openMsg);
			if ($routed !== RouteResult::Delivered) {
				return isset($msg) ? B::text($msg, B::br(), $openMsg) : $openMsg;
			}
		}
		return $msg;
	}

	/** Join the currently running raid */
	#[NCA\HandlesCommand(self::CMD_RAID_JOIN_LEAVE, RaidController::MUTEX)]
	#[NCA\Help\Group('raid-members')]
	public function raidJoinCommand(
		CmdContext $context,
		#[Str('join')] string $action
	): void {
		$reply = $this->joinRaid($context->char->name, $context->char->name, $context->source, false);
		if ($reply !== null) {
			if ($context->isDM()) {
				$this->chatBot->sendMassTell($reply, $context->char->name);
			} else {
				$context->reply($reply);
			}
		}
	}

	/** Leave the currently running raid */
	#[NCA\HandlesCommand(self::CMD_RAID_JOIN_LEAVE, RaidController::MUTEX)]
	#[NCA\Help\Group('raid-members')]
	public function raidLeaveCommand(
		CmdContext $context,
		#[Str('leave')] string $action
	): void {
		$reply = $this->leaveRaid($context->char->name, $context->char->name);
		if ($reply !== null) {
			if ($context->isDM()) {
				$this->chatBot->sendMassTell($reply, $context->char->name);
			} else {
				$context->reply($reply);
			}
		}
	}

	/** Add someone to the raid, even if they currently cannot join, because it is locked */
	#[NCA\HandlesCommand(self::CMD_RAID_KICK_ADD, RaidController::MUTEX)]
	#[NCA\Help\Group('raid-members')]
	public function raidAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter ...$char
	): void {
		/** @var list<Content> */
		$messages = [];
		foreach ($char as $character) {
			$reply = $this->joinRaid($context->char->name, $character(), $context->source, true);
			if ($reply !== null) {
				$messages []= $reply;
			}
		}
		if (count($messages) === 0) {
			return;
		}
		if (count($messages) === 1) {
			$context->reply($messages[0]);
			return;
		}
		$list = B::ul();
		foreach ($messages as $message) {
			$list->addItem($message);
		}
		$context->reply(B::window('Results')->add($list)->asDocument());
	}

	/** Kick someone from the raid */
	#[NCA\HandlesCommand(self::CMD_RAID_KICK_ADD, RaidController::MUTEX)]
	#[NCA\Help\Group('raid-members')]
	public function raidKickCommand(
		CmdContext $context,
		#[Str('kick', 'rem', 'del')] string $action,
		PCharacter $char
	): void {
		$reply = $this->leaveRaid($context->char->name, $char());
		if ($reply !== null) {
			$context->reply($reply);
		}
	}

	/**
	 * Warn everyone on the private channel who's not in the raid $raid
	 *
	 * @return list<string>
	 */
	public function sendNotInRaidWarning(Raid $raid): array {
		/** @var list<string> */
		$notInRaid = [];
		$allowMultilog = $this->raidAllowMultiJoining;
		foreach ($this->chatBot->getChatlist() as $player => $online) {
			$alts = [$player];
			if (!$allowMultilog) {
				$alts = $this->altsController->getAltInfo($player)->getAllValidated($player);
			}
			$inRaid = false;
			foreach ($alts as $alt) {
				if (isset($raid->raiders[$alt]) && $raid->raiders[$alt]->left === null) {
					$inRaid = true;
					break;
				}
			}
			if (!$inRaid) {
				$notInRaid []= $player;
			}
		}
		if (!count($notInRaid)) {
			return [];
		}
		foreach ($notInRaid as $player) {
			$this->chatBot->sendMassTell(
				B::format(
					'::: <red>Attention</red> ::: <strong>You are not in the running raid!</strong> :: {link}',
					link: $this->raidController->raidInformationLink($raid),
				),
				$player
			);
		}
		return $notInRaid;
	}

	/**
	 * kick everyone on the private channel who's not in the raid $raid
	 *
	 * @return list<string>
	 */
	public function kickNotInRaid(Raid $raid, bool $all): array {
		/** @var list<string> */
		$notInRaid = [];
		foreach ($this->chatBot->getChatlist() as $player => $online) {
			if (isset($raid->raiders[$player])) {
				// Is or was in the running raid. Could still rejoin
				if (!$all || !isset($raid->raiders[$player]->left)) {
					continue;
				}
			}
			$uid = $this->chatBot->getUid($player);
			if (!isset($uid)) {
				continue;
			}
			$this->chatBot->sendPackage(
				package: new Package\Out\PrivateChannelKick(charId: $uid)
			);
			$notInRaid []= $player;
		}
		return $notInRaid;
	}

	/** The link to the list of everyone who is or was in the raid, with their points */
	public function raidListLink(Raid $raid): InlineContent {
		ksort($raid->raiders);
		$list = B::ul();
		foreach ($raid->raiders as $player => $raider) {
			$points = ($raider->pointsIndividual !== 0)
				? sprintf(' [Points: %d / %+d] ', $raider->pointsRewarded, $raider->pointsIndividual)
				: " [Points: {$raider->pointsRewarded}] ";
			if (isset($raider->left)) {
				$list->addItem(B::strong($raider->player), $points, B::off('left'));
				continue;
			}
			$list->addItem(
				B::strong($raider->player),
				$points,
				B::on('active'),
				' [',
				B::cmd("raid kick {$player}", 'Kick'),
				']',
				$this->raidBlockController->isBlocked($player, RaidBlockController::POINTS_GAIN)
					? ' :: blocked from ' . $this->raidBlockController->blockToString(RaidBlockController::POINTS_GAIN)
					: null,
			);
		}
		return B::window('Raid User List')->add($list)->link('click to view');
	}

	/** The reply to !raid list: how many are in the raid, and the list of them */
	public function raidList(Raid $raid): InlineContent {
		$active = 0;
		$inactive = 0;
		foreach ($raid->raiders as $raider) {
			if (isset($raider->left)) {
				$inactive++;
			} else {
				$active++;
			}
		}
		return B::format(
			'<strong>{active}</strong> active and <strong>{inactive}</strong> inactive {players} in the raid :: {link}',
			active: $active,
			inactive: $inactive,
			players: ($active + $inactive === 1) ? 'player' : 'players',
			link: $this->raidListLink($raid),
		);
	}

	/** The reply to !raid check: who is in the raid, with a link to check they are near */
	public function raidCheck(Raid $raid): InlineContent {
		$activeNames = [];
		foreach ($raid->raiders as $player => $raider) {
			if ($raider->left === null) {
				$activeNames[$raider->player] = async($this->playerManager->byName(...), $raider->player);
			}
		}

		/** @var array<string,?Player> */
		$activePlayers = await($activeNames);
		ksort($activePlayers);
		if (count($activePlayers) === 0) {
			return B::format('<strong>No</strong> players in the raid');
		}
		$list = B::ul();
		foreach ($activePlayers as $name => $pInfo) {
			if ($pInfo === null) {
				continue;
			}
			$list->addItem(
				isset($pInfo->profession)
					? B::img('tdb:GFX_GUI_ICON_PROFESSION_' . $pInfo->profession->toNumber())
					: '?',
				" {$pInfo->name} - {$pInfo->level}/{$pInfo->ai_level} ",
				$pInfo->faction->styled(),
				' [',
				B::cmd("raid kick {$name}", 'Raid Kick'),
				']',
			);
		}
		$window = B::window('Players in the raid')->add(
			B::p('Send not-in-raid warning: ', B::cmd('raid notin', 'raid notin')),
			B::p(B::client('/assist ' . implode(' \\n /assist ', array_keys($activePlayers)), 'Check all raid members')),
			$list,
		);
		return B::format(
			'<strong>{count}</strong> {players} in the raid :: {link}',
			count: count($activePlayers),
			players: (count($activePlayers) !== 1) ? 'players' : 'player',
			link: $window->link('click to view'),
		);
	}

	/** Remove players from the raid when they leave the channel */
	#[NCA\HandlesEvent]
	public function leavePrivateChannelMessageEvent(LeaveMyPrivEvent $eventObj): void {
		$lock = $this->mutex->acquire(RaidController::MUTEX);
		try {
			$this->leaveRaid(null, $eventObj->sender);
		} finally {
			$lock->release();
		}
	}

	protected function routeMessage(string $type, string|Content $message): RouteResult {
		$rMessage = $this->markup->routableMessage($message);
		$rMessage->prependPath(new Source('raid', $type));
		return $this->messageHub->handle($rMessage);
	}
}
