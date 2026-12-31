<?php declare(strict_types=1);

namespace Nadybot\Modules\CITY_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	EventManager,
	Events\Event,
	Events\GuildChannelMsgEvent,
	Events\LogonEvent,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\ALTS\AltsController,
	MyOrg,
	Nadybot,
	Registry,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\MessageEmitter,
};
use Nadybot\Modules\WEBSERVER_MODULE\StatsController;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'cloak',
		accessLevel: AccessLevel::Guild,
		description: 'Show the status of the city cloak',
		alias: 'city'
	),
]
class CloakController extends ModuleInstance implements MessageEmitter {
	/** Show cloak status to players at logon */
	#[NCA\Setting\Options(options: [
		'Never' => 0,
		'When cloak is down' => 1,
		'Always' => 2,
	])]
	public int $showcloakstatus = 1;

	/** How often to spam guild channel when cloak is down */
	#[NCA\Setting\Time(options: ['2m', '5m', '10m', '15m', '20m'])]
	public int $cloakReminderInterval = 300; // 5m

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private CityWaveController $cityWaveController;

	#[NCA\Inject]
	private StatsController $statsController;

	#[NCA\Inject]
	private MyOrg $myOrg;

	private ?int $lastReminderSent = null;

	#[NCA\Setup]
	public function setup(): void {
		$this->messageHub->registerMessageEmitter($this);
		$cloakStats = new CloakStatsCollector();
		Registry::injectDependencies($cloakStats);
		$this->statsController->registerProvider($cloakStats, 'states');
	}

	public function getChannelName(): string {
		return Source::SYSTEM . '(cloak)';
	}

	/**
	 * Show the current status of the city cloak
	 *
	 * An asterisk (*) will appear next to the person's name if they manually set the cloak to on.
	 */
	#[NCA\HandlesCommand('cloak')]
	public function cloakCommand(CmdContext $context): void {
		$data = $this->db->table(OrgCity::getTable())
			->whereIn('action', ['on', 'off'])
			->orderByDesc('time')
			->limit(20)
			->asObj(OrgCity::class);
		if ($data->count() === 0) {
			$context->reply(B::text('Unknown status on cloak!'));
			return;
		}

		/** @var OrgCity */
		$firstRow = $data->first();
		$timeSinceChange = time() - $firstRow->time;
		$remaining = self::remaining(3_600 - $timeSinceChange);

		if ($timeSinceChange >= 3_600 && $firstRow->action === 'off') {
			$msg = B::format('The cloaking device is <off>disabled</off>. It is possible to enable it.');
		} elseif ($timeSinceChange < 3_600 && $firstRow->action === 'off') {
			$msg = B::format('The cloaking device is <off>disabled</off>. It is possible in {time} to enable it.', time: $remaining);
		} elseif ($timeSinceChange >= 3_600 && $firstRow->action === 'on') {
			$msg = B::format('The cloaking device is <on>enabled</on>. It is possible to disable it.');
		} elseif ($timeSinceChange < 3_600 && $firstRow->action === 'on') {
			$msg = B::format('The cloaking device is <on>enabled</on>. It is possible in {time} to disable it.', time: $remaining);
		} else {
			$msg = B::text('The cloaking device is in an unknown state.');
		}

		$table = B::table()->addHeaderRow(B::th('Time'), B::th('Action'), B::th('Character'));
		foreach ($data as $row) {
			$table->addRow(B::datetime($row->time), "turned {$row->action}", $row->player);
		}
		$window = B::window('Cloak History')->add($table);
		$context->reply(B::document($msg, ' ', $window->link()));
	}

	/**
	 * A time left in the format of the duration widget, without the seconds
	 *
	 * Durations under a minute keep their seconds, like Util::unixtimeToReadable($seconds, false).
	 */
	public static function remaining(int $seconds): InlineContent {
		$duration = B::duration($seconds < 60 ? $seconds : $seconds - $seconds % 60);
		assert($duration instanceof InlineContent);
		return $duration;
	}

	/** Manually set the cloak status to on (in case the bot was offline when it was raised) */
	#[NCA\HandlesCommand('cloak')]
	public function cloakRaiseCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('raise', 'on')] string $action
	): void {
		/** @var ?OrgCity */
		$row = $this->getLastOrgEntry(true);

		if ($row !== null && $row->action === 'on') {
			$msg = B::formatError('The cloaking device is already <on>enabled</on>.');
		} else {
			$this->db->insert(new OrgCity(
				time: time(),
				action: 'on',
				player: "{$context->char->name}*",
			));
			$msg = B::formatSuccess("The cloaking device has been manually enabled in the bot (you must still enable the cloak if it's disabled).");
		}

		$context->reply($msg);
		$event = new CloakRaiseEvent(player: $context->char->name);
		$this->eventManager->dispatch($event);
	}

	/** Records when the cloak is raised or lowered */
	#[NCA\HandlesEvent]
	public function recordCloakChangesEvent(GuildChannelMsgEvent $eventObj): void {
		if (isset($eventObj->sender)
			|| !count($arr = Safe::pregMatch('/^(.+) turned the cloaking device in your city (on|off).$/i', $eventObj->message))
		) {
			return;
		}
		$this->db->insert(new OrgCity(
			time: time(),
			action: $arr[2],
			player: $arr[1],
		));
		if ($arr[2] === 'on') {
			$event = new CloakRaiseEvent(player: $arr[1]);
		} else {
			$event = new CloakLowerEvent(player: $arr[1]);
		}
		$this->eventManager->dispatch($event);
	}

	public function getLastOrgEntry(bool $cloakOnly=false): ?OrgCity {
		$query = $this->db->table(OrgCity::getTable())
			->orderByDesc('time')
			->limit(1);
		if ($cloakOnly) {
			$query->whereIn('action', ['on', 'off']);
		}
		return $query->firstObj(OrgCity::class);
	}

	public function sendCloakMessage(string|Content $message): void {
		$e = $this->markup->routableMessage($message);
		$e->prependPath(new Source(
			Source::SYSTEM,
			'cloak'
		));
		$this->messageHub->handle($e);
	}

	/** Checks timer to see if cloak can be raised or lowered */
	#[NCA\Timer(interval: '1min')]
	public function checkTimerEvent(Event $eventObj): void {
		$row = $this->getLastOrgEntry();
		if ($row === null) {
			return;
		}
		$timeSinceChange = time() - $row->time;
		if ($row->action === 'off') {
			// send message to org chat every 5 minutes that the cloaking device is
			// disabled past the time that the cloaking device could be enabled.
			$interval = $this->cloakReminderInterval;
			$canSendReminder = !isset($this->lastReminderSent)
				|| (time() - $this->lastReminderSent) > $interval;
			if ($timeSinceChange >= 60*60 && $canSendReminder) {
				$this->sendCloakMessage(B::format(
					'The cloaking device was disabled by <strong>{player}</strong> {time} ago. It is possible to enable it.',
					player: $row->player,
					time: self::remaining($timeSinceChange),
				));
				$this->lastReminderSent = time();
			}
		} elseif ($row->action === 'on') {
			if ($timeSinceChange >= 60*60 && $timeSinceChange < 61*60) {
				$this->sendCloakMessage(B::text('The cloaking device was enabled one hour ago. Alien attacks can now be initiated.'));
			}
		}
	}

	/** Reminds the player who lowered cloak to raise it */
	#[NCA\Timer(interval: '1min')]
	public function cloakReminderEvent(Event $eventObj): void {
		$row = $this->getLastOrgEntry(true);
		if ($row === null || $row->action === 'on') {
			return;
		}

		$timeSinceChange = time() - $row->time;
		$canEnableIn = B::format(
			'The cloaking device is <off>disabled</off>. It is possible in {time} to enable it.',
			time: self::remaining(3_600 - $timeSinceChange),
		);

		// 10 minutes before, send tell to player
		if ($timeSinceChange >= 49*60 && $timeSinceChange <= 50*60) {
			$msg = $canEnableIn;
		} elseif ($timeSinceChange >= 58*60 && $timeSinceChange <= 59*60) {
			// 1 minute before send tell to player
			$msg = $canEnableIn;
			// @phpstan-ignore-next-line
		} elseif ($timeSinceChange >= 59*60 && ($timeSinceChange % (60*5) <= 60)) {
			// when cloak can be raised, send tell to player and
			// every 5 minutes after, send tell to player
			$msg = B::format('The cloaking device is <off>disabled</off>. Please enable it now.');
		} else {
			return;
		}

		// send message to all online alts
		$altInfo = $this->altsController->getAltInfo($row->player);
		foreach ($altInfo->getOnlineAlts() as $name) {
			$this->chatBot->sendMassTell($msg, $name);
		}
	}

	/** Show cloak status to guild members logging in */
	#[NCA\HandlesEvent]
	public function cityGuildLogonEvent(LogonEvent $eventObj): void {
		if (!$this->chatBot->isReady()
			|| !$this->myOrg->isMember($eventObj->sender)
			|| $eventObj->wasOnline !== false
		) {
			return;
		}

		$data = $this->getCloakStatus();
		if (!isset($data)) {
			return;
		}

		if ($data->status <= $this->showcloakstatus) {
			$this->chatBot->sendMassTell($data->message, $eventObj->sender);
		}
	}

	#[
		NCA\NewsTile(
			name: 'cloak-status',
			description: "Shows the current status of the city cloak, if and when\n".
				'new raids can be initiated',
			example: '<section title="City">'.
				'The cloaking device is <on>enabled</on>. It is possible to disable it.'.
				'</section>'
		)
	]
	public function cloakStatusTile(string $sender): ?Content {
		$data = $this->getCloakStatus();
		if (!isset($data)) {
			return null;
		}
		return B::section('City', B::p($data->message));
	}

	protected function getCloakStatus(): ?CloakStatus {
		$row = $this->getLastOrgEntry(true);

		if ($row === null) {
			return null;
		}
		$timeSinceChange = time() - $row->time;
		$remaining = self::remaining(3_600 - $timeSinceChange);

		if ($timeSinceChange >= 60*60 && $row->action === 'off') {
			return new CloakStatus(
				status: 1,
				message: B::format('The cloaking device is <off>disabled</off>. It is possible to enable it.'),
			);
		} elseif ($timeSinceChange < 60*30 && $row->action === 'off') {
			$wave = $this->cityWaveController->getWave();
			$waitingFor = match (true) {
				$wave === 9 => B::format(' - Waiting for <strong>General</strong>.'),
				isset($wave) => B::format(' - Waiting for <strong>wave {wave}</strong>.', wave: $wave),
				default => null,
			};
			return new CloakStatus(
				status: 1,
				message: B::text(B::format('RAID IN PROGRESS, <red>DO NOT ENTER CITY!</red>'), $waitingFor),
			);
		} elseif ($timeSinceChange < 60*60 && $row->action === 'off') {
			return new CloakStatus(
				status: 1,
				message: B::format('Cloaking device is <off>disabled</off>. It is possible in <strong>{time}</strong> to enable it.', time: $remaining),
			);
		} elseif ($timeSinceChange >= 60*60 && $row->action === 'on') {
			return new CloakStatus(
				status: 2,
				message: B::format('The cloaking device is <on>enabled</on>. It is possible to disable it.'),
			);
		} elseif ($timeSinceChange < 60*60 && $row->action === 'on') {
			return new CloakStatus(
				status: 2,
				message: B::format('The cloaking device is <on>enabled</on>. It is possible in <strong>{time}</strong> to disable it.', time: $remaining),
			);
		}
		return new CloakStatus(status: 1, message: B::text('Unknown status on city cloak!'));
	}
}
