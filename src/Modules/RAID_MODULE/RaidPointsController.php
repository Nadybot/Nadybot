<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Node\{Align, CommandDisplay};
use AO\Utils;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Markup,
	Markup\StoredText,
	MessageHub,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PUuid,
	Routing\Source,
	Types\AccessLevel,
};
use Nadybot\Core\Attributes\Parameter\{NonNumberStr, NonNumberWord, Remove, Str, WordStr};
use Nadybot\Core\Modules\ALTS\{AltAddEvent, AltNewMainEvent, AltValidateEvent};
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * This class contains all functions necessary to deal with points in a raid
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Points'),
	NCA\DefineCommand(
		command: RaidPointsController::CMD_RAID_REWARD_PUNISH,
		accessLevel: AccessLevel::RaidLeader1,
		description: 'Add or remove points from all raiders',
	),
	NCA\DefineCommand(
		command: 'points',
		accessLevel: AccessLevel::All,
		description: 'Check how many raid points you have',
	),
	NCA\DefineCommand(
		command: RaidPointsController::CMD_POINTS_OTHER,
		accessLevel: AccessLevel::RaidAdmin1,
		description: 'Check the raid points of another raider',
	),
	NCA\DefineCommand(
		command: RaidPointsController::CMD_POINTS_MODIFY,
		accessLevel: AccessLevel::RaidAdmin1,
		description: 'Manipulate raid points of a single raider',
	),
	NCA\DefineCommand(
		command: 'points top',
		accessLevel: AccessLevel::Member,
		description: 'Show the top raiders',
	),
	NCA\DefineCommand(
		command: 'reward',
		accessLevel: AccessLevel::Member,
		description: 'Show the raid rewards for the raids',
		alias: 'rewards'
	),
	NCA\DefineCommand(
		command: RaidPointsController::CMD_REWARD_EDIT,
		accessLevel: AccessLevel::RaidAdmin1,
		description: 'Create, Edit and Remove raid reward entries',
	),

	NCA\EmitsMessages('raid', 'reward'),
	NCA\EmitsMessages('raid', 'points-modified'),
]
class RaidPointsController extends ModuleInstance {
	public const string CMD_RAID_REWARD_PUNISH = 'raid reward/punish';
	public const string CMD_POINTS_OTHER = 'points see other';
	public const string CMD_POINTS_MODIFY = 'points modify';
	public const string CMD_REWARD_EDIT = 'reward add/change/delete';

	/** Share raid points across all alts */
	#[NCA\Setting\Boolean]
	public bool $raidSharePoints = true;

	/** Allow raid rewards only when the raid is locked */
	#[NCA\Setting\Boolean]
	public bool $raidRewardRequiresLock = false;

	/** Give time-based raid points only when the raid is locked */
	#[NCA\Setting\Boolean]
	public bool $raidTickerRequiresLock = false;

	/** Allow raid rewards/penalties only with pre-defined rewards */
	#[NCA\Setting\Boolean]
	public bool $raidRewardPredefinedOnly = false;

	/** Maximum allowed raid reward/penalty height, 0 for unlimited */
	#[NCA\Setting\Number]
	public int $maxRaidRewardHeight = 0;

	/** How many raiders to show in top list */
	#[NCA\Setting\Number]
	public int $raidTopAmount = 25;

	/** Minimum length required for points add/rem */
	#[NCA\Setting\Number]
	public int $raidPointsReasonMinLength = 10;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private RaidController $raidController;

	#[NCA\Inject]
	private RaidMemberController $raidMemberController;

	#[NCA\Inject]
	private RaidBlockController $raidBlockController;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private Nadybot $chatBot;

	/** Give points when the ticker is enabled */
	/** Award points for raid participation */
	#[NCA\Timer(interval: '1s')]
	public function awardParticipationPoints(): void {
		$raid = $this->raidController->raid ?? null;
		if (
			$raid === null
			|| $raid->seconds_per_point === 0
			|| (time() - $raid->last_award_from_ticker) < $raid->seconds_per_point
		) {
			return;
		}
		if ($this->raidTickerRequiresLock && !$raid->locked) {
			return;
		}
		if ($raid->ticker_paused) {
			return;
		}
		$raid->last_award_from_ticker = time();
		foreach ($raid->raiders as $raider) {
			if ($raider->left !== null) {
				continue;
			}
			if ($this->raidBlockController->isBlocked($raider->player, RaidBlockController::POINTS_GAIN)) {
				continue;
			}
			$this->giveTickPoint($raider->player, $raid);
		}
	}

	/** Give $player a point for participation in raid $raid */
	public function giveTickPoint(string $player, Raid $raid): string {
		$pointsChar = Utils::normalizeCharacter($player);
		$sharePoints = $this->raidSharePoints;
		if ($sharePoints) {
			$pointsChar = $this->altsController->getMainOf($pointsChar);
		}
		$raid->raiders[$player]->points++;
		$raid->raiders[$player]->pointsRewarded++;
		$updated = $this->db->table(RaidPointsLog::getTable())
			->where('raid_id', $raid->raid_id)
			->where('username', $pointsChar)
			->where('ticker', true)
			->increment('delta', 1);
		if ($updated > 0) {
			$this->giveRaidPoints($pointsChar, 1);
			return $pointsChar;
		}
		$this->db->insert(new RaidPointsLog(
			username: $pointsChar,
			delta: 1,
			time: time(),
			changed_by: $this->db->getMyname(),
			reason: 'raid participation',
			ticker: true,
			individual: false,
			raid_id: $raid->raid_id,
		));
		$this->giveRaidPoints($pointsChar, 1);
		return $pointsChar;
	}

	/**
	 * Modify $player's raid points by $delta, logging reason, etc.
	 *
	 * @param string $reason The reason to log, as AoXML
	 *
	 * @return string The name of the character (main) receiving the points
	 *
	 * @throws Exception on error
	 */
	public function modifyRaidPoints(string $player, int $delta, bool $individual, string $reason, string $changedBy, ?Raid $raid): string {
		$pointsChar = Utils::normalizeCharacter($player);
		$sharePoints = $this->raidSharePoints;
		if ($sharePoints) {
			$pointsChar = $this->altsController->getMainOf($pointsChar);
		}
		// If that player already received reward based points for this reward on an alt ignore this
		if (isset($raid, $raid->pointsGiven[$pointsChar])) {
			return $pointsChar;
		}
		if (($raid !== null) && array_key_exists($player, $raid->raiders)) {
			$raid->raiders[$player]->points += $delta;
			if ($individual) {
				$raid->raiders[$player]->pointsIndividual += $delta;
			} else {
				$raid->raiders[$player]->pointsRewarded += $delta;
			}
		}
		$inserted = $this->db->insert(new RaidPointsLog(
			username: Utils::normalizeCharacter($player),
			delta: $delta,
			time: time(),
			changed_by: $changedBy,
			individual: $individual,
			reason: $reason,
			ticker: false,
			raid_id: $raid->raid_id ?? null,
		));
		if ($inserted === 0) {
			$this->logger->error('Error logging the change of {delta} points for {character}.', [
				'delta' => $delta,
				'character' => $pointsChar,
			]);
			throw new Exception("Error recording the points delta of {$delta} for {$pointsChar}.");
		}
		if (!$this->giveRaidPoints($pointsChar, $delta)) {
			$this->logger->error('Error giving {points} points to {character}.', [
				'points' => $delta,
				'character' => $pointsChar,
			]);
			throw new Exception("Error giving {$delta} points to {$pointsChar}.");
		}
		return $pointsChar;
	}

	/**
	 * Give everyone in the raid $raid $delta points, authorized by $sender
	 *
	 * @param ?string $reason The reason to log, as AoXML
	 *
	 * @return int Number of players receiving points
	 */
	public function awardRaidPoints(Raid $raid, string $sender, int $delta, ?string $reason=null): int {
		ksort($raid->raiders);
		$numReceivers = 0;
		$raid->pointsGiven = [];
		$reason ??= ($delta > 0) ? 'reward' : 'penalty';
		foreach ($raid->raiders as $raider) {
			if (
				$raider->left !== null
				|| $this->raidBlockController->isBlocked($raider->player, RaidBlockController::POINTS_GAIN)
			) {
				continue;
			}
			$mainChar = $this->modifyRaidPoints($raider->player, $delta, false, $reason, $sender, $raid);
			$raid->pointsGiven[$mainChar] = true;
			$numReceivers++;
		}
		$raid->pointsGiven = [];
		return $numReceivers;
	}

	/** Get this player's raid points, taking into consideration alts */
	public function getRaidPoints(string $player): ?int {
		$pointsChar = Utils::normalizeCharacter($player);
		$sharePoints = $this->raidSharePoints;
		if ($sharePoints) {
			$pointsChar = $this->altsController->getMainOf($pointsChar);
		}
		return $this->getThisAltsRaidPoints($pointsChar);
	}

	/** Get this character's raid points, not taking into consideration any alts */
	public function getThisAltsRaidPoints(string $player): ?int {
		return $this->db->table(RaidPoints::getTable())
			->where('username', $player)
			->select('points')
			->pluckInts('points')
			->first();
	}

	/** Reward everyone in the raid points */
	#[NCA\HandlesCommand(self::CMD_RAID_REWARD_PUNISH)]
	#[NCA\Help\Group('raid-points')]
	public function raidRewardCommand(
		CmdContext $context,
		#[Str('reward')] string $action,
		int $points,
		?InlineContent $reason
	): void {
		if ($this->raidRewardPredefinedOnly) {
			$context->reply(B::error('You can only use predefined raid rewards on this bot.'));
			return;
		}
		if ($this->maxRaidRewardHeight > 0 && $points > $this->maxRaidRewardHeight) {
			$context->reply(B::error('You are not allowed to give raid rewards this high.'));
			return;
		}
		$this->giveRaidReward($context, $points, isset($reason) ? StoredText::fromContent($reason) : null);
	}

	/** Reward everyone in the raid a pre-defined reward for &lt;mob&gt; */
	#[NCA\HandlesCommand(self::CMD_RAID_REWARD_PUNISH)]
	#[NCA\Help\Group('raid-points')]
	public function raidRewardPredefCommand(
		CmdContext $context,
		#[Str('reward')] string $action,
		#[NonNumberStr()] string $mob
	): void {
		$reward = $this->getRaidReward($mob);
		if (!isset($reward)) {
			$context->reply(B::formatError('No predefined reward named <kbd>{mob}</kbd> found.', mob: $mob));
			return;
		}
		$this->giveRaidReward($context, $reward->points, $reward->reason);
	}

	/** Remove raidpoints from everyone in the raid */
	#[NCA\HandlesCommand(self::CMD_RAID_REWARD_PUNISH)]
	#[NCA\Help\Group('raid-points')]
	public function raidPunishCommand(
		CmdContext $context,
		#[Str('punish')] string $action,
		int $points,
		?InlineContent $reason
	): void {
		if ($this->raidRewardPredefinedOnly) {
			$context->reply(B::error('You can only use predefined raid rewards on this bot.'));
			return;
		}
		if ($this->maxRaidRewardHeight > 0 && $points > $this->maxRaidRewardHeight) {
			$context->reply(B::error('You are not allowed to give raid punishments this high.'));
			return;
		}
		$this->raidPunish($context, $points, isset($reason) ? StoredText::fromContent($reason) : null);
	}

	/** Remove accidentally given raidpoints for a pre-defined reward for &lt;mob&gt; */
	#[NCA\HandlesCommand(self::CMD_RAID_REWARD_PUNISH)]
	#[NCA\Help\Group('raid-points')]
	public function raidPunishPredefCommand(
		CmdContext $context,
		#[Str('punish')] string $action,
		#[NonNumberStr] string $mob
	): void {
		$reward = $this->getRaidReward($mob);
		if (!isset($reward)) {
			$context->reply(B::formatError('No predefined reward named <kbd>{mob}</kbd> found.', mob: $mob));
			return;
		}
		$this->raidPunish(
			$context,
			$reward->points,
			"Accidentally rewarded \"{$reward->reason}\""
		);
	}

	/** Check how many raid points you have */
	#[NCA\HandlesCommand('points')]
	#[NCA\Help\Group('raid-points')]
	public function pointsCommand(CmdContext $context): void {
		if (!$context->isDM()) {
			$context->reply(self::onlyInTells('points'));
			return;
		}
		$points = $this->getRaidPoints($context->char->name) ?? 0;
		$context->reply(B::format('You have <strong>{points}</strong> raid points.', points: $points));
	}

	/** See the top list of raiders point-wise */
	#[NCA\HandlesCommand('points top')]
	#[NCA\Help\Group('raid-points')]
	public function pointsTopCommand(
		CmdContext $context,
		#[Str('top')] string $action
	): void {
		$topRaiders = $this->db->table(RaidPoints::getTable())
			->orderByDesc('points')
			->limit($this->raidTopAmount)
			->asObj(RaidPoints::class);
		if ($topRaiders->isEmpty()) {
			$context->reply(B::text('No raiders have received any points yet.'));
			return;
		}
		$table = B::table();
		foreach ($topRaiders as $raider) {
			$table->addRow(B::td($raider->points, align: Align::Right), $raider->username);
		}
		$context->reply(
			B::window("Top raiders ({$topRaiders->count()})")
				->add(B::section('Top Raiders', $table))
				->asDocument()
		);
	}

	/** See when your current character or 'all' your alts have received raid points and for what */
	#[NCA\HandlesCommand('points')]
	#[NCA\Help\Group('raid-points')]
	public function pointsLogCommand(
		CmdContext $context,
		#[Str('log')] string $action,
		#[Str('all')] ?string $all
	): void {
		$this->showraidPoints($context, isset($all), ...$this->getRaidpointLogsForChar($context->char->name));
	}

	public function showraidPoints(CmdContext $context, bool $showUsername, RaidPointsLog ...$pointLogs): void {
		if (!$context->isDM()) {
			$context->reply(self::onlyInTells('points log'));
			return;
		}
		if (count($pointLogs) === 0) {
			$context->reply(B::text('You have never received any raid points at ', B::myname(), '.'));
			return;
		}
		$window = B::window('Your raid points log')->add($this->pointsLogTable($pointLogs, $showUsername));
		if ($showUsername === false) {
			$window->add(B::p(B::i(
				"Only showing the points of {$context->char->name}. To include all the alts in the list, use ",
				B::cmd('points log all', CommandDisplay::Tell),
				'.',
			)));
		}
		$context->reply($window->asDocument());
	}

	/** See a history of &lt;char&gt;'s raid points. Add 'all' to include all alts */
	#[NCA\HandlesCommand(self::CMD_POINTS_OTHER)]
	#[NCA\Help\Group('raid-points')]
	public function pointsOtherLogCommand(
		CmdContext $context,
		PCharacter $char,
		#[Str('log')] string $action,
		#[Str('all')] ?string $all
	): void {
		$this->pointsLogOtherCommand($context, $action, $char, $all);
	}

	/** See a history of &lt;char&gt;'s raid points. Add 'all' to include all alts */
	#[NCA\HandlesCommand(self::CMD_POINTS_OTHER)]
	#[NCA\Help\Group('raid-points')]
	public function pointsLogOtherCommand(
		CmdContext $context,
		#[Str('log')] string $action,
		PCharacter $char,
		#[Str('all')] ?string $all
	): void {
		if (!$context->isDM()) {
			$context->reply(self::onlyInTells('points log'));
			return;
		}
		$char = $char();
		if (isset($all)) {
			$pointLogs = $this->getRaidpointLogsForAccount($char);
		} else {
			$pointLogs = $this->getRaidpointLogsForChar($char);
		}

		if (count($pointLogs) === 0) {
			$context->reply(B::text("{$char} has never received any raid points at ", B::myname(), '.'));
			return;
		}
		$window = B::window("{$char}'s raid points log")->add($this->pointsLogTable($pointLogs, isset($all)));
		if (!isset($all)) {
			$window->add(B::p(B::i(
				"Only showing the points of {$char}. To include all the alts in the list, use ",
				B::cmd("{$context->message} all", CommandDisplay::Tell),
				'.',
			)));
		}
		$context->reply($window->asDocument());
	}

	/**
	 * A table of all points given and taken
	 *
	 * @param iterable<RaidPointsLog> $pointLogs
	 */
	public function pointsLogTable(iterable $pointLogs, bool $showUsername=false): Content {
		$table = B::table()->addHeaderRow('When', B::th('Delta', align: Align::Right), 'Why');
		foreach ($pointLogs as $log) {
			$time = B::datetime($log->time);
			$reason = $this->reason($log->reason);
			$table->addRow(
				$log->individual ? B::strong($time) : $time,
				B::td(($log->delta > 0) ? B::green('+', $log->delta) : B::red('-', abs($log->delta)), align: Align::Right),
				B::text(
					$log->individual ? B::strong($reason) : $reason,
					" ({$log->changed_by})",
					$showUsername ? " on {$log->username}" : null,
				),
			);
		}
		return $table;
	}

	/** The reason of a points log entry, which may have item links */
	public function reason(string $reason): InlineContent {
		return StoredText::display($this->markup, $reason);
	}

	/** See &lt;char&gt;'s raid points */
	#[NCA\HandlesCommand(self::CMD_POINTS_OTHER)]
	#[NCA\Help\Group('raid-points')]
	public function pointsOtherCommand(CmdContext $context, PCharacter $char): void {
		if (!$context->isDM()) {
			$context->reply(self::onlyInTells('points'));
			return;
		}
		$points = $this->getRaidPoints($char());
		if ($points === null) {
			$context->reply(B::format('<strong>{char}</strong> has never raided with this bot.', char: $char()));
			return;
		}
		$context->reply(B::format('<strong>{char}</strong> has <strong>{points}</strong> raid points.', char: $char(), points: $points));
	}

	/** Add &lt;points&gt; raid points to &lt;char&gt;'s account with a reason */
	#[NCA\HandlesCommand(self::CMD_POINTS_MODIFY)]
	#[NCA\Help\Group('raid-points')]
	public function pointsAdd2Command(
		CmdContext $context,
		#[Str('add')] string $action,
		int $points,
		PCharacter $char,
		InlineContent $reason
	): void {
		$this->pointsAddCommand($context, $action, $char, $points, $reason);
	}

	/** Add &lt;points&gt; raid points to &lt;char&gt;'s account with a reason */
	#[NCA\HandlesCommand(self::CMD_POINTS_MODIFY)]
	#[NCA\Help\Group('raid-points')]
	public function pointsAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter $char,
		int $points,
		InlineContent $reason
	): void {
		$receiver = $char();
		$uid = $this->chatBot->getUid($receiver);
		if ($uid === null) {
			$context->reply(B::formatError('The player <kbd>{name}</kbd> does not exist.', name: $receiver));
			return;
		}
		$reason = StoredText::fromContent($reason);
		if (strlen(StoredText::plain($reason)) < $this->raidPointsReasonMinLength) {
			$context->reply(B::error('Please give a more detailed description.'));
			return;
		}
		$raid = $this->raidController->raid ?? null;
		$this->modifyRaidPoints($receiver, $points, true, $reason, $context->char->name, $raid);
		$this->routeMessage('points-modified', B::format(
			"<strong>{name}</strong> added <strong>{points}</strong> points to <strong>{receiver}'s</strong> account: <strong>{reason}</strong>.",
			name: $context->char->name,
			points: $points,
			receiver: $receiver,
			reason: $this->reason($reason),
		));
		$this->chatBot->sendTell(
			B::formatSuccess(
				"Added <strong>{points}</strong> raid points to <strong>{receiver}'s</strong> account.",
				points: $points,
				receiver: $receiver,
			),
			$context->char->name
		);
		$this->chatBot->sendMassTell(
			B::format('{name} added <strong>{points}</strong> raid points to your account.', name: $context->char->name, points: $points),
			$receiver
		);
	}

	/** Remove &lt;points&gt; raid points from &lt;char&gt;'s account with a reason */
	#[NCA\HandlesCommand(self::CMD_POINTS_MODIFY)]
	#[NCA\Help\Group('raid-points')]
	public function pointsRem2Command(
		CmdContext $context,
		#[Remove] string $action,
		int $points,
		PCharacter $char,
		InlineContent $reason
	): void {
		$this->pointsRemCommand($context, $action, $char, $points, $reason);
	}

	/** Remove &lt;points&gt; raid points from &lt;char&gt;'s account with a reason */
	#[NCA\HandlesCommand(self::CMD_POINTS_MODIFY)]
	#[NCA\Help\Group('raid-points')]
	public function pointsRemCommand(
		CmdContext $context,
		#[Remove] string $action,
		PCharacter $char,
		int $points,
		InlineContent $reason
	): void {
		$receiver = $char();
		$uid = $this->chatBot->getUid($receiver);
		if ($uid === null) {
			$context->reply(B::formatError('The player <kbd>{name}</kbd> does not exist.', name: $receiver));
			return;
		}
		$reason = StoredText::fromContent($reason);
		if (strlen(StoredText::plain($reason)) < $this->raidPointsReasonMinLength) {
			$context->reply(B::error('Please give a more detailed description.'));
			return;
		}
		$raid = $this->raidController->raid ?? null;
		$this->modifyRaidPoints($receiver, -1 * $points, true, $reason, $context->char->name, $raid);
		$this->routeMessage('points-modified', B::format(
			"<strong>{name}</strong> removed <strong>{points}</strong> points from <strong>{receiver}'s</strong> account: <strong>{reason}</strong>.",
			name: $context->char->name,
			points: $points,
			receiver: $receiver,
			reason: $this->reason($reason),
		));
	}

	/** Merge raid points when alts merge */
	#[NCA\HandlesEvent]
	public function mergeRaidPoints(AltAddEvent|AltValidateEvent $event): void {
		if ($event->validated === false) {
			return;
		}
		if (!$this->raidSharePoints) {
			return;
		}
		$altsPoints = $this->getThisAltsRaidPoints($event->alt);
		if ($altsPoints === null) {
			return;
		}
		$mainPoints = $this->getThisAltsRaidPoints($event->main);
		$this->logger->notice(
			'Adding {alt} as an alt of {main} requires us to merge their raid points. '.
			"Combining {alt}'s points ({alts_raid_points}) with {main}'s (".
			'{mains_raid_points}).',
			[
				'alt' => $event->alt,
				'main' => $event->main,
				'alts_raid_points' => $altsPoints,
				'mains_raid_points' => $mainPoints ?? 0,
			]
		);
		$this->db->awaitBeginTransaction();
		try {
			$newPoints = $altsPoints + ($mainPoints??0);
			$this->db->upsert(new RaidPoints(username: $event->main, points: $newPoints));
			$this->db->table(RaidPoints::getTable())
				->where('username', $event->alt)
				->delete();
		} catch (Throwable $e) {
			$this->db->rollback();
			$this->logger->error('There was an error combining these points: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		}
		$this->db->commit();
		$this->logger->notice('Raid points merged successfully to a new total of {new_total}', [
			'new_total' => $newPoints,
		]);
	}

	/** See a list of pre-defined raid rewards */
	#[NCA\HandlesCommand('reward')]
	public function rewardListCommand(CmdContext $context): void {
		$rewards = $this->db->table(RaidReward::getTable())
			->orderBy('name')
			->asObj(RaidReward::class);
		if ($rewards->isEmpty()) {
			$context->reply(B::text('There are currently no raid rewards defined.'));
			return;
		}
		$window = B::window('Raid rewards (' . count($rewards) . ')');
		foreach ($rewards as $reward) {
			$window->add(B::section(
				$reward->name,
				B::dl()
					->addField('Points', B::text(B::strong($reward->points), ' [', B::cmd("raid reward {$reward->name}", 'give'), ']'))
					->addField('Log', B::strong($this->reason($reward->reason)))
					->addField('ID', B::text(B::strong($reward->id->toString()), ' [', B::cmd("reward rem {$reward->id}", 'remove'), ']')),
			));
		}
		$context->reply($window->asDocument());
	}

	public function getRaidReward(string $name): ?RaidReward {
		return $this->db->table(RaidReward::getTable())
			->whereIlike('name', $name)
			->firstObj(RaidReward::class);
	}

	/** Create a new pre-defined raid reward with a name, points and reason */
	#[NCA\HandlesCommand(self::CMD_REWARD_EDIT)]
	#[NCA\Help\Example('reward add beast 80 Beast kill')]
	#[NCA\Help\Example('reward add zod 25 Zodiac')]
	#[NCA\Help\Example('reward add capri 25 Capricorn')]
	public function rewardAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		#[WordStr] string $name,
		int $points,
		InlineContent $reason
	): void {
		if ($this->getRaidReward($name)) {
			$context->reply(B::formatError('The raid reward <kbd>{name}</kbd> is already defined.', name: $name));
			return;
		}
		$reward = new RaidReward(
			name: $name,
			points: $points,
			reason: StoredText::fromContent($reason),
		);
		if (strlen($reward->name) > 20) {
			$context->reply(B::error('The name of the reward is too long. Maximum is 20 characters.'));
			return;
		}
		if (strlen($reward->reason) > 100) {
			$context->reply(B::error('The name of the log entry is too long. Maximum is 100 characters.'));
			return;
		}
		$this->db->insert($reward);
		$context->reply(B::formatSuccess('New reward <strong>{name}</strong> created.', name: $reward->name));
	}

	/** Remove a pre-defined raid reward */
	#[NCA\HandlesCommand(self::CMD_REWARD_EDIT)]
	public function rewardRemCommand(
		CmdContext $context,
		#[Remove] string $action,
		#[NonNumberWord] string $name
	): void {
		if (Uuid::isValid($name) || ctype_digit($name)) {
			$this->rewardRemIdCommand($context, $action, new PUuid($name));
			return;
		}
		$reward = $this->getRaidReward($name);
		if (!isset($reward)) {
			$context->reply(B::formatError('The raid reward <kbd>{name}</kbd> does not exist.', name: $name));
			return;
		}
		$this->rewardRemIdCommand($context, $action, new PUuid($reward->id->toString()));
	}

	/** Remove a pre-defined raid reward */
	#[NCA\HandlesCommand(self::CMD_REWARD_EDIT)]
	public function rewardRemIdCommand(CmdContext $context, #[Remove] string $action, PUuid $id): void {
		$id = $id();
		$deleted = $this->db->table(RaidReward::getTable())->delete($id);
		if ($deleted) {
			$context->reply(B::formatSuccess('Raid reward <strong>{id}</strong> successfully deleted.', id: $id));
		} else {
			$context->reply(B::formatError('Raid reward <kbd>{id}</kbd> was not found.', id: $id));
		}
	}

	/** Change a pre-defined raid reward */
	#[NCA\HandlesCommand(self::CMD_REWARD_EDIT)]
	#[NCA\Help\Example('reward change beast 120 Beast kill')]
	public function rewardChangeCommand(
		CmdContext $context,
		#[Str('change', 'edit', 'alter', 'mod', 'modify')] string $action,
		#[WordStr] string $name,
		int $points,
		?InlineContent $reason
	): void {
		$reward = $this->getRaidReward($name);
		if (!isset($reward)) {
			$context->reply(B::formatError('The raid reward <kbd>{name}</kbd> is not yet defined.', name: $name));
			return;
		}
		$reward->name = $name;
		$reward->points = $points;
		$reward->reason = isset($reason) ? StoredText::fromContent($reason) : $reward->reason;
		if (strlen($reward->name) > 20) {
			$context->reply(B::error('The name of the reward is too long. Maximum is 20 characters.'));
			return;
		}
		if (strlen($reward->reason) > 100) {
			$context->reply(B::error('The name of the log entry is too long. Maximum is 100 characters.'));
			return;
		}
		$this->db->update($reward);
		$context->reply(B::formatSuccess('Reward <strong>{name}</strong> changed.', name: $reward->name));
	}

	/** Move raid points to new main */
	#[NCA\HandlesEvent]
	public function moveRaidPoints(AltNewMainEvent $event): void {
		$sharePoints = $this->raidSharePoints;
		if (!$sharePoints) {
			return;
		}
		$oldPoints = $this->getThisAltsRaidPoints($event->alt);
		if ($oldPoints === null) {
			return;
		}
		$this->db->upsert(new RaidPoints(username: $event->main, points: $oldPoints));
		$this->db->table(RaidPoints::getTable())
			->where('username', $event->alt)
			->delete();
		$this->logger->notice('Moved {points} raid points from {alt} to {main}.', [
			'points' => $oldPoints,
			'alt' => $event->alt,
			'main' => $event->main,
		]);
	}

	#[
		NCA\NewsTile(
			name: 'raid',
			description: "Shows the player's amount of raid points and if a raid\n".
				'is currently running.',
			example: '<section title="Raid">'.
				"You have <strong>2222</strong> raid points.\n".
				'Raid is running: <strong>Test raid, everyone join</strong> :: [<u>join bot</u>] [<u>join raid</u>]'.
				'</section>'
		)
	]
	public function raidpointsTile(string $sender): ?Content {
		$points = $this->getRaidPoints($sender);
		$raid = $this->raidController->raid ?? null;
		if ($points === null && $raid === null) {
			return null;
		}
		$lines = [];
		if ($points !== null) {
			$lines []= B::format('You have <strong>{points}</strong> raid points.', points: $points);
		}
		if ($raid !== null) {
			$lines []= B::text(
				$this->raidController->announceMessage($raid),
				'[',
				B::cmd('join', 'join bot'),
				'] [',
				B::cmd('raid join', 'join raid'),
				']',
			);
		}
		return B::section('Raid', B::p(B::join($lines, B::br())));
	}

	protected function routeMessage(string $type, string|Content $message): void {
		$rMessage = $this->markup->routableMessage($message);
		$rMessage->prependPath(new Source('raid', $type));
		$this->messageHub->handle($rMessage);
	}

	/** Low level function to modify a player's points, returning success or not */
	protected function giveRaidPoints(string $player, int $delta): bool {
		$updated = $this->db->table(RaidPoints::getTable())
			->where('username', $player)
			->increment('points', $delta);
		if ($updated) {
			return true;
		}
		$inserted = $this->db->insert(new RaidPoints(
			username: $player,
			points: $delta,
		));
		return $inserted > 0;
	}

	/**
	 * Get all the raidpoint log entries for main and confirmed alts of $sender
	 *
	 * @return list<RaidPointsLog>
	 */
	protected function getRaidpointLogsForAccount(string $sender): array {
		$main = $this->altsController->getMainOf($sender);
		$alts = $this->altsController->getAltsOf($main);
		return $this->db->table(RaidPointsLog::getTable())
			->whereIn('username', array_merge([$sender], $alts))
			->orderByDesc('id')
			->limit(50)
			->asObjArr(RaidPointsLog::class);
	}

	/**
	 * Get all the raidpoint log entries for a single character $sender, not
	 * including alts
	 *
	 * @return list<RaidPointsLog>
	 */
	protected function getRaidpointLogsForChar(string $sender): array {
		return $this->db->table(RaidPointsLog::getTable())
			->where('username', $sender)
			->orderByDesc('id')
			->limit(50)
			->asObjArr(RaidPointsLog::class);
	}

	/** The refusal of a command that only works in tells */
	private static function onlyInTells(string $command): Content {
		return B::formatError(
			'The <strong>{command}</strong> command only works in tells.',
			command: B::text(B::symbol(), $command),
		);
	}

	private function raidPunish(
		CmdContext $context,
		int $points,
		?string $reason
	): void {
		if (!isset($this->raidController->raid)) {
			$context->reply(B::error(RaidController::ERR_NO_RAID));
			return;
		}
		if ($this->raidRewardRequiresLock && !$this->raidController->raid->locked) {
			$context->reply(B::error('The raid must be locked before you can punish raiders!'));
			return;
		}
		$raid = $this->raidController->raid;
		$numRecipients = $this->awardRaidPoints($raid, $context->char->name, $points * -1, $reason);
		$this->routeMessage('reward', B::format(
			'<strong>{points}</strong> {were} removed from all raiders ({recipients}) by <strong>{name}</strong> :: {list}',
			points: B::count($points, 'point'),
			were: ($points === 1) ? 'was' : 'were',
			recipients: $numRecipients,
			name: $context->char->name,
			list: $this->raidMemberController->raidListLink($raid),
		));
	}

	private function giveRaidReward(
		CmdContext $context,
		int $points,
		?string $reason
	): void {
		if (!isset($this->raidController->raid)) {
			$context->reply(B::error(RaidController::ERR_NO_RAID));
			return;
		}
		if ($this->raidRewardRequiresLock && !$this->raidController->raid->locked) {
			$context->reply(B::error('The raid must be locked before you can reward raiders!'));
			return;
		}
		$raid = $this->raidController->raid;
		$numRecipients = $this->awardRaidPoints($raid, $context->char->name, $points, $reason);
		$this->routeMessage('reward', B::format(
			'<strong>{points}</strong> {given} to all raiders (<strong>{recipients}</strong>) by {name} :: {list}',
			points: $points,
			given: ($points === 1) ? 'point was given' : 'points were given',
			recipients: $numRecipients,
			name: $context->char->name,
			list: $this->raidMemberController->raidListLink($raid),
		));
	}
}
