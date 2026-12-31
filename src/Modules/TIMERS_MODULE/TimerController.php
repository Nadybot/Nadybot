<?php declare(strict_types=1);

namespace Nadybot\Modules\TIMERS_MODULE;

use AO\Markup\{Build as B, Content};
use Exception;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	CmdContext,
	Collection,
	DB,
	EventManager,
	Exceptions\SQLException,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\DISCORD\DiscordController,
	Nadybot,
	ParamClass\PDuration,
	ParamClass\PUuid,
	Registry,
	RouteResult,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\MessageEmitter,
	Util,
};
use Nadybot\Core\Attributes\ExposeToAI;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\{Uuid, UuidInterface};
use ReflectionClass;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'rtimer',
		accessLevel: AccessLevel::Guild,
		description: 'Adds a repeating timer',
	),
	NCA\DefineCommand(
		command: 'timers',
		accessLevel: AccessLevel::Guild,
		description: 'Sets and shows timers',
		alias: 'timer'
	),
]
class TimerController extends ModuleInstance implements MessageEmitter {
	/** Times to display timer alerts */
	#[NCA\Setting\Text(
		options: ['1h 15m 1m'],
		help: 'timer_alert_times.aoxml',
	)]
	public string $timerAlertTimes = '1h 15m 1m';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private DiscordController $discordController;

	#[NCA\Inject]
	private EventManager $eventManager;

	/** @var array<string,Timer> */
	private array $timers = [];

	public function getChannelName(): string {
		return Source::SYSTEM . '(timers)';
	}

	#[NCA\Setup]
	public function setup(): void {
		$this->timers = [];

		$data = $this->readAllTimers();
		$data->each(function (Timer $timer): void {
			// remove alerts that have already passed
			// leave 1 alert so that owner can be notified of timer finishing
			while (count($timer->alerts) > 1 && $timer->alerts[0]->time <= time()) {
				array_shift($timer->alerts);
			}

			$this->timers[strtolower($timer->name)] = $timer;
		});

		$this->messageHub->registerMessageEmitter($this);
	}

	/** @return Collection<int,Timer> */
	public function readAllTimers(): Collection {
		$data = $this->db->table(Timer::getTable())
			->select(['id', 'name', 'owner', 'mode', 'endtime', 'settime', 'origin'])
			->addSelect(['callback', 'data', 'alerts'])
			->asObj(Timer::class);
		return $data;
	}

	#[NCA\SettingChangeHandler('timer_alert_times')]
	public function changeTimerAlertTimes(string $settingName, string $oldValue, string $newValue, mixed $data): void {
		$alertTimes = array_reverse(explode(' ', $newValue));
		$oldTime = 0;
		foreach ($alertTimes as $alertTime) {
			$time = Util::parseTime($alertTime);
			if ($time === 0) {
				// invalid time
				throw new Exception("Error saving setting: invalid alert time('{$alertTime}'). For more info type !help timer_alert_times.");
			} elseif ($time <= $oldTime) {
				// invalid alert order
				throw new Exception("Error saving setting: invalid alert order('{$alertTime}'). For more info type !help timer_alert_times.");
			}
			$oldTime = $time;
		}
	}

	/** Checks timers and periodically updates chat with time left */
	#[NCA\Timer(interval: '1sec')]
	public function checkTimers(): void {
		$time = time();

		foreach ($this->timers as $timer) {
			if (count($timer->alerts) === 0) {
				$this->remove($timer->name);
				continue;
			}

			foreach ($timer->alerts as $alert) {
				if ($alert->time > $time) {
					break;
				}

				array_shift($timer->alerts);

				[$name, $method] = explode('.', $timer->callback);
				$instance = Registry::tryGetInstance($name);
				if ($instance === null) {
					$this->logger->error("Error calling callback method '{callback}' for timer '{timer}': Could not find instance '{instance}'.", [
						'callback' => $timer->callback,
						'timer' => $timer->name,
						'instance' => $name,
					]);
					continue;
				}
				try {
					$refClass = new ReflectionClass($instance);
					$refMethod = $refClass->getMethod($method);
					$refMethod->invoke($instance, $timer, $alert);
				} catch (Exception $e) {
					$this->logger->error("Error calling callback method '{callback}' for timer '{timer}': {error}.", [
						'callback' => $timer->callback,
						'timer' => $timer->name,
						'error' => $e->getMessage(),
						'exception' => $e,
					]);
				}
				if (!count($timer->alerts)) {
					$event = new TimerEndEvent(timer: $timer);
					$this->eventManager->dispatch($event);
				}
			}
		}
	}

	public function timerCallback(Timer $timer, Alert $alert): void {
		$this->sendAlertMessage($timer, $alert);
	}

	public function repeatingTimerCallback(Timer $timer, Alert $alert): void {
		$this->sendAlertMessage($timer, $alert);

		if (count($timer->alerts) !== 0) {
			return;
		}
		$endTime = (int)$timer->data + $alert->time;
		while ($endTime <= time()) {
			$endTime += (int)$timer->data;
		}
		$alerts = $this->generateAlerts($timer->owner, $timer->name, $endTime, explode(' ', $this->timerAlertTimes));
		$timer->endtime = $endTime;
		$timer->alerts = $alerts;
		$this->db->update($timer);

		$event = new TimerRepeatEvent(timer: $timer);
		$this->eventManager->dispatch($event);
	}

	public function sendAlertMessage(Timer $timer, Alert $alert): void {
		$msg = $this->markup->parse($alert->message);
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->appendPath(new Source(Source::SYSTEM, 'timers'));
		if (!isset($timer->mode) || $timer->mode === '') {
			$delivered = false;
			if ($this->messageHub->handle($rMsg) === RouteResult::Delivered) {
				$delivered = true;
			}
			if (isset($timer->origin) && !$this->messageHub->hasRouteFromTo($this->getChannelName(), $timer->origin)) {
				$receiver = $this->messageHub->getReceiver($timer->origin);
				if (isset($receiver)) {
					$receiver->receive($rMsg, Safe::pregReplace("/^.*\((.+)\)$/", '$1', $timer->origin));
					$delivered = true;
				}
			}
			if ($delivered) {
				return;
			}
		}
		// @mago-ignore analysis:redundant-logical-operation
		$mode = (isset($timer->mode) && strlen($timer->mode)) ? explode(',', $timer->mode) : [];
		$sent = false;
		foreach ($mode as $sendMode) {
			if ($sendMode === 'priv') {
				$this->chatBot->sendPrivate($msg, true);
				$sent = true;
			} elseif (in_array($sendMode, ['org', 'guild'], true)) {
				$this->chatBot->sendGuild($msg, true);
				$sent = true;
			} elseif ($sendMode === 'discord') {
				$this->discordController->sendDiscord($msg);
				$sent = true;
			}
		}
		if ($sent) {
			return;
		}
		if (isset($timer->origin) && Safe::pregMatches('/^(discordmsg|console)/', $timer->origin)) {
			$receiver = $this->messageHub->getReceiver($timer->origin);
			if (isset($receiver) && $receiver->receive($rMsg, Safe::pregReplace("/^.*\((.+)\)$/", '$1', $timer->origin))) {
				return;
			}
		}
		$this->chatBot->sendMassTell($msg, $timer->owner);
	}

	/** Create a new repeating timer, repeating every &lt;interval&gt; after &lt;initial&gt; */
	#[NCA\HandlesCommand('rtimer')]
	#[NCA\Help\Group('timers')]
	#[NCA\Help\Example(
		command: 'rtimer add 1m 15m Drink reminder',
		description: 'Start a timer that will wait for 1 minute and then go off '.
			'every 15 minutes until deleted'
	)]
	public function rtimerCommand(
		CmdContext $context,
		#[Str('add')] ?string $action,
		PDuration $initial,
		PDuration $interval,
		string $name
	): void {
		$alertChannel = $this->getTimerAlertChannel($context);

		$timer = $this->get($name);
		if ($timer !== null) {
			$context->reply(B::formatError('A timer with the name <kbd>{name}</kbd> is already running.', name: $name));
			return;
		}

		$initialRunTime = $initial->toSecs();
		$runTime = $interval->toSecs();

		if ($runTime < 1) {
			$context->reply(B::error('You must enter a valid time parameter for the run time.'));
			return;
		}

		if ($initialRunTime < 1) {
			$context->reply(B::error('You must enter a valid time parameter for the initial run time.'));
			return;
		}

		$endTime = time() + $initialRunTime;

		$alerts = $this->generateAlerts($context->char->name, $name, $endTime, explode(' ', $this->timerAlertTimes));

		$sendto = $context->sendto;
		$origin = ($sendto instanceof MessageEmitter) ? $sendto->getChannelName() : null;
		$this->add($name, $context->char->name, $alertChannel, $alerts, 'timercontroller.repeatingTimerCallback', (string)$runTime, $origin);

		$context->reply(B::formatSuccess(
			'Repeating timer <strong>{name}</strong> will go off in {initial} and repeat every {interval}.',
			name: $name,
			initial: B::duration($initialRunTime),
			interval: B::duration($runTime),
		));

		$sTimer = new SyncTimerEvent(
			name: $name,
			endtime: $endTime,
			settime: time(),
			interval: $runTime,
			owner: $context->char->name,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($sTimer);
	}

	/** Show a specific timer */
	#[NCA\HandlesCommand('timers')]
	#[NCA\Help\Group('timers')]
	public function timersViewCommand(CmdContext $context, #[Str('view')] string $action, string $id): void {
		$timer = $this->get($id);
		if ($timer === null) {
			$context->reply(
				Uuid::isValid($id)
					? B::formatError('Could not find timer <kbd>{id}</kbd>.', id: $id)
					: B::formatError('Could not find a timer named <kbd>{id}</kbd>.', id: $id)
			);
			return;
		}
		$context->reply(B::format(
			'Timer <strong>{name}</strong> has <strong>{left}</strong> left.',
			name: $timer->name,
			left: isset($timer->endtime) ? B::duration($timer->endtime - time()) : 'an unknown amount of time',
		));
	}

	/**
	 * Remove a timer
	 *
	 * You can only remove other peoples' timers if you are a moderator or higher
	 */
	#[NCA\HandlesCommand('timers')]
	#[NCA\Help\Group('timers')]
	public function timersRemoveCommand(CmdContext $context, #[Remove] string $action, PUuid $id): void {
		$id = $id();
		$timer = $this->get($id);
		if ($timer === null) {
			$context->reply(B::formatError('Could not find timer <kbd>{id}</kbd>.', id: $id));
			return;
		}
		if ($timer->owner !== $context->char->name && !$this->accessManager->checkAccess($context->char->name, AccessLevel::Mod)) {
			$context->reply(B::error('You must own this timer or have moderator access in order to remove it.'));
			return;
		}
		$event = new TimerDelEvent(timer: $timer);
		$this->eventManager->dispatch($event);
		$this->remove($id);
		$context->reply(B::formatSuccess('Removed timer <strong>{name}</strong>.', name: $timer->name));
	}

	/** Add a new timer that triggers after &lt;duration&gt; */
	#[NCA\HandlesCommand('timers')]
	#[NCA\Help\Group('timers')]
	public function timersAddCommand(
		CmdContext $context,
		#[Str('add')] ?string $action,
		PDuration $duration,
		?string $name
	): void {
		$name ??= $context->char->name;

		$runTime = $duration->toSecs();
		$error = $this->checkNewTimer($name, $runTime);
		if (isset($error)) {
			$context->reply($error);
			return;
		}
		$alertChannel = $this->getTimerAlertChannel($context);

		$sendto = $context->sendto;
		$origin = ($sendto instanceof MessageEmitter) ? $sendto->getChannelName() : null;
		$context->reply($this->addTimer($context->char->name, $name, $runTime, $alertChannel, null, $origin));
		$sTimer = new SyncTimerEvent(
			name: $name,
			endtime: time() + $runTime,
			settime: time(),
			interval: null,
			owner: $context->char->name,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($sTimer);
	}

	/** Show all currently running timers and repeating timers */
	#[NCA\HandlesCommand('timers')]
	#[NCA\Help\Group('timers')]
	public function timersListCommand(CmdContext $context): void {
		$timers = $this->getAllTimers();
		$count = count($timers);
		if ($count === 0) {
			$context->reply(B::text('No timers currently running.'));
			return;
		}
		// Sort timers by time until going off
		usort($timers, static function (Timer $a, Timer $b): int {
			// @mago-ignore analysis:possibly-null-operand,possibly-null-operand
			return $a->endtime <=> $b->endtime; // @phpstan-ignore-line
		});
		$window = B::window("Timers ({$count})");
		foreach ($timers as $timer) {
			$repeats = null;
			if ($timer->callback === 'timercontroller.repeatingTimerCallback') {
				$repeats = B::duration((int)$timer->data);
			}
			$window->add(B::section(
				B::text($timer->name, ' ', B::cmd("timers rem {$timer->id}", 'Remove')),
				B::dl()
					->addField('Time left', isset($timer->endtime) ? B::strong(B::duration($timer->endtime - time())) : 'unknown')
					->addField('Repeats every', $repeats)
					->addField('Set by', B::strong($timer->owner)),
			));
		}
		$context->reply($window->asDocument());
	}

	/**
	 * Generate alerts out of an alert specification
	 *
	 * @param string           $sender     Name of the player
	 * @param string           $name       Name of the alert
	 * @param int              $endTime    When to trigger the timer
	 * @param iterable<string> $alertTimes A list of alert times (human readable)
	 *
	 * @return list<Alert>
	 */
	public function generateAlerts(string $sender, string $name, int $endTime, iterable $alertTimes): array {
		$alerts = [];

		foreach ($alertTimes as $alertTime) {
			$time = Util::parseTime($alertTime);
			if ($endTime - $time > time()) {
				$alerts []= new Alert(
					message: $this->markup->aoxml(B::format(
						'Reminder: Timer <strong>{name}</strong> has <strong>{left}</strong> left. [set by <strong>{sender}</strong>]',
						name: $name,
						left: B::duration($time),
						sender: $sender,
					)),
					time: $endTime - $time,
				);
			}
		}

		if ($endTime > time()) {
			$alerts []= new Alert(
				message: $this->markup->aoxml(
					($name === $sender)
						? B::format('<strong>{sender}</strong>, your timer has gone off.', sender: $sender)
						: B::format('<strong>{sender}</strong>, your timer named <strong>{name}</strong> has gone off.', sender: $sender, name: $name)
				),
				time: $endTime
			);
		}

		return $alerts;
	}

	/**
	 * Add a timer
	 *
	 * @param string       $sender  Name of the creator
	 * @param string       $name    Name of the timer
	 * @param int          $runTime When to trigger
	 * @param ?string      $channel Where to show (comma-separated)
	 * @param ?list<Alert> $alerts  List of alerts when to display things
	 *
	 * @return Content Message to display
	 *
	 * @throws SQLException
	 */
	public function addTimer(string $sender, string $name, int $runTime, ?string $channel=null, ?array $alerts=null, ?string $origin=null): Content {
		$error = $this->checkNewTimer($name, $runTime);
		if (isset($error)) {
			return $error;
		}

		$endTime = time() + $runTime;

		if ($alerts === null) {
			$alerts = $this->generateAlerts($sender, $name, $endTime, explode(' ', $this->timerAlertTimes));
		}

		$this->add($name, $sender, $channel, $alerts, 'timercontroller.timerCallback', null, $origin);

		return B::formatSuccess(
			'Timer <strong>{name}</strong> has been set for <strong>{time}</strong>.',
			name: $name,
			time: B::duration($runTime),
		);
	}

	/** @param list<Alert> $alerts */
	public function add(
		string $name,
		string $owner,
		?string $mode,
		array $alerts,
		string $callback,
		?string $data=null,
		?string $origin=null,
		?UuidInterface $id=null
	): Timer {
		usort($alerts, static function (Alert $a, Alert $b): int {
			return $a->time <=> $b->time;
		});

		/** @var ?Alert */
		$lastAlert = last($alerts);
		$timer = new Timer(
			id: $id,
			name: $name,
			owner: $owner,
			endtime: $lastAlert?->time,
			settime: time(),
			callback: $callback,
			data: $data,
			origin: $origin,
			mode: strlen($mode??'') ? $mode : null,
			alerts: $alerts,
		);

		$event = new TimerStartEvent(timer: $timer);

		$this->db->insert($timer);

		$this->timers[strtolower($name)] = $timer;
		$this->eventManager->dispatch($event);
		return $timer;
	}

	public function remove(string|\Stringable $name): void {
		$name = (string)$name;
		if (!Uuid::isValid($name)) {
			$this->db->table(Timer::getTable())
				->whereIlike('name', $name)
				->delete();
			unset($this->timers[strtolower($name)]);
			return;
		}
		$this->db->table(Timer::getTable())->delete($name);
		foreach ($this->timers as $tName => $timer) {
			if ($timer->id->toString() === $name) {
				unset($this->timers[$tName]);
				return;
			}
		}
	}

	public function get(\Stringable|string $name): ?Timer {
		$timer = $this->timers[strtolower((string)$name)] ?? null;
		if (isset($timer)) {
			return $timer;
		}
		foreach ($this->timers as $tName => $curTimer) {
			if ($curTimer->id->toString() === (string)$name) {
				return $curTimer;
			}
		}
		return null;
	}

	/**
	 * Get a list of all timers and alarms currently running
	 *
	 * @return array<string,Timer>
	 */
	#[ExposeToAI('list_alarms')]
	public function getAllTimers(): array {
		return $this->timers;
	}

	/**
	 * Remove a timer/alarm
	 *
	 * @param string $name Nameof the timer/alarm
	 *
	 * @return string Success message
	 */
	#[ExposeToAI('remove_alarm')]
	public function removeAlarm(string $name): string {
		$this->remove($name);
		return "Timer {$name} removed.";
	}

	/**
	 * Create a new timer/alarm
	 *
	 * @param string $name     Name of the timer/alarm
	 * @param int    $duration In how many seconds should the timer go off?
	 *
	 * @return string Success message
	 */
	#[ExposeToAI('create_alarm')]
	public function createNewTimer(CmdContext $context, string $name, int $duration): string {
		$alertChannel = $this->getTimerAlertChannel($context);

		$sendto = $context->sendto;
		$origin = ($sendto instanceof MessageEmitter) ? $sendto->getChannelName() : null;
		return $this->markup->plain($this->addTimer(
			sender: $context->char->name,
			name: $name,
			runTime: $duration,
			channel: $alertChannel,
			origin: $origin,
		));
	}

	/** Sync external timers to local timers */
	#[NCA\HandlesEvent]
	public function syncExtTimers(SyncTimerEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$timerName = $event->name;
		$i = 1;
		while ($this->get($timerName) !== null) {
			$timerName = $event->name . '-' . (++$i);
		}
		$event->name = $timerName;

		$alerts = $this->generateAlerts($event->owner, $event->name, $event->endtime, explode(' ', $this->timerAlertTimes));
		if (isset($event->interval)) {
			$this->add($event->name, $event->owner, null, $alerts, 'timercontroller.repeatingTimerCallback', (string)$event->interval);
		} else {
			$this->add($event->name, $event->owner, null, $alerts, 'timercontroller.timerCallback');
		}
	}

	protected function getTimerAlertChannel(CmdContext $context): string {
		// Timers via tell always create tell alerts only
		if (isset($context->source) && strncmp($context->source, 'aotell(', 7) === 0) {
			return 'msg';
		}
		return '';
	}

	/** Why a timer with this name and run time cannot be created, or null if it can */
	private function checkNewTimer(string $name, int $runTime): ?Content {
		if ($name === '') {
			return B::error('You must give the timer a name.');
		}
		if ($this->get($name) !== null) {
			return B::formatError('A timer named <kbd>{name}</kbd> is already running.', name: $name);
		}
		if ($runTime < 1) {
			return B::error('You must enter a valid time parameter.');
		}
		if (strlen($name) > 255) {
			return B::error('You cannot use timer names longer than 255 characters.');
		}
		return null;
	}
}
