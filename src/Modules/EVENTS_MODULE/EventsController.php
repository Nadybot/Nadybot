<?php declare(strict_types=1);

namespace Nadybot\Modules\EVENTS_MODULE;

use function Safe\strtotime;

use AO\Markup\{
	Build as B,
	Builder\SectionBuilder,
	Content,
	Document,
	InlineContent,
};
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	CmdContext,
	Config\BotConfig,
	DB,
	Events\JoinMyPrivEvent,
	Events\LogonEvent,
	ExportCharacter,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\PLAYER_LOOKUP\PlayerManager,
	MyOrg,
	Nadybot,
	ParamClass\PUuid,
	Types\AccessLevel,
	Types\ExporterInterface,
	Types\ImporterInterface,
	Util,
};
use Psr\Log\LoggerInterface;
use Safe\Exceptions\DatetimeException;
use Throwable;

/**
 * @author Legendadv (RK2)
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations,
	NCA\Exporter('events'),
	NCA\Importer('events', ExportEvent::class),
	NCA\DefineCommand(
		command: 'events',
		accessLevel: AccessLevel::Guest,
		description: 'View/Join/Leave events',
		alias: 'event',
	),
	NCA\DefineCommand(
		command: EventsController::CMD_EVENT_MANAGE,
		accessLevel: AccessLevel::Mod,
		description: 'Add/change or delete an event',
	),
]
class EventsController extends ModuleInstance implements ImporterInterface, ExporterInterface {
	public const string CMD_EVENT_MANAGE = 'events add/change/delete';

	/** Maximum number of events shown */
	#[NCA\Setting\Number(options: [5, 10, 15, 20])]
	public int $numEventsShown = 5;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private MyOrg $myOrg;

	/** Show the five closest past and upcoming events */
	#[NCA\HandlesCommand('events')]
	public function eventsCommand(CmdContext $context): void {
		$context->reply($this->getEvents() ?? 'No events entered yet.');
	}

	/**
	 * Add a new event
	 *
	 * An event ID is returned when you submit an event.
	 * This is the ID you will use to change data regarding that event.
	 */
	#[NCA\HandlesCommand(self::CMD_EVENT_MANAGE)]
	public function eventsAddCommand(CmdContext $context, #[Str('add')] string $action, InlineContent $eventName): void {
		$event = new EventModel(
			time_submitted: time(),
			submitter_name: $context->char->name,
			event_name: StoredText::fromContent($eventName),
			event_date: null,
		);
		$this->db->insert($event);
		$context->reply(B::formatSuccess(
			'Event <kbd>{name}</kbd> was added [Event ID <strong>{id}</strong>].',
			name: StoredText::display($this->markup, $event->event_name),
			id: $event->id->toString(),
		));
	}

	/** Delete an event */
	#[NCA\HandlesCommand(self::CMD_EVENT_MANAGE)]
	public function eventsRemoveCommand(
		CmdContext $context,
		#[Remove] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getEvent($id);
		if ($row === null) {
			$context->reply(self::noSuchEvent($id));
			return;
		}
		$this->db->table(EventModel::getTable())->where('id', $id)->delete();
		$context->reply(B::formatSuccess('Event with id <strong>{id}</strong> has been deleted.', id: $id));
	}

	/** Change the description of an event */
	#[NCA\HandlesCommand(self::CMD_EVENT_MANAGE)]
	public function eventsSetDescCommand(
		CmdContext $context,
		#[Str('setdesc')] string $action,
		PUuid $id,
		InlineContent $description
	): void {
		$id = $id();
		$row = $this->getEvent($id);
		if ($row === null) {
			$context->reply(self::noSuchEvent($id));
			return;
		}
		$this->db->table(EventModel::getTable())
			->where('id', $id)
			->update(['event_desc' => StoredText::fromContent($description)]);
		$context->reply(B::formatSuccess(
			'Description for event with id <strong>{id}</strong> has been updated.',
			id: $id,
		));
	}

	/** Change the date of an event */
	#[NCA\HandlesCommand(self::CMD_EVENT_MANAGE)]
	public function eventsSetDateCommand(
		CmdContext $context,
		#[Str('setdate')] string $action,
		PUuid $id,
		string $date,
	): void {
		$id = $id();
		$row = $this->getEvent($id);
		if ($row === null) {
			$context->reply(self::noSuchEvent($id));
			return;
		}
		try {
			$eventDate = strtotime($date);
		} catch (DatetimeException) {
			$context->reply(B::formatError('<kbd>{date}</kbd> is not a valid date/time.', date: $date));
			return;
		}
		$this->db->table(EventModel::getTable())
			->where('id', $id)
			->update(['event_date' => $eventDate]);
		$context->reply(B::formatSuccess(
			'Date/Time for event with id <strong>{id}</strong> has been updated.',
			id: $id,
		));
	}

	public function getEvent(\Stringable|string $id): ?EventModel {
		return $this->db->table(EventModel::getTable())
			->where('id', (string)$id)
			->firstObj(EventModel::class);
	}

	/** Join event #id */
	#[NCA\HandlesCommand('events')]
	public function eventsJoinCommand(
		CmdContext $context,
		#[Str('join')] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getEvent($id);
		if ($row === null) {
			$context->reply(self::noSuchEvent($id));
			return;
		}
		if (isset($row->event_date) && time() >= ($row->event_date + (3_600 * 3))) {
			$context->reply(B::error('You cannot join an event once it has already passed!'));
			return;
		}
		// cannot join an event after 3 hours past its starttime
		$attendees = $row->getAttendees();
		if (in_array($context->char->name, $attendees, true)) {
			$context->reply(B::error('You are already on the event list.'));
			return;
		}
		$attendees []= $context->char->name;
		$this->db->table(EventModel::getTable())
			->where('id', $id)
			->update(['event_attendees' => implode(',', $attendees)]);
		$context->reply(B::success('You have been added to the event.'));
	}

	/** Leave event #id */
	#[NCA\HandlesCommand('events')]
	public function eventsLeaveCommand(
		CmdContext $context,
		#[Str('leave')] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getEvent($id);
		if ($row === null) {
			$context->reply(self::noSuchEvent($id));
			return;
		}
		if (isset($row->event_date) && time() >= ($row->event_date + (3_600 * 3))) {
			$context->reply(B::error('You cannot leave an event once it has already passed!'));
			return;
		}
		$attendees = $row->getAttendees();
		if (!in_array($context->char->name, $attendees, true)) {
			$context->reply(B::error('You are not on the event list.'));
			return;
		}
		$attendees = array_diff($attendees, [$context->char->name]);
		$this->db->table(EventModel::getTable())
			->where('id', $id)
			->update(['event_attendees' => implode(',', $attendees)]);
		$context->reply(B::success('You have been removed from the event.'));
	}

	/** List all characters marked as joining event #id */
	#[NCA\HandlesCommand('events')]
	public function eventsListCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getEvent($id);
		if ($row === null) {
			$context->reply(self::noSuchEvent($id));
			return;
		}
		$attendees = $row->getAttendees();
		if (count($attendees) === 0) {
			$context->reply('No one has signed up to attend this event.');
			return;
		}
		sort($attendees);
		$list = B::ul();
		foreach ($attendees as $name) {
			$list->addItem($this->renderAttendee($name));
		}
		$window = B::window("Players Attending Event {$id} (" . count($attendees) . ')')->add(
			B::p(
				'[',
				B::cmd("events join {$id}", 'join this event'),
				'] [',
				B::cmd("events leave {$id}", 'leave this event'),
				']',
			),
			B::section('Currently planning to attend', $list),
		);

		$context->reply($window->asDocument());
	}

	/** The window with the closest upcoming and past events, null if there are none */
	public function getEvents(): ?Document {
		$events = $this->db->table(EventModel::getTable())
			->orderByDesc('event_date')
			->limit($this->numEventsShown)
			->asObj(EventModel::class)
			->toList();
		if (count($events) === 0) {
			return null;
		}
		return $this->renderEvents($events, time());
	}

	/**
	 * The window with the given events, upcoming ones first
	 *
	 * @param non-empty-list<EventModel> $events Sorted by date, the latest first
	 */
	public function renderEvents(array $events, int $now): Document {
		$updated = 0;
		$upcoming = [];
		$past = [];
		foreach ($events as $event) {
			$updated = max($updated, $event->time_submitted);
			if (!isset($event->event_date) || $event->event_date > $now) {
				// The next event comes first
				array_unshift($upcoming, $this->renderEvent($event, true));
			} else {
				$past []= $this->renderEvent($event, false);
			}
		}
		$window = B::window('Events [Last updated ' . Util::date($updated) . ']');
		if (count($upcoming) > 0) {
			$window->add(B::section('Upcoming Events', ...$upcoming));
		}
		if (count($past) > 0) {
			$window->add(B::section('Past Events', ...$past));
		}
		return $window->asDocument();
	}

	/** Show events to org members logging on */
	#[NCA\HandlesEvent]
	public function logonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->chatBot->isReady()
			|| !$this->myOrg->isMember($sender)
			|| $eventObj->wasOnline !== false
			|| !$this->hasRecentEvents()
		) {
			return;
		}
		$events = $this->getEvents();
		if (isset($events)) {
			$this->chatBot->sendMassTell($events, $sender);
		}
	}

	/** Show events to characters joining the private channel */
	#[NCA\HandlesEvent]
	public function joinPrivEvent(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->hasRecentEvents()) {
			return;
		}
		$events = $this->getEvents();
		if (!isset($events)) {
			return;
		}
		$this->chatBot->sendMassTell($events, $sender);
	}

	public function hasRecentEvents(): bool {
		$sevenDays = time() - (86_400 * 7);
		return $this->db->table(EventModel::getTable())
			->where('event_date', '>', $sevenDays)
			->exists();
	}

	/** @param string $sender Name of the character seeing the tile */
	#[
		NCA\NewsTile(
			name: 'events',
			description: 'Shows upcoming events - if any',
			example: '<section>'.
				'<h2>Events [<u>see more</u>]</h2>'.
				'2021-10-31 <strong>GSP Halloween Party</strong>'.
				'</section>'
		)
	]
	public function eventsTile(string $sender): ?Content {
		$data = $this->db->table(EventModel::getTable())
			->whereNull('event_date')
			->orWhere('event_date', '>', time())
			->orderBy('event_date')
			->limit($this->numEventsShown)
			->asObj(EventModel::class);
		if ($data->count() === 0) {
			return null;
		}
		return $this->renderTile($data->toList());
	}

	/** @param list<EventModel> $events */
	public function renderTile(array $events): Content {
		$lines = array_map(
			fn (EventModel $event): InlineContent => B::text(
				(isset($event->event_date) && $event->event_date > 0) ? B::datetime($event->event_date) : 'soon',
				': ',
				B::strong(StoredText::display($this->markup, $event->event_name)),
			),
			$events,
		);
		return B::section(
			B::text('Events [', B::cmd('events', 'see more'), ']'),
			B::p(B::join($lines, B::br())),
		);
	}

	/** @return list<ExportEvent> */
	public function export(DB $db, LoggerInterface $logger): array {
		return $db->table(EventModel::getTable())
			->asObj(EventModel::class)
			->map(static function (EventModel $event): ExportEvent {
				$attendees = array_values(array_diff(explode(',', $event->event_attendees ?? ''), ['']));

				$data = new ExportEvent(
					createdBy: new ExportCharacter(name: $event->submitter_name),
					creationTime: $event->time_submitted,
					name: StoredText::toBbml($event->event_name),
					startTime: $event->event_date,
					description: isset($event->event_desc) ? StoredText::toBbml($event->event_desc) : null,
					attendees: array_map(
						static fn (string $name): ExportCharacter => new ExportCharacter(name: $name),
						$attendees
					),
				);

				return $data;
			})->toList();
	}

	public function import(DB $db, LoggerInterface $logger, array $data, array $rankMap): void {
		$logger->notice('Importing {num_events} events', [
			'num_events' => count($data),
		]);
		$db->awaitBeginTransaction();
		try {
			$logger->notice('Deleting all events');
			$db->table(EventModel::getTable())->truncate();
			foreach ($data as $event) {
				if (!($event instanceof ExportEvent)) {
					throw new InvalidArgumentException('EventsController::import() was called with wrong data format');
				}
				$attendees = [];
				foreach ($event->attendees??[] as $attendee) {
					$name = $attendee->tryGetName();
					if (isset($name)) {
						$attendees []= $name;
					}
				}
				$db->insert(new EventModel(
					time_submitted: $event->creationTime ?? time(),
					submitter_name: $event->createdBy?->tryGetName() ?? $this->config->main->character,
					event_name: StoredText::fromBbml($event->name),
					event_date: $event->startTime ?? null,
					event_desc: isset($event->description) ? StoredText::fromBbml($event->description) : null,
					event_attendees: implode(',', $attendees),
				));
			}
		} catch (Throwable $e) {
			$logger->error('{error}. Rolling back changes.', [
				'error' => rtrim($e->getMessage(), '.'),
				'exception' => $e,
			]);
			return;
		}
		$db->commit();
		$logger->notice('All events imported');
	}

	private static function noSuchEvent(string $id): Content {
		return B::formatError('Could not find an event with id <kbd>{id}</kbd>.', id: $id);
	}

	/** One event with its details, and the links to join or leave it if it is still to come */
	private function renderEvent(EventModel $event, bool $upcoming): SectionBuilder {
		$attendance = B::strong(B::cmd("events list {$event->id}", count($event->getAttendees()) . ' signed up'));
		if ($upcoming) {
			$attendance = B::text(
				$attendance,
				' [',
				B::cmd("events join {$event->id}", 'join'),
				'] [',
				B::cmd("events leave {$event->id}", 'leave'),
				']',
			);
		}
		return B::section(
			StoredText::display($this->markup, $event->event_name),
			B::dl()
				->addField('Event Date', B::datetime($event->event_date, '<Not yet set>'))
				->addField('Event ID', $event->id->toString())
				->addField('Author', $event->submitter_name)
				->add(B::dt('Attendance')->add(B::dd($attendance, emphasised: false)))
				->addField(
					'Description',
					isset($event->event_desc) ? StoredText::display($this->markup, $event->event_desc) : '<empty>',
				)
				->addField('Date Submitted', B::datetime($event->time_submitted)),
		);
	}

	/** A character on the attendee list, with their level, profession and alts */
	private function renderAttendee(string $name): InlineContent {
		$line = [$name];
		$player = $this->playerManager->findInDb($name, $this->db->getDim());
		if ($player !== null) {
			$line []= ', ';
			$line []= B::strong("Lvl {$player->level} {$player->profession?->value}");
		}
		$altInfo = $this->altsController->getAltInfo($name);
		if (count($altInfo->getAllValidatedAlts()) > 0) {
			$label = ($altInfo->main === $name) ? 'alts' : "Alts of {$altInfo->main}";
			array_push($line, ' :: [', B::cmd("alts {$name}", $label), ']');
		}
		return B::text(...$line);
	}
}
