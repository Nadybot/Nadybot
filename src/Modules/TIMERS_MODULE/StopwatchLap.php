<?php declare(strict_types=1);

namespace Nadybot\Modules\TIMERS_MODULE;

use DateTimeInterface;
use Safe\DateTimeImmutable;

/**
 * An object representing a lap of a stopwatch with Time and optional name
 *
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
class StopwatchLap {
	public DateTimeInterface $time;

	public ?string $name;

	public function __construct(?string $name=null) {
		$this->time = new DateTimeImmutable();
		$this->name = strlen($name??'') ? $name : null;
	}
}
