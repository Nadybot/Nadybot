<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

use function Safe\strtotime;
use AO\Markup\{Build as B, Content, InlineContent};
use DateInterval;
use DateTimeZone;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Types\AccessLevel,
	Util,
};
use Safe\{DateTime, DateTimeImmutable};
use Safe\Exceptions\DatetimeException;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Arbiter'),
	NCA\DefineCommand(
		command: 'arbiter',
		accessLevel: AccessLevel::Guest,
		description: 'Show current arbiter mission',
		alias: 'icc',
	),
	NCA\DefineCommand(
		command: 'arbiter change',
		accessLevel: AccessLevel::Member,
		description: 'Change current arbiter mission',
	)
]
class ArbiterController extends ModuleInstance {
	/** @var string */
	public const string DIO = 'dio';

	/** @var string */
	public const string AI = 'ai';

	/** @var string */
	public const string BS = 'bs';

	/** @var int */
	public const int CYCLE_LENGTH = 3_628_800;

	#[NCA\Inject]
	private DB $db;

	/** Calculate the next (or current) times for an event */
	public function getNextForType(string $type, ?int $time=null): ArbiterEvent {
		$time ??= time();

		$entry = $this->db->table(ICCArbiter::getTable())
			->where('type', $type)
			->firstObj(ICCArbiter::class);
		if (!isset($entry)) {
			throw new Exception("No arbiter data found for {$type}.");
		}
		$start = $entry->start->getTimestamp();
		$end = $entry->end->getTimestamp();
		$cycles = intdiv($time - $start, static::CYCLE_LENGTH);
		$start += $cycles * static::CYCLE_LENGTH;
		$end += $cycles * static::CYCLE_LENGTH;
		if ($end <= $time) {
			$start += static::CYCLE_LENGTH;
			$end += static::CYCLE_LENGTH;
		}
		return new ArbiterEvent(
			shortName: $type,
			longName: $this->getLongName($type),
			start: $start,
			end: $end,
		);
	}

	/** Calculate the next (or current) times for DIO */
	public function getNextDio(?int $time=null): ArbiterEvent {
		return $this->getNextForType(static::DIO, $time);
	}

	/** Calculate the next (or current) times for PVP Week */
	public function getNextBS(?int $time=null): ArbiterEvent {
		return $this->getNextForType(static::BS, $time);
	}

	/** Calculate the next (or current) times for AI */
	public function getNextAI(?int $time=null): ArbiterEvent {
		return $this->getNextForType(static::AI, $time);
	}

	/** Gets the display name for an event */
	public function getLongName(string $short): string {
		switch ($short) {
			case static::BS:
				return 'PvP week (Battlestation)';
			case static::AI:
				return 'Alien week';
			case static::DIO:
				return 'DIO week';
		}
		return 'unknown';
	}

	/** Get a nice representation of a duration, rounded to minutes */
	public function niceTimeWithoutSecs(int $time): string {
		return Util::unixtimeToReadable($time - ($time % 60));
	}

	/**
	 * Once in a while, the arbiter takes a break and doesn't come to the ICC.
	 * In that case, you can manually set which week you are currently in
	 *
	 * When setting the arbiter week on a Sunday, we don't know for sure which
	 * Sunday this is - the first or the last day of the period.
	 * By default, we will assume that this is the first Sunday of the
	 * event, but you can add 'ends' to the command like so:
	 * <indent><syntax>arbiter set bs ends</syntax></indent>
	 * This will set that today is the last day of the PvP week.
	 * If you want to say that there's currently no arbiter week, but the
	 * upcoming week will be DIO, use
	 * <indent><syntax>arbiter set dio next</syntax></indent>
	 */
	#[NCA\HandlesCommand('arbiter change')]
	public function arbiterSetCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('set')] string $action,
		#[NCA\Parameter\StrChoice('ai', 'bs', 'dio')] string $setWeek,
		#[NCA\Parameter\StrChoice('ends', 'next')] ?string $ends
	): void {
		$setWeek = strtolower($setWeek);
		$validTypes = [static::AI, static::BS, static::DIO];
		$pos = array_search($setWeek, $validTypes, true);
		if ($pos === false) {
			return;
		}
		$day = (new DateTime('now', new DateTimeZone('UTC')))->format('N');
		$startsSunday = isset($ends) && strtolower($ends) === 'next';
		if ($startsSunday) {
			$start = strtotime('sunday');
			$end = strtotime('sunday + 8 days');
		} else {
			$startsToday = ($day === '7') && !isset($ends);
			$start = strtotime($startsToday ? 'today' : 'last sunday');
			$end = strtotime($startsToday ? 'monday + 7 days' : 'next monday');
		}
		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(ICCArbiter::getTable())->truncate();
			for ($i = 0; $i < 3; $i++) {
				$arbStart = (new DateTime())->setTimestamp($start);
				$arbEnd = (new DateTime())->setTimestamp($end);
				$days = 14 * $i;
				$arbStart->add(new DateInterval("P{$days}D"));
				$arbEnd->add(new DateInterval("P{$days}D"));

				$arb = new ICCArbiter(
					type: $validTypes[($pos + $i) % 3],
					start: $arbStart,
					end: $arbEnd,
				);
				$this->db->insert($arb);
			}
		} catch (Exception $e) {
			$this->db->rollback();
			$context->reply(B::formatError(
				'Error saving the new dates into the database: {error}',
				error: $e->getMessage(),
			));
			return;
		}
		$this->db->commit();
		if ($startsSunday) {
			$context->reply(B::formatSuccess(
				'New times saved. It will be <strong>{week}</strong> on Sunday.',
				week: strtoupper($setWeek),
			));
			return;
		}
		$context->reply(B::formatSuccess(
			"New times saved. It's currently <strong>{week}</strong> week.",
			week: strtoupper($setWeek),
		));
	}

	/** Check what's the current mission from Arbiter Vincenzo Palmiero */
	#[NCA\HandlesCommand('arbiter')]
	#[NCA\Help\Example('arbiter june 6th 2025')]
	#[NCA\Help\Example('arbiter next week')]
	#[NCA\Help\Example('arbiter saturday')]
	public function arbiterCommand(CmdContext $context, ?string $timeGiven): void {
		$time = time();
		if (isset($timeGiven)) {
			try {
				$time = strtotime($timeGiven);
			} catch (DatetimeException) {
				$context->reply(B::formatError(
					'Unable to parse <kbd>{time}</kbd> into a date.',
					time: $timeGiven,
				));
				return;
			}
		}

		$upcomingEvents = [
			$this->getNextBS($time),
			$this->getNextAI($time),
			$this->getNextDio($time),
		];

		// Sort them by start date, to the next one coming up or currently on is the first
		usort(
			$upcomingEvents,
			static function (ArbiterEvent $e1, ArbiterEvent $e2): int {
				return $e1->start <=> $e2->start;
			}
		);

		/** @psalm-var non-empty-list<ArbiterEvent> $upcomingEvents */
		$window = B::window('Upcoming arbiter events');
		$isCurrent = $upcomingEvents[0]->isActiveOn($time);
		$date = (new DateTimeImmutable("@{$time}"))->format('d-M-Y');
		if ($isCurrent) {
			$currentEvent = array_shift($upcomingEvents);
			$currently = B::format(
				'<strong>{event}</strong> for <strong>{time}</strong>',
				event: $currentEvent->longName,
				time: $this->niceTimeWithoutSecs($currentEvent->end - $time),
			);
			$window->add(B::text('Currently: ', $currently));

			/** @var list<string|InlineContent> */
			$msg = [];
			if (isset($timeGiven)) {
				$msg []= B::format("On {date}, it's <strong>{event}</strong>.", date: $date, event: $currentEvent->longName);
			} else {
				$msg []= "It's currently ";
				$msg []= $currently;
				$msg []= '.';
			}
			$currentEvent->start += static::CYCLE_LENGTH;
			$currentEvent->end += static::CYCLE_LENGTH;
			$upcomingEvents []= $currentEvent;
		} else {
			$window->add(B::text('Currently: ', B::strong('-')));

			/** @var list<string|InlineContent> */
			$msg = [];
			if (isset($timeGiven)) {
				$msg []= B::format('On {date}, the arbiter is not here.', date: $date);
			} else {
				$msg []= B::format('The arbiter is currently not here.');
			}
		}
		foreach ($upcomingEvents as $event) {
			$window->add(B::text(
				B::datetime($event->start),
				': ',
				B::strong($event->longName),
			));
		}
		$window->add(B::footer(
			'All arbiter weeks last for 8 days (Sunday 00:00 to Sunday 23:59)'
		));

		$msg []= ' ';
		if ($isCurrent) {
			$msg []= $window->link('Upcoming arbiter events');
		} else {
			$msg []= $window->link('Next arbiter event');
			$msg []= ' is ';
			$msg []= $upcomingEvents[0]->longName;
			$msg []= ' in ';
			$msg []= $this->niceTimeWithoutSecs($upcomingEvents[0]->start - $time);
			$msg []= '.';
		}
		$context->reply(B::document(...$msg));
	}

	#[
		NCA\NewsTile(
			name: 'arbiter',
			description: 'Shows the current ICC arbiter week - if any',
			example: '<section title="Arbiter">'.
				"It's currently <strong>DIO week</strong>.".
				'</section>'
		)
	]
	public function arbiterNewsTile(string $sender): ?Content {
		/** @var list<ArbiterEvent> */
		$upcomingEvents = [
			$this->getNextBS(),
			$this->getNextAI(),
			$this->getNextDio(),
		];

		// Sort them by start date, to the next one coming up or currently on is the first
		usort(
			$upcomingEvents,
			static function (ArbiterEvent $e1, ArbiterEvent $e2): int {
				return $e1->start <=> $e2->start;
			}
		);

		/** @psalm-var non-empty-list<ArbiterEvent> $upcomingEvents */
		if (!$upcomingEvents[0]->isActiveOn(time())) {
			return null;
		}
		$currentEvent = array_shift($upcomingEvents);
		return B::section('Arbiter', B::text(
			"It's currently ",
			B::strong($currentEvent->longName),
			'.',
		));
	}

	#[
		NCA\NewsTile(
			name: 'arbiter-force',
			description: 'Shows the current ICC arbiter week or what the next one will be',
			example: '<section title="Arbiter">'.
				"The arbiter is currently not here.\n".
				'DIO week starts in <strong>3 days 17 hrs 4 mins</strong>.'.
				'</section>'
		)
	]
	public function arbiterNewsForceTile(string $sender): Content {
		/** @var list<ArbiterEvent> */
		$upcomingEvents = [
			$this->getNextBS(),
			$this->getNextAI(),
			$this->getNextDio(),
		];

		// Sort them by start date, to the next one coming up or currently on is the first
		usort(
			$upcomingEvents,
			static function (ArbiterEvent $e1, ArbiterEvent $e2): int {
				return $e1->start <=> $e2->start;
			}
		);

		/** @psalm-var non-empty-list<ArbiterEvent> $upcomingEvents */
		if (!$upcomingEvents[0]->isActiveOn(time())) {
			$nextEvent = array_shift($upcomingEvents);
			return B::section('Arbiter', B::text(
				'The arbiter is currently not here.',
				B::br(),
				B::strong($nextEvent->longName),
				' starts in ',
				B::strong($this->niceTimeWithoutSecs($nextEvent->start - time())),
				'.',
			));
		}
		$currentEvent = array_shift($upcomingEvents);
		return B::section('Arbiter', B::text(
			"It's currently ",
			B::strong($currentEvent->longName),
			'.',
		));
	}
}
