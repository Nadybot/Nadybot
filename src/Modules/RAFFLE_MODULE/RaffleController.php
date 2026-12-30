<?php

declare(strict_types=1);

namespace Nadybot\Modules\RAFFLE_MODULE;

use Amp\Sync\KeyedMutex;
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\{WidgetBuilder, WindowBuilder};
use AO\SendPriority;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	EventManager,
	Events\Event,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Nadybot,
	ParamClass\PDuration,
	PrivateChannelCommandReply,
	Safe,
	Types\AccessLevel,
	Util,
};
use Nadybot\Core\Markup\Widgets\Frame;
use Nadybot\Core\ParamClass\PCommandLine;
use Nadybot\Modules\RAID_MODULE\RaidController;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'raffle',
		accessLevel: AccessLevel::Guest,
		description: 'Join or leave raffles',
	),
	NCA\DefineCommand(
		command: RaffleController::CMD_RAFFLE_MANAGE,
		accessLevel: AccessLevel::Guest,
		description: 'Raffle off items to players',
	),
]
class RaffleController extends ModuleInstance {
	/** @var string */
	public const string NO_RAFFLE_ERROR = 'There is no active raffle.';

	public const string CMD_RAFFLE_MANAGE = 'raffle manage';

	/** @var string */
	private const string MUTEX = 'raffle';

	/** Raffles automatically end after some time */
	#[NCA\Setting\Boolean]
	public bool $raffleEndsAutomatically = true;

	/** Time after which a raffle ends automatically (if enabled) */
	#[NCA\Setting\Time(options: ['1m', '2m', '3m', '4m', '5m'])]
	public int $defaultraffletime = 3 * 60;

	/** How much time between each raffle announcement */
	#[NCA\Setting\Time(options: [
		'10s',
		'20s',
		'30s',
		'45s',
		'1m',
		'2m',
		'3m',
		'4m',
		'5m',
		'10m',
	])]
	public int $raffleAnnounceFrequency = 30;

	/** Announce whenever someone joins or leaves the raffle */
	#[NCA\Setting\Boolean]
	public bool $raffleAnnounceParticipants = true;

	/** Bonus to next roll for a lost raffle */
	#[NCA\Setting\Options(options: [
		'0' => 0,
		'1' => 1,
		'2' => 2,
		'5' => 5,
		'10' => 10,
	])]
	public int $raffleBonusPerLoss = 0;

	/** Share raffle bonus points between alts */
	#[NCA\Setting\Boolean]
	public bool $shareRaffleBonusOnAlts = true;

	/** If a raid is running, only raiders may join the raffle */
	#[NCA\Setting\Boolean]
	public bool $raffleAllowOnlyRaiders = false;

	/** Rank required to cancel other people's raffle */
	#[NCA\Setting\Rank]
	public AccessLevel $raffleCancelotherRank = AccessLevel::Mod;

	/** Players are allowed to join for multiple items */
	#[NCA\Setting\Boolean]
	public bool $raffleAllowMultiJoin = true;

	public ?Raffle $raffle = null;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private RaidController $raidController;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private KeyedMutex $mutex;

	public function getRaffleAdminWindow(string $sender): WindowBuilder {
		$timerButtons = [];
		foreach (['20s', '30s', '40s', '1m', '2m'] as $time) {
			$timerButtons []= B::text('[', B::cmd("raffle timer {$time}", $time), ']');
		}
		$window = B::window('Raffle Admin Menu');
		$window->add(
			B::section('Join / Leave', B::join([
				B::cmd('raffle join', 'Join the raffle'),
				B::cmd('raffle leave', 'Leave the raffle'),
			], B::br())),
			B::section('Announce', B::join([
				B::cmd('raffle announce', 'Announce raffle'),
				B::cmd("raffle announce {$sender}'s raffle will be closing soon", 'Announce raffle closing soon'),
				B::cmd("raffle announce {$sender}'s raffle is still running", 'Announce raffle still open'),
			], B::br())),
			B::section(
				'End the raffle',
				B::join([
					B::cmd('raffle cancel', 'Cancel the raffle'),
					B::cmd('raffle end', 'Show winners'),
					B::text('Set a timer: ', B::join($timerButtons, ' ')),
				], B::br()),
			),
		);
		return $window;
	}

	/**
	 * Start a raffle for one or more items
	 *
	 * Use 'item1', 'item2' to raffle items separately
	 * Use 'item1'+'item2'[+'item3']... to raffle multiple items as a group
	 * Use &lt;number&gt;x 'item/group' to raffle more than one of an item or group
	 * Use 0x 'item/group' to raffle an unlimited number of an item or group
	 * Use &lt;duration&gt; 'items/groups' to start with a custom timer
	 */
	#[NCA\HandlesCommand(self::CMD_RAFFLE_MANAGE, self::MUTEX)]
	#[NCA\Help\Example('raffle start Alpha Box')]
	#[NCA\Help\Example('raffle start Alpha Box, Beta Box')]
	#[NCA\Help\Example('raffle start 3x Alpha Box, 3x Beta Box')]
	#[NCA\Help\Example('raffle start 3x Alpha Box+Beta Box')]
	#[NCA\Help\Example('raffle start 0x Loot order')]
	#[NCA\Help\Example('raffle start 30s ACDC')]
	public function raffleStartCommand(
		CmdContext $context,
		#[Str('start')] string $action,
		PCommandLine $raffleString
	): void {
		if (isset($this->raffle)) {
			$msg = B::error('There is already a raffle in progress.');
			$context->reply($msg);
			return;
		}

		$duration = null;
		if ($this->raffleEndsAutomatically) {
			$duration = $this->defaultraffletime;
		}
		$items = $raffleString();
		$maybeDuration = explode(' ', $items)[0];
		if (($raffleTime = Util::parseTime($maybeDuration)) > 0) {
			$duration = $raffleTime;
			$items = Safe::pregReplace('/^.+? /', '', $items);
		}
		$start = time();
		$raffle = $this->raffle = new Raffle(
			raffler: $context->char->name,
			start: $start,
			end: isset($duration) ? $start + $duration : null,
			sendto: $context,
			announceInterval: $this->raffleAnnounceFrequency,
			allowMultiJoin: $this->raffleAllowMultiJoin,
		);
		$raffle->fromString($items);
		if ($context->isDM()) {
			$raffle->sendto = new PrivateChannelCommandReply(
				$this->chatBot,
				$this->config->main->character
			);
		}
		$event = new RaffleStartEvent(raffle: $raffle);
		$this->eventManager->dispatch($event);

		$this->announceRaffleStart($raffle);
		$this->chatBot->sendTell(
			B::p('You can control the raffle via the ', $this->getRaffleAdminWindow($context->char->name)->link(), '.'),
			$context->char->name,
			SendPriority::High,
		);
	}

	/**
	 * Add one or more items to a running raffle, or start a new one
	 *
	 * Use 'item1', 'item2' to raffle items separately
	 * Use 'item1'+'item2'[+'item3']... to raffle multiple items as a group
	 * Use &lt;number&gt;x 'item/group' to raffle more than one of an item or group
	 * Use 0x 'item/group' to raffle an unlimited number of an item or group
	 * Use &lt;duration&gt; 'items/groups' to start with a custom timer
	 */
	#[NCA\HandlesCommand(self::CMD_RAFFLE_MANAGE, self::MUTEX)]
	#[NCA\Help\Example('raffle add Alpha Box')]
	#[NCA\Help\Example('raffle add Alpha Box, Beta Box')]
	#[NCA\Help\Example('raffle add 3x Alpha Box, 3x Beta Box')]
	#[NCA\Help\Example('raffle add 3x Alpha Box+Beta Box')]
	#[NCA\Help\Example('raffle add 0x Loot order')]
	#[NCA\Help\Example('raffle add 30s ACDC')]
	public function raffleAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCommandLine $raffleString
	): void {
		$currentRaffle = $this->raffle;
		$duration = null;
		if ($this->raffleEndsAutomatically) {
			$duration = $this->defaultraffletime;
		}
		$items = $raffleString();
		$maybeDuration = explode(' ', $items)[0];
		if (($raffleTime = Util::parseTime($maybeDuration)) > 0) {
			$duration = $raffleTime;
			$items = Safe::pregReplace('/^.+? /', '', $items);
		}
		$start = time();
		$raffle = new Raffle(
			start: $start,
			raffler: $context->char->name,
			end: isset($duration) ? $start + $duration : null,
			sendto: $context,
			announceInterval: $this->raffleAnnounceFrequency,
			allowMultiJoin: $this->raffleAllowMultiJoin,
		);
		$raffle->fromString($items);
		if ($context->isDM()) {
			$raffle->sendto = new PrivateChannelCommandReply(
				$this->chatBot,
				$this->config->main->character
			);
		}
		if (!isset($currentRaffle)) {
			$this->raffle = $raffle;
			$event = new RaffleStartEvent(raffle: $raffle);
			$this->eventManager->dispatch($event);
			$this->announceRaffleStart($raffle);
			$this->chatBot->sendTell(
				B::p('You can control the raffle via the ', $this->getRaffleAdminWindow($context->char->name)->link(), '.'),
				$context->char->name,
				SendPriority::High,
			);
			return;
		}
		foreach ($raffle->slots as $slot) {
			$oldSlot = $currentRaffle->getMatchingSlot($slot);
			if (isset($oldSlot)) {
				$oldSlot->amount += $slot->amount;
			} else {
				$currentRaffle->slots[] = $slot;
			}
		}
		$event = new RaffleAddEvent(raffle: $raffle);
		$this->eventManager->dispatch($event);
		$this->announceRaffleAdd($currentRaffle, $raffle);
	}

	public function announceRaffleStart(Raffle $raffle): void {
		$joinWindow = $this->getJoinLeaveWindow();
		$parts = [
			B::br(),
			B::yellow(':::'), ' ', B::red("{$raffle->raffler} has started a raffle"), ' ', B::yellow(':::'),
			B::br(),
			$this->framedRaffle($raffle),
			B::br(),
		];
		if (isset($raffle->end) && $raffle->end > 0) {
			array_push(
				$parts,
				'The raffle will end in ',
				B::strong(B::duration($raffle->end - $raffle->start)),
				' :: [',
				$joinWindow->link('Join'),
				']',
			);
		} else {
			$parts []= $joinWindow->link('Join the raffle');
		}
		$raffle->sendto->reply(B::p(...$parts));
	}

	/** Cancel the running raffle immediately, no one wins */
	#[NCA\HandlesCommand(self::CMD_RAFFLE_MANAGE, self::MUTEX)]
	public function raffleCancelCommand(
		CmdContext $context,
		#[Str('cancel', 'stop')] string $action
	): void {
		$raffle = $this->raffle;
		if (!isset($raffle)) {
			$context->reply(B::error(static::NO_RAFFLE_ERROR));
			return;
		}

		$cancelMinRank = $this->raffleCancelotherRank;
		if (($raffle->raffler !== $context->char->name) && !$this->accessManager->checkAccess($context->char->name, $cancelMinRank)) {
			$context->reply(B::formatError(
				'Only the owner or a {rank} may cancel the raffle.',
				rank: $cancelMinRank->displayName(),
			));
			return;
		}
		$raffle->sendto->reply(B::p(
			'The raffle was ',
			B::off('cancelled'),
			' by ',
			B::strong($context->char->name),
			'.',
		));
		$event = new RaffleCancelEvent(raffle: $raffle);
		$this->eventManager->dispatch($event);
		$this->raffle = null;
	}

	/** End the raffle immediately and post the results */
	#[NCA\HandlesCommand(self::CMD_RAFFLE_MANAGE, self::MUTEX)]
	public function raffleEndCommand(
		CmdContext $context,
		#[Str('end')] string $action
	): void {
		if (!isset($this->raffle)) {
			$context->reply(B::error(static::NO_RAFFLE_ERROR));
			return;
		}

		if (
			($this->raffle->raffler !== $context->char->name)
			&& !$this->accessManager->checkAccess($context->char->name, AccessLevel::Mod)
		) {
			$msg = B::error('Only the owner or a moderator may end the raffle.');
			$context->reply($msg);
			return;
		}

		$this->endRaffle();
	}

	/**
	 * Set or modify the raffle timer
	 *
	 * If the timer was unset before, the bot will immediately start it now
	 */
	#[NCA\HandlesCommand(self::CMD_RAFFLE_MANAGE, self::MUTEX)]
	public function raffleTimerCommand(
		CmdContext $context,
		#[Str('timer')] string $action,
		PDuration $duration
	): void {
		if (!isset($this->raffle)) {
			$context->reply(B::error(static::NO_RAFFLE_ERROR));
			return;
		}

		if (
			($this->raffle->raffler !== $context->char->name)
			&& !$this->accessManager->checkAccess($context->char->name, AccessLevel::Mod)
		) {
			$msg = B::error('Only the owner or a moderator may set or change the raffle timer.');
			$context->reply($msg);
			return;
		}
		$time = $duration->toSecs();
		if ($time === 0) {
			$context->reply(B::formatError('<kbd>{duration}</kbd> is not a valid time interval.', duration: (string)$duration));
			return;
		}
		$this->raffle->end = time() + $time;

		$this->raffle->sendto->reply(B::p(
			B::strong($context->char->name),
			' has started a raffle timer for ',
			B::duration($time),
			'.',
		));
		$this->announceRaffle();
	}

	/** See what's being raffled */
	#[NCA\HandlesCommand(self::CMD_RAFFLE_MANAGE, self::MUTEX)]
	public function raffleShowCommand(
		CmdContext $context,
		#[Str('show')] string $action,
	): void {
		$context->reply($this->getRaffleAnnouncement());
	}

	/** Announce the raffle, optionally with an extra message */
	#[NCA\HandlesCommand(self::CMD_RAFFLE_MANAGE, self::MUTEX)]
	public function raffleAnnounceCommand(
		CmdContext $context,
		#[Str('announce')] string $action,
		?string $message
	): void {
		if (!isset($this->raffle)) {
			$context->reply(B::error(static::NO_RAFFLE_ERROR));
			return;
		}

		if (
			($this->raffle->raffler !== $context->char->name)
			&& !$this->accessManager->checkAccess($context->char->name, AccessLevel::Mod)
		) {
			$msg = B::error('Only the owner or a moderator may announce the raffle.');
			$context->reply($msg);
			return;
		}
		$this->announceRaffle($message);
	}

	/**
	 * Join the currently running raffle.
	 * If more than 1 item is raffled, a slot must be given
	 */
	#[NCA\HandlesCommand('raffle', self::MUTEX)]
	public function raffleJoinCommand(
		CmdContext $context,
		#[Str('join', 'enter')] string $action,
		?int $slot
	): void {
		$raffle = $this->raffle;
		if (!isset($raffle)) {
			$context->reply(B::error(static::NO_RAFFLE_ERROR));
			return;
		}
		$allowOnlyRaiders = $this->raffleAllowOnlyRaiders;
		$raid = $this->raidController->raid;
		if ($allowOnlyRaiders && isset($raid)) {
			if (!isset($raid->raiders[$context->char->name]) || isset($raid->raiders[$context->char->name]->left)) {
				$context->reply(B::formatError('You must be in the raid to join the raffle.'));
				return;
			}
		}

		if (!isset($slot)) {
			if (count($raffle->slots) > 1) {
				$context->reply(B::formatError(
					'There is more than 1 item being raffled. Please say which slot to join.',
				));
				return;
			}
			$slot = 1;
		}
		$slot--;
		if (!isset($raffle->slots[$slot])) {
			$context->reply(B::formatError(
				'There is no item being raffled in slot <strong>{slot}</strong>.',
				slot: $slot + 1,
			));
			return;
		}
		$myMain = $this->altsController->getMainOf($context->char->name);
		foreach ($raffle->slots as $slotNum => $raffleSlot) {
			/** @psalm-suppress RedundantCast: */
			$sameSlot = $slot === (int)$slotNum; // @phpstan-ignore-line
			foreach ($raffleSlot->participants as $participant) {
				$sameChar = $participant === $context->char->name;
				$sameMain = $myMain === $this->altsController->getMainOf($participant);
				if ($sameChar && !$sameSlot && !$raffle->allowMultiJoin) {
					$context->reply(B::formatError(
						'You are already in the raffle for {slot} and not allowed to join on multiple items.',
						slot: $raffle->slots[$slotNum]->display(),
					));
					return;
				} elseif ($sameMain && !$sameSlot && !$raffle->allowMultiJoin) {
					$context->reply(B::formatError(
						'You are already in the raffle for {slot} with {who} and not allowed to join on multiple items.',
						slot: $raffle->slots[$slotNum]->display(),
						who: $participant,
					));
					return;
				} elseif ($sameChar && $sameSlot) {
					$context->reply(B::formatError(
						'You are already in the raffle for {slot}.',
						slot: $raffle->slots[$slot]->display(),
					));
					return;
				} elseif ($sameMain && $sameSlot) {
					$context->reply(B::formatError(
						'You are already in the raffle for {slot} with {who}.',
						slot: $raffle->slots[$slot]->display(),
						who: $participant,
					));
					return;
				}
			}
		}
		$raffle->slots[$slot]->participants[] = $context->char->name;
		$event = new RaffleEnterEvent(raffle: $raffle, player: $context->char->name);
		$this->eventManager->dispatch($event);

		if ($this->raffleAnnounceParticipants) {
			$parts = [B::strong($context->char->name), ' ', B::on('joined'), ' the raffle'];
			if (count($raffle->slots) > 1) {
				$parts []= ' for ';
				$parts []= $raffle->slots[$slot]->display();
			}
			$parts []= '.';
			$raffle->sendto->reply(B::p(...$parts));
			return;
		}
		$this->chatBot->sendMassTell(
			B::p('You ', B::on('joined'), ' the raffle for ', B::strong($raffle->slots[$slot]->display()), '.'),
			$context->char->name
		);
	}

	/** Leave the raffle for all or just a single slot */
	#[NCA\HandlesCommand('raffle', self::MUTEX)]
	public function raffleLeaveCommand(
		CmdContext $context,
		#[Str('leave')] string $action,
		?int $slot
	): void {
		$raffle = $this->raffle;
		if (!isset($raffle)) {
			$context->reply(B::error(static::NO_RAFFLE_ERROR));
			return;
		}
		if (!isset($slot)) {
			$slot = 0;
			if (!$raffle->isInRaffle($context->char->name)) {
				$context->reply(B::formatError('You are currently not in the raffle.'));
				return;
			}
			foreach ($raffle->slots as $raffleSlot) {
				$raffleSlot->removeParticipant($context->char->name);
			}
			$event = new RaffleLeaveEvent(raffle: $raffle, player: $context->char->name);
			$this->eventManager->dispatch($event);
			if ($this->raffleAnnounceParticipants) {
				$raffle->sendto->reply(B::p(
					B::strong($context->char->name),
					' left the raffle.',
				));
				return;
			}
			$context->reply(B::formatSuccess('You were removed from all raffle slots.'));
			return;
		}
		$slot -= 1;
		if (!isset($raffle->slots[$slot])) {
			$context->reply(B::formatError(
				'There is no item being raffled in slot <strong>{slot}</strong>.',
				slot: $slot + 1,
			));
			return;
		}

		if (!$raffle->slots[$slot]->removeParticipant($context->char->name)) {
			$context->reply(B::formatError(
				'You were not in the raffle for {slot}.',
				slot: $raffle->slots[$slot]->display(),
			));
			return;
		}

		$event = new RaffleLeaveEvent(raffle: $raffle, player: $context->char->name);
		$this->eventManager->dispatch($event);
		if ($this->raffleAnnounceParticipants) {
			$parts = [B::strong($context->char->name), ' ', B::off('left'), ' the raffle'];
			if (count($raffle->slots) > 1) {
				$parts []= ' for ';
				$parts []= $raffle->slots[$slot]->display();
			}
			$parts []= '.';
			$raffle->sendto->reply(B::p(...$parts));
			return;
		}
		$this->chatBot->sendMassTell(
			B::p('You ', B::off('left'), ' the raffle for ', B::strong($raffle->slots[$slot]->display()), '.'),
			$context->char->name
		);
	}

	/** Announce and/or end raffle */
	#[NCA\Timer(interval: '1sec')]
	public function checkRaffleEvent(Event $eventObj): void {
		$raffle = $this->raffle;
		if (!isset($raffle)) {
			return;
		}
		$lock = $this->mutex->acquire(self::MUTEX);
		try {
			if (isset($raffle->end) && (time() >= $raffle->end)) {
				$this->endRaffle();
				return;
			}
			if (!isset($raffle->lastAnnounce) || time() - $raffle->lastAnnounce >= (int)$raffle->announceInterval) {
				$this->announceRaffle();
			}
		} finally {
			$lock->release();
		}
	}

	public function endRaffle(): void {
		$raffle = $this->raffle;
		if (!isset($raffle)) {
			return;
		}
		$this->raffle = null;
		foreach ($raffle->slots as $slot) {
			$slot->result = $this->getSlotResult($slot);
		}
		$event = new RaffleEndEvent(raffle: $raffle);
		$this->eventManager->dispatch($event);
		$this->announceRaffleResults($raffle);
		$this->adjustBonusPoints($raffle);
	}

	/**
	 * If enabled, give losers of this raffle a bonus on next raffle
	 * and reset the bonus for all winners
	 */
	public function adjustBonusPoints(Raffle $raffle): void {
		$bonusPerLoss = $this->raffleBonusPerLoss;
		if ($bonusPerLoss === 0) {
			return;
		}
		$participants = $raffle->getParticipantNames();
		$winners = $raffle->getWinnerNames();

		/** @var list<string> */
		$losers = array_values(array_diff($participants, $winners));
		if ($this->shareRaffleBonusOnAlts) {
			$winners = $this->getMainCharacters(...$winners);
			$losers = $this->getMainCharacters(...$losers);
		}
		$losersUpdate = [];
		if (count($losers)) {
			/**
			 * @var string[]
			 *
			 * @psalm-var list<string>
			 */
			$losersUpdate = $this->db->table(RaffleBonus::getTable())
				->whereIn('name', $losers)
				->select('name')
				->pluckStrings('name')
				->toList();
		}
		$losersInsert = array_diff($losers, $losersUpdate);
		if (count($losersUpdate)) {
			$this->db->table(RaffleBonus::getTable())
				->whereIn('name', $losersUpdate)
				->increment('bonus', $bonusPerLoss);
		}
		if (count($losersInsert)) {
			$this->db->insert(
				array_map(
					static function (string $loser) use ($bonusPerLoss): RaffleBonus {
						return new RaffleBonus(name: $loser, bonus: $bonusPerLoss);
					},
					$losersInsert
				)
			);
		}
		if (count($winners)) {
			$this->db->table(RaffleBonus::getTable())
				->whereIn('name', $winners)
				->update(['bonus' => 0]);
		}
	}

	public function announceRaffleResults(Raffle $raffle): void {
		if (!count($raffle->getParticipantNames())) {
			$raffle->sendto->reply(B::text('No one joined the raffle.'));
			return;
		}
		if (count($raffle->slots) > 1) {
			$raffle->sendto->reply(
				B::window('Raffle results')->add(...$this->resultBlocks($raffle))->asDocument()
			);
			return;
		}
		if (count($raffle->slots) === 0) {
			throw new \Exception('Invalid raffle state. Raffle without slots.');
		}
		$window = B::window('Raffle result details')->add(...$this->resultBlocks($raffle));
		$winners = $raffle->slots[0]->getWinnerNames();
		if ($raffle->slots[0]->amount === 1 || count($winners) === 1) {
			$winner = $winners[0];
			$raffle->sendto->reply(B::document(B::p(
				'The winner of ',
				B::strong($raffle->slots[0]->display()),
				' is: ',
				B::strong($winner),
				' :: [',
				$window->link('Details'),
				']',
			)));
			return;
		}
		$lines = array_map(
			static fn (string $winner): InlineContent => B::text('- ', B::strong($winner)),
			$winners
		);
		$raffle->sendto->reply(B::document(
			B::p(
				'The winners of ',
				B::strong($raffle->slots[0]->display()),
				' are :: [',
				$window->link('Details'),
				']:',
			),
			B::indent(B::join($lines, B::br())),
		));
	}

	/** The window with the links to join and leave the raffle */
	protected function getJoinLeaveWindow(): WindowBuilder {
		$bonusPerLoss = $this->raffleBonusPerLoss;
		$window = B::window('Raffle actions');
		if ($bonusPerLoss > 0) {
			$window->add(B::p(
				'This raffle uses the bonus points system.',
				B::br(),
				'Winners of any items will get their bonus points set to ',
				B::strong('0'),
				'.',
				B::br(),
				'Losers will get their bonus points increased by ',
				B::strong((string)$bonusPerLoss),
				' points for all upcoming raffles until they won.',
			));
		}
		$window->add(
			B::p('[', B::cmd('raffle leave', 'Leave All'), '] Leave raffle for all items'),
			B::section('Item(s) for raffle', B::p(B::join($this->getJoinLeaveLines(), B::br()))),
		);
		return $window;
	}

	/**
	 * One line per item being raffled with the links to join and leave it
	 *
	 * @return list<InlineContent>
	 */
	protected function getJoinLeaveLines(): array {
		if (!isset($this->raffle)) {
			return [];
		}
		$multiple = count($this->raffle->slots) > 1;
		$lines = [];
		foreach ($this->raffle->slots as $i => $slot) {
			$parts = [];
			if ($multiple) {
				$parts []= 'Item ' . ($i + 1) . ': ';
			}
			$parts []= '[';
			$parts []= B::cmd('raffle join ' . ($i + 1), 'Join');
			$parts []= '] [';
			$parts []= B::cmd('raffle leave ' . ($i + 1), 'Leave');
			$parts []= '] - ';
			$parts []= B::strong($slot->display());
			$lines []= B::text(...$parts);
		}
		return $lines;
	}

	protected function getRaffleAnnouncement(?string $extra=null): Content {
		if (!isset($this->raffle)) {
			return B::error(static::NO_RAFFLE_ERROR);
		}
		$this->raffle->lastAnnounce = time();

		$numParticipants = count($this->raffle->getParticipantNames());
		$people = $numParticipants === 1
			? ' person is in the raffle'
			: ' people are in the raffle';

		$parts = [B::br()];
		if (isset($extra)) {
			array_push(
				$parts,
				B::yellow(':::'),
				' ',
				B::red($extra),
				' ',
				B::yellow(':::'),
				B::br(),
			);
		}
		array_push($parts, $this->framedRaffle($this->raffle), B::br());
		if (isset($this->raffle->end)) {
			array_push($parts, 'The raffle will end in ', B::strong(B::duration($this->raffle->end - time())), '. ');
		}
		array_push(
			$parts,
			B::strong((string)$numParticipants),
			$people,
			' :: [',
			$this->getJoinLeaveWindow()->link('Join'),
			']',
		);
		return B::p(...$parts);
	}

	protected function announceRaffle(?string $extra=null): void {
		if (!isset($this->raffle)) {
			return;
		}
		$this->raffle->sendto->reply($this->getRaffleAnnouncement($extra));
	}

	protected function getBonusPoints(string $player): int {
		if ($this->shareRaffleBonusOnAlts) {
			$player = $this->altsController->getMainOf($player);
		}
		return $this->db->table(RaffleBonus::getTable())
			->where('name', $player)
			->select('bonus')
			->pluckInts('bonus')->first() ?? 0;
	}

	/** @param iterable<array-key,RaffleResultItem> $result */
	protected function resultIsUnambiguous(iterable $result): bool {
		$points = (new Collection($result))->map(
			static fn (RaffleResultItem $item): int => $item->points
		);
		return $points->count() === $points->unique()->count();
	}

	/** @return list<RaffleResultItem> */
	protected function getSlotResult(RaffleSlot $slot): array {
		srand();

		/** @var list<RaffleResultItem> */
		$result = [];
		if (!count($slot->participants)) {
			return $result;
		}
		foreach ($slot->participants as $player) {
			$playerResult = new RaffleResultItem($player);
			$playerResult->bonus_points = $this->getBonusPoints($player);
			$result[] = $playerResult;
		}
		$numParticipants = count($slot->participants);
		$iteration = 0;
		while ($iteration < $numParticipants * 250 || !$this->resultIsUnambiguous($result)) {
			$result[array_rand($result)]->decreasePoints();
			$result[array_rand($result)]->increasePoints();
			$iteration++;
		}
		foreach ($result as $data) {
			$data->points += $data->bonus_points;
		}
		usort(
			$result,
			static function (RaffleResultItem $a, RaffleResultItem $b): int {
				return $b->points <=> $a->points;
			}
		);
		$numWinners = min(($slot->amount > 0) ? $slot->amount : count($result), count($result));
		for ($i = 0; $i < $numWinners; $i++) {
			$result[$i]->won = true;
		}
		return $result;
	}

	/** @return list<string> */
	protected function getMainCharacters(string ...$players): array {
		return array_values(array_map(
			function (string $player): string {
				return $this->altsController->getMainOf($player);
			},
			$players
		));
	}

	/**
	 * The blocks of the results window: bonus points explanation and the result of every slot
	 *
	 * @return list<Content>
	 */
	private function resultBlocks(Raffle $raffle): array {
		$blocks = [];
		$bonusPoints = $this->raffleBonusPerLoss;
		$showBonus = $bonusPoints > 0;
		if ($showBonus) {
			$blocks []= B::p(
				'This raffle used the bonus points system.',
				B::br(),
				'Winners got their bonus points set to ',
				B::strong('0'),
				', losers gained ',
				B::strong((string)$bonusPoints),
				' bonus points for all upcoming raffles until they won.',
				B::br(),
				'The raffled points, including added bonus points, are in brackets, followed by the bonus points participants had for this raffle.',
			);
		}
		$blocks []= B::p('These are the raffle results.');
		foreach ($raffle->slots as $slot) {
			$lines = array_map(
				static fn (RaffleResultItem $player): InlineContent => B::text(
					'- ',
					$player->won ? B::green($player->player) : B::red($player->player),
					" ({$player->points}" . ($showBonus ? ":{$player->bonus_points}" : '') . ')',
				),
				$slot->result
			);
			if (!count($lines)) {
				$blocks []= B::section(B::text($slot->display()), B::p('No one joined for this item.'));
				continue;
			}
			$blocks []= B::section(B::text($slot->display()), B::p(B::join($lines, B::br())));
		}
		return $blocks;
	}

	/** The raffle in a fancy frame with its rule lines */
	private function framedRaffle(Raffle $raffle): WidgetBuilder {
		$content = [];
		foreach ($raffle->display() as $i => $line) {
			if ($i > 0) {
				$content []= B::br();
			}
			$content []= $line;
		}
		return Frame::of(...$content);
	}

	private function announceRaffleAdd(Raffle $currentRaffle, Raffle $addedItems): void {
		$count = count($addedItems->slots);
		$joinWindow = $this->getJoinLeaveWindow();
		$parts = [
			B::br(),
			B::yellow(':::'), ' ', B::red(
				"{$addedItems->raffler} has added ",
				B::count($count, 'item'),
				' to the raffle',
			), ' ', B::yellow(':::'),
			B::br(),
			$this->framedRaffle($addedItems),
			B::br(),
		];
		if (isset($currentRaffle->end) && $currentRaffle->end > 0) {
			array_push(
				$parts,
				'The raffle will end in ',
				B::strong(B::duration($currentRaffle->end - time())),
				' :: [',
				$joinWindow->link('Join'),
				']',
			);
		} else {
			$parts []= $joinWindow->link('Join the raffle');
		}
		$currentRaffle->sendto->reply(B::p(...$parts));
	}
}
