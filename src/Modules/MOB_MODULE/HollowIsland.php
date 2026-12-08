<?php declare(strict_types=1);

namespace Nadybot\Modules\MOB_MODULE;

use AO\Markup\{Build as B, InlineContent};

/** The mobs of Hollow Island: the sapling, its waves and the weed */
final class HollowIsland {
	/** @param array<string,Mob> $mobs The island's mobs by their key */
	public function __construct(
		private array $mobs,
	) {
	}

	/** The state of the island at the time $now, e.g. "Wave 3 RUNNING" */
	public function renderStatus(int $now): InlineContent {
		$sapling = $this->mobs['sapling'] ?? null;
		$sapKilled = $sapling?->last_killed;
		$nextSapling = null;
		if (isset($sapling, $sapKilled)) {
			$nextSpawn = ($sapKilled + ($sapling->respawn_timer ?? 7 * 3_600)) - $now;
			$nextSapling = ($nextSpawn > 0)
				? B::format('in {time}', time: B::duration($nextSpawn))
				: B::text('any moment now');
		}

		if (isset($sapling) && $sapling->status === Mob::STATUS_UP) {
			return B::format('{name}: <on>UP</on>', name: $sapling->name);
		}
		$weed = $this->mobs['weed'] ?? null;
		if (isset($weed) && in_array($weed->status, [Mob::STATUS_UP, Mob::STATUS_ATTACKED], true)) {
			return B::text('Weed: ', $weed->renderStatus($now));
		}
		for ($i = 10; $i >= 1; $i--) {
			if (($this->mobs["sapling-{$i}"] ?? null)?->status === Mob::STATUS_UP) {
				return B::format('Wave {wave} <yellow>RUNNING</yellow>', wave: $i);
			}
		}
		$state = B::off('COOLDOWN');
		if (isset($nextSapling)) {
			return B::format('{state} (Sapling respawns {next})', state: $state, next: $nextSapling);
		}

		$mob = $this->getMostRecentMobAction();

		if (!isset($mob) || $mob->status === Mob::STATUS_UNKNOWN) {
			return B::unknown('UNKNOWN');
		}

		// We don't know when the sapling de-spawned, so we don't know when
		// a new one will spawn. Let's show the last state we're sure of

		// Weed de-spawned
		if ($mob->status === Mob::STATUS_OUT_OF_RANGE) {
			if (isset($mob->last_seen)) {
				return B::format(
					'{state} (wiped at Weed {time} ago)',
					state: $state,
					time: B::duration($now - $mob->last_seen),
				);
			}
			return $state;
		}
		// Weed killed
		if ($mob->key === 'weed' && isset($mob->last_killed)) {
			return B::format(
				'{state} (Weed killed {time} ago)',
				state: $state,
				time: B::duration($now - $mob->last_killed),
			);
		}
		// Abandoned during a wave
		if (!isset($mob->last_killed)) {
			return $state;
		}
		return B::format(
			'{state} (abandoned{wave} {time} ago)',
			state: $state,
			wave: str_starts_with($mob->key, 'sapling-')
				? ' at wave ' . substr($mob->key, 8) . ','
				: null,
			time: B::duration($now - $mob->last_killed),
		);
	}

	/** The mob that was seen or killed last; the weed if the last wave died with it */
	private function getMostRecentMobAction(): ?Mob {
		$mostRecent = 0;
		$match = null;
		foreach ($this->mobs as $mob) {
			if (isset($mob->last_seen) && $mob->last_seen > $mostRecent) {
				$mostRecent = $mob->last_seen;
				$match = $mob;
			}
			if (isset($mob->last_killed) && $mob->last_killed > $mostRecent) {
				$mostRecent = $mob->last_killed;
				$match = $mob;
			}
		}
		$weed = $this->mobs['weed'] ?? null;
		if (
			$match?->key === 'sapling-10'
			&& isset($weed->last_killed, $match->last_killed)
			&& ($match->last_killed - $weed->last_killed) < 3_600
		) {
			return $weed;
		}
		return $match;
	}
}
