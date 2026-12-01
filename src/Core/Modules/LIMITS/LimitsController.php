<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\LIMITS;

use AO\Markup\{Build as B, Content};

use AO\Package;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	AuditAction,
	CommandHandler,
	Config\BotConfig,
	DBSchema\Audit,
	DBSchema\Player,
	Events\CmdEvent,
	Events\SuccessCmdEvent,
	Exceptions\UserException,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\BAN\BanController,
	Nadybot,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\Status,
	Util,
};
use Nadybot\Core\Modules\PLAYER_LOOKUP\{
	PlayerHistory,
	PlayerHistoryData,
	PlayerHistoryManager,
	PlayerManager,
};
use Psr\Log\LoggerInterface;

/**
 * @author Tyrence (RK2)
 */
#[NCA\Instance]
class LimitsController extends ModuleInstance {
	/** @var 3 */
	public const int ALL = 3;

	/** @var 2 */
	public const int FAILURE = 2;

	/** @var 1 */
	public const int SUCCESS = 1;

	/** Minimum level required to send tell to bot */
	#[NCA\Setting\Number(options: [0, 10, 50, 100, 150, 190, 205, 215])]
	public int $tellReqLvl = 0;

	/** Faction required to send tell to bot */
	#[NCA\Setting\Options(options: ['all', 'Omni', 'Neutral', 'Clan', 'not Omni', 'not Neutral', 'not Clan'])]
	public string $tellReqFaction = 'all';

	/** Minimum age of player to send tell to bot */
	#[NCA\Setting\Time(
		options: ['1s', '7days', '14days', '1month', '2months', '6months', '1year', '2years'],
		help: 'limits.aoxml'
	)]
	public int $tellMinPlayerAge = 1;

	/** How to show error messages when limit requirements are not met? */
	#[NCA\Setting\Options(options: [
		'Specific' => 2,
		'Generic' => 1,
		'None' => 0,
	])]
	public int $tellErrorMsgType = 2;

	/** Rate limit: Which commands to account for? */
	#[NCA\Setting\Options(options: [
		'All' => 3,
		'Only errors/denied' => 2,
		'Only successes' => 1,
		'None' => 0,
	])]
	public int $limitsCmdType = 0;

	/** Rate limit: Which time window to check? */
	#[NCA\Setting\Options(options: [
		'5 secs' => 5,
		'10 secs' => 10,
		'30 secs' => 30,
		'1 min' => 60,
	])]
	public int $limitsWindow = 5;

	/** Rate limit: How many commands per time window trigger actions? */
	#[NCA\Setting\Number(options: ['off' => 0, 2, 3, 4, 5, 6, 7, 8, 9, 10])]
	public int $limitsThreshold = 5;

	/** Rate limit: Action when players exceed the allowed command rate */
	#[NCA\Setting\Options(options: [
		'Kick' => 1,
		'Temp. ban' => 2,
		'Kick+Temp. ban' => 3,
		'Temp. ignore' => 4,
		'Kick+Temp. ignore' => 5,
	])]
	public int $limitsOverrateAction = 4;

	/** Rate limit: How long to temporarily ban or ignore? */
	#[NCA\Setting\Time(options: ['1m', '2m', '5m', '10m', '30m', '1h', '6h'])]
	public int $limitsIgnoreDuration = 300;

	/** Rate limit: Ignore rate limit for everyone of this rank or higher */
	#[NCA\Setting\Rank]
	public AccessLevel $limitsExemptRank = AccessLevel::Mod;

	/** @var array<string,list<int>> */
	public array $limitBucket = [];

	/** @var array<string,int> */
	public array $ignoreList = [];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private PlayerHistoryManager $playerHistoryManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private RateIgnoreController $rateIgnoreController;

	#[NCA\Inject]
	private BanController $banController;

	/**
	 * Check if this is a command that doesn't fall under any limits
	 * Reason is that some command should always be allowed to be
	 * executed, regardless of your access rights or faction/level
	 *
	 * @param string $message The command including parameters
	 *
	 * @return bool true if limits are ignored, erlse false
	 */
	public function commandIgnoresLimits(string $message): bool {
		if (strcasecmp($message, 'about') === 0) {
			return true;
		}
		return Safe::pregMatches("/^alt(decline|validate)\s+([a-z0-9-]+)$/i", $message);
	}

	/** Check if $sender is allowed to send $message */
	public function checkTellExecuteAccess(string $sender, string $message): void {
		if (
			$this->commandIgnoresLimits($message)
			|| $this->rateIgnoreController->check($sender)
			// if access level is at least member, skip checks
			|| $this->accessManager->checkAccess($sender, AccessLevel::Member)
		) {
			return;
		}
		$this->checkHasTellAccess($sender);
	}

	public function handleAccessError(string $sender, string $message, string|Content $msg): void {
		$this->logger->notice('{character} denied access to bot due to: {error}', [
			'character' => $sender,
			'error' => is_string($msg) ? $msg : '(markup)',
		]);

		$this->handleLimitCheckFail($msg, $sender);

		$cmd = explode(' ', $message, 2)[0];
		$cmd = strtolower($cmd);

		$r = new RoutableMessage(B::format(
			'Player <strong>{sender}</strong> was denied access to command <kbd>{cmd}</kbd> due to limit checks.',
			sender: $sender,
			cmd: $cmd,
		));
		$r->appendPath(new Source(Source::SYSTEM, 'access-denied'));
		$this->messageHub->handle($r);
	}

	/** React to a $sender being denied to send $msg to us */
	public function handleLimitCheckFail(string|Content $msg, string $sender): void {
		if ($this->tellErrorMsgType === 2) {
			$this->chatBot->sendMassTell($this->markup->error($msg), $sender);
		} elseif ($this->tellErrorMsgType === 1) {
			$this->chatBot->sendMassTell(B::error(B::format('You do not have access to this bot.')), $sender);
		}
	}

	/** Enforce rate limits */
	#[NCA\HandlesEvent]
	public function accountCommandExecution(CmdEvent $event): void {
		if (isset($event->cmdHandler) && !$this->commandHandlerCounts($event->cmdHandler)) {
			return;
		}
		$toCount = $this->limitsCmdType;
		$isSuccess = $event instanceof SuccessCmdEvent;
		$isFailure = !$isSuccess;
		if (($isSuccess && ($toCount & static::SUCCESS) === 0)
			|| ($isFailure && ($toCount & static::FAILURE) === 0)) {
			return;
		}
		$now = time();
		$this->limitBucket[$event->sender] ??= [];
		$this->limitBucket[$event->sender] []= $now;

		if ($this->isOverLimit($event->sender)) {
			$this->executeOverrateAction($event);
		}
	}

	/** Check if $sender has executed more commands per time frame than allowed */
	public function isOverLimit(string $sender): bool {
		$sendersRank = $this->accessManager->getAccessLevelForCharacter($sender);
		if ($sendersRank->atLeast($this->limitsExemptRank)) {
			return false;
		}
		if ($this->rateIgnoreController->check($sender)) {
			return false;
		}
		$timeWindow = $this->limitsWindow;
		$now = time();
		// Remove all entries older than $timeWindow from the queue
		$this->limitBucket[$sender] = array_values(
			array_filter(
				$this->limitBucket[$sender] ?? [],
				static function (int $ts) use ($now, $timeWindow): bool {
					return $ts >= $now - $timeWindow;
				}
			)
		);
		$numExecuted = count($this->limitBucket[$sender]);
		$threshold = $this->limitsThreshold;

		return $threshold && $numExecuted > $threshold;
	}

	/**
	 * Check if a command handler does count against our limits or not.
	 * Aliases for example do not count, because else they would count twice.
	 */
	public function commandHandlerCounts(CommandHandler $ch): bool {
		return !($ch->files === ['CommandAlias.process']);
	}

	/** Trigger the configured action, because $event was over the allowed threshold */
	public function executeOverrateAction(CmdEvent $event): void {
		$action = $this->limitsOverrateAction;
		$blockadeLength = $this->limitsIgnoreDuration;
		if (($action & 1) && $this->chatBot->inChatlist($event->sender)) {
			$this->chatBot->sendPrivate(B::format(
				'Slow it down with the commands, <strong>{sender}</strong>.',
				sender: $event->sender,
			));
			$this->logger->notice('Kicking {character} from private channel.', [
				'character' => $event->sender,
			]);
			$sender = $this->chatBot->getUid($event->sender);
			if (isset($sender)) {
				$this->chatBot->sendPackage(
					package: new Package\Out\PrivateChannelKick(charId: $sender)
				);
			}
			$audit = new Audit(
				actor: $event->sender,
				action: AuditAction::Kick,
				value: 'limits exceeded',
			);
			$this->accessManager->addAudit($audit);
		}
		if ($action & 2) {
			$uid = $this->chatBot->getUid($event->sender);
			if (isset($uid)) {
				$this->logger->notice('Blocking {character} for {duration}s.', [
					'character' => $event->sender,
					'duration' => $blockadeLength,
				]);
				$this->banController->add($uid, $event->sender, $blockadeLength, 'Too many commands executed');
			}
		}
		if ($action & 4) {
			$this->logger->notice('Ignoring {character} for {duration}s.', [
				'character' => $event->sender,
				'duration' => $blockadeLength,
			]);
			$this->ignore($event->sender, $blockadeLength);
		}
	}

	/**
	 * Temporarily ignore $sender for $duration seconds
	 * No command will even be tried to execute, no notification - nothing
	 */
	public function ignore(string $sender, int $duration): bool {
		$this->ignoreList[$sender] = time() + $duration;
		$this->logger->notice('Ignoring {character} for {duration}s.', [
			'character' => $sender,
			'duration' => $duration,
		]);
		return true;
	}

	/** Check if $sender is on the ignore list and still ignored */
	public function isIgnored(string $sender): bool {
		$ignoredUntil = $this->ignoreList[$sender] ?? null;
		return $ignoredUntil !== null && $ignoredUntil >= time();
	}

	/** Check ignores to see if they have expired */
	#[NCA\Timer(interval: '1min', defaultStatus: Status::Enabled)]
	public function expireIgnores(): void {
		$now = time();
		foreach ($this->ignoreList as $name => $expires) {
			if ($expires < $now) {
				unset($this->ignoreList[$name]);
				$this->logger->notice('Unignoring {character}.', [
					'character' => $name,
				]);
			}
		}
	}

	/** Cleanup expired command counts */
	#[NCA\Timer(interval: '10min', defaultStatus: Status::Enabled)]
	public function expireBuckets(): void {
		$now = time();
		$timeWindow = $this->limitsWindow;
		foreach ($this->limitBucket as $user => &$bucket) {
			$bucket = array_values(array_filter(
				$bucket,
				static function (int $ts) use ($now, $timeWindow): bool {
					return $ts >= $now - $timeWindow;
				}
			));
			if (!count($bucket)) {
				unset($this->limitBucket[$user]);
			}
		}
	}

	private function checkHasTellAccess(string $sender): void {
		$tellReqFaction = $this->tellReqFaction;
		$tellReqLevel = $this->tellReqLvl;
		if ($tellReqLevel > 0 || $tellReqFaction !== 'all') {
			// get player info which is needed for following checks
			$player = $this->playerManager->byName($sender);
			$this->checkMeetsLevelAndFactionRequirements($player);
		}
		if ($this->tellMinPlayerAge <= 1) {
			return;
		}
		$history = $this->playerHistoryManager->lookup($sender, $this->config->main->dimension);
		$this->checkMeetsMinAgeRequirements($history);
	}

	/** @throws UserException if requirements not met */
	private function checkMeetsLevelAndFactionRequirements(?Player $whois): void {
		if ($whois === null) {
			throw new UserException(
				B::format('Unable to get your character info for limit checks. Please try again later.')
			);
		}
		$tellReqFaction = $this->tellReqFaction;
		$tellReqLevel = $this->tellReqLvl;

		// check min-lvl
		if ($tellReqLevel > 0 && $tellReqLevel > ($whois->level??0)) {
			throw new UserException(
				B::error(B::format('You must be at least level <strong>{level}</strong>.', level: $tellReqLevel))
			);
		}

		// check faction limit
		if (
			in_array($tellReqFaction, ['Omni', 'Clan', 'Neutral'], true)
			&& $tellReqFaction !== $whois->faction->value
		) {
			throw new UserException(
				B::error(B::format(
					'You must be {faction}.',
					faction: B::style(strtolower($tellReqFaction), $tellReqFaction),
				))
			);
		}
		if (in_array($tellReqFaction, ['not Omni', 'not Clan', 'not Neutral'], true)) {
			$tmp = explode(' ', $tellReqFaction);
			if ($tmp[1] === $whois->faction->value) {
				throw new UserException(
					B::error(B::format(
						'You must not be {faction}.',
						faction: B::style(strtolower($tmp[1]), $tmp[1]),
					))
				);
			}
		}
	}

	/** @throws UserException if requirements not met */
	private function checkMeetsMinAgeRequirements(?PlayerHistory $history): void {
		if ($history === null) {
			throw new UserException(
				B::format('Unable to get your character history for limit checks. Please try again later.')
			);
		}
		$minAge = time() - $this->tellMinPlayerAge;

		/** @var PlayerHistoryData */
		$entry = array_pop($history->data);

		if ($entry->last_changed->getTimestamp() > $minAge) {
			$timeString = Util::unixtimeToReadable($this->tellMinPlayerAge);
			throw new UserException(
				B::error(B::format('You must be at least <strong>{age}</strong> old.', age: $timeString))
			);
		}
	}
}
