<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE;

use function Safe\json_encode;

use AO\Markup\{Build as B, Content};
use DateTimeInterface;
use Nadybot\Core\Util;
use Nadybot\Modules\PVP_MODULE\FeedMessage\{SiteUpdate, TowerAttack};

use Safe\DateTimeImmutable;

class GasInfo {
	private int $time;

	public function __construct(
		private SiteUpdate $site,
		private ?TowerAttack $lastAttack,
		?int $time=null,
	) {
		$this->time = $time ?? time();
	}

	public function currentGas(): ?Gas {
		if (isset($this->site->gas)) {
			return new Gas($this->site->gas);
		}
		return null;
	}

	public function gasAt(int $time): ?Gas {
		$ownHotEnd = $this->getPenaltyEnd();
		if (isset($ownHotEnd) && $ownHotEnd > $time) {
			return $this->currentGas();
		}
		return $this->regularGas($time);
	}

	/** Get the gas the site would have at $time if no attacks were made */
	public function regularGas(?int $time=null): ?Gas {
		$timing = $this->gasTiming();
		if (!isset($timing)) {
			return null;
		}
		$time ??= $this->time;
		$offset = $time % 86_400;
		$bestGas = null;
		$latestGas = null;
		foreach ($timing as $ts => $gas) {
			if (!isset($latestGas) || $latestGas < $ts) {
				$latestGas = $ts;
			}
			if ($ts > $offset) {
				continue;
			}
			if (!isset($bestGas) || $bestGas < $ts) {
				$bestGas = $ts;
			}
		}

		/** @var int $latestGas */
		$bestGas ??= $latestGas;
		assert(isset($timing[$bestGas]));
		return new Gas($timing[$bestGas]);
	}

	/**
	 * Get the timestamp when a currently hot site goes cold
	 *
	 * @return ?int null if the site is currently cold, otherwise a timestamp
	 */
	public function goesCold(?int $time=null): ?int {
		$gas = isset($time) ? $this->gasAt($time) : $this->site->gas;
		// If the site is unplanted, or currently cold, it's cold by definition
		if (!isset($gas) || $gas === 75) {
			return null;
		}

		// Determine the time when the penalty from the attack ended, or null if
		// there is/was no penalty
		$penaltyEnd = $this->getPenaltyEnd();

		if (isset($penaltyEnd) && $this->time > $penaltyEnd) {
			// If there is a penalty in the past, the site goes cold
			// when it goes 75% the next time
			$countTime = $this->time;
		} elseif (isset($penaltyEnd)) {
			// If there is a penalty in the future, the site goes cold
			// when it goes to 75% counting from the end of the penalty
			$countTime = $penaltyEnd;
		} else {
			// If there is no penalty: the site goes cold
			// when it goes 75% the next time
			$countTime = null;
		}
		$goesCold = $this->nextClosing($countTime);
		// If $goesCold is null, then there was no penalty and the site
		// is supposed to be at 75% still

		// If the site went hot before it should, try to determine the total time
		// until it's cold again, by checking how long until it should actually go
		// to 25% and if that's no more than 60s in the future, add it to the 6h
		// of the 25% + 5% phase.
		if ($penaltyEnd === null && $goesCold === null) {
			$next25 = $this->next25($time);
			if (isset($next25) && ($next25 > $this->time) && ($next25 - $this->time <= 60)) {
				return 3_600*6 + $next25;
			}
		}
		return $goesCold;
	}

	/**
	 * Get the timestamp when a currently cold site goes hot
	 *
	 * @return ?int null if the site is currently hot, otherwise a timestamp
	 */
	public function goesHot(?int $time=null): ?int {
		$gas = isset($time) ? $this->gasAt($time) : $this->site->gas;
		// If the site is unplanted, or currently cold, it's cold by definition
		if (!isset($gas) || $gas !== 75) {
			return null;
		}
		return $this->next25($time);
	}

	/** Check if this site is only hot because of an attack */
	public function inPenalty(): bool {
		if (!isset($this->site->gas) || $this->site->gas === 75) {
			return false;
		}
		$penaltyEnd = $this->getPenaltyEnd();
		if (!isset($penaltyEnd)) {
			return false;
		}
		if ($penaltyEnd >= $this->time) {
			return true;
		}
		return $this->regularGas()?->gas  === 75;
	}

	/** Get some debug information about the current gas info. Internal */
	public function dump(): Content {
		$niceDateTime = static function (?DateTimeInterface $time): string {
			if (!isset($time)) {
				return '-';
			}
			return $time->format('d-M-Y H:i:s (U)');
		};
		$niceTime = static function (?int $time): string {
			if (!isset($time)) {
				return '-';
			}
			return (new DateTimeImmutable('now', new \DateTimeZone('UTC')))
				->setTimestamp($time)
				->format('d-M-Y H:i:s').
				" ({$time})";
		};
		$niceOffset = static function (?int $time): string {
			if (!isset($time)) {
				return '-';
			}
			return (new DateTimeImmutable('now', new \DateTimeZone('UTC')))
				->setTimestamp($time)
				->format('H:i:s');
		};
		$relative = fn (?int $time): string => $niceTime($time) . ' - '.
			Util::unixtimeToReadable(($time ?? 0) - $this->time, true);

		$closingOffset = $this->closingOffset();
		assert(isset($closingOffset), 'Cannot dump information on unplanted sites');
		$fields = B::dl()
			->addField('Time', $niceTime($this->time))
			->addField('Planted', $niceDateTime($this->site->plant_time))
			->addField('75%', $niceOffset($closingOffset))
			->addField('25%', $niceOffset($closingOffset + 18*3_600))
			->addField('5%', $niceOffset($closingOffset + 23*3_600))
			->addField('Current gas', $this->currentGas()?->styled() ?? '-')
			->addField('Last attack', $niceTime($this->lastAttack?->timestamp));
		if (isset($this->lastAttack->penalizing_ended)) {
			$fields->addField('Penalizing', $niceTime($this->lastAttack->penalizing_ended));
		}
		$fields->addField('In penalty', json_encode($this->inPenalty()));
		if ($this->site->gas === 75) {
			$fields->addField('Going hot', $relative($this->goesHot()));
		} elseif (isset($this->site->gas)) {
			$fields->addField('Going cold', $relative($this->goesCold()));
		}
		$fields->addField('Penalty end', $niceTime($this->getPenaltyEnd()));
		return B::section("{$this->site->playfield->short()} {$this->site->site_id}", $fields);
	}

	/** Timestamp after $time at which the site will be cold */
	private function nextClosing(?int $time=null): ?int {
		$closingOffset = $this->closingOffset();
		// Unplanted sites don't have a known offset
		if (!isset($closingOffset)) {
			return null;
		}
		$regGas = $this->regularGas($time);
		// If at the given timestamp, the regular gas will be 75%, then
		// the site will close at $time
		if ($regGas?->gas === 75) {
			return $time;
		}
		// If not, get the next timestamp after $time when it will we
		return $this->nextCycle($closingOffset, $time);
	}

	private function next25(?int $time=null): ?int {
		$closingOffset = $this->closingOffset();
		if (!isset($closingOffset)) {
			return null;
		}
		$regGas = $this->regularGas($time);
		if ($regGas?->gas === 25) {
			return $time;
		}
		$closingOffset += 18 * 3_600;
		return $this->nextCycle($closingOffset % 86_400, $time);
	}

	private function nextCycle(int $offset, ?int $time=null): int {
		$time ??= $this->time;
		$nextCycle = $time - ($time % 86_400) + $offset;
		while ($time > $nextCycle) {
			$nextCycle += 86_400;
		}
		return $nextCycle;
	}

	/** Get the offset for when the site goes to 75% */
	private function closingOffset(): ?int {
		if (!isset($this->site->plant_time)) {
			return null;
		}
		$plantOffset = $this->site->plant_time->getTimestamp() % 86_400;
		if ($this->site->timing === Timing::EU) {
			return (20 * 3_600 + $plantOffset % 3_600) % 86_400;
		} elseif ($this->site->timing === Timing::US) {
			return (4 * 3_600 + $plantOffset % 3_600) % 86_400;
		}
		return $plantOffset;
	}

	/**
	 * Get an array timestamp offset => gas
	 *
	 * @return ?array<int,int>
	 *
	 * @psalm-return ?non-empty-array<int,int>
	 */
	private function gasTiming(): ?array {
		$timeClosing = $this->closingOffset();
		if (!isset($timeClosing)) {
			return null;
		}
		$time25 = ($timeClosing + 18 * 3_600) % 86_400;
		$time5 = ($timeClosing + 23 * 3_600) % 86_400;
		return [$timeClosing => 75, $time25 => 25, $time5 => 5];
	}

	private function getPenaltyEnd(): ?int {
		if (!isset($this->site->plant_time) || !isset($this->lastAttack)) {
			return null;
		}
		// Sites go cold again only at their offset and they stay hot for
		// at least 1 hour and at most 2 hours
		$siteOffset = $this->site->plant_time->getTimestamp() % 3_600;
		$attackBase = $this->lastAttack->timestamp - $this->lastAttack->timestamp % 3_600;
		$predictedEnd = $attackBase + $siteOffset + 2 * 3_600;
		if ($predictedEnd > $this->lastAttack->timestamp + 2 * 3_600) {
			$predictedEnd -= 3_600;
		}
		// If the attack is already over, we know how long to extend it
		$maxEnd = $this->lastAttack->penalizing_ended ?? $this->time;
		while ($predictedEnd < $maxEnd) {
			$predictedEnd += 3_600;
		}
		return $predictedEnd;
	}
}
