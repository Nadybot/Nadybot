<?php declare(strict_types=1);

namespace Nadybot\Modules\TIMERS_MODULE;

use AO\Markup\{Build as B, Content};
use DateTimeInterface;
use Safe\DateTimeImmutable;

/**
 * An object representing a running stopwatch
 *
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
class Stopwatch {
	public DateTimeInterface $start;

	/** @var list<StopwatchLap> */
	public array $laps = [];

	public ?DateTimeInterface $end = null;

	public function __construct(
		?DateTimeInterface $start=null,
	) {
		$this->start = $start ?? new DateTimeImmutable();
	}

	/** The start, the laps and the time elapsed since the last one */
	public function render(): Content {
		$times = B::dl()->addField('Start', $this->start->format('Y-M-d H:i:s T'));
		$last = $this->start;
		foreach ($this->laps as $lap) {
			$times->addField('Lap', B::text('+' . $lap->time->diff($last)->format('%I:%S'), isset($lap->name) ? " ({$lap->name})" : null));
			$last = $lap->time;
		}
		if (isset($this->end)) {
			$times->addField('End', '+' . $this->end->diff($last)->format('%I:%S'));
		} else {
			$times->addField('Now', '+' . (new DateTimeImmutable())->diff($last)->format('%I:%S'));
		}
		return $times;
	}
}
