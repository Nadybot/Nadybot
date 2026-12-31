<?php declare(strict_types=1);

namespace Nadybot\Modules\MOB_MODULE;

use AO\Markup\{Build as B, InlineContent};
use EventSauce\ObjectHydrator\MapFrom;
use Nadybot\Core\Types\Playfield;

class Mob {
	public const string T_PRISONER = 'prisoner';
	public const string T_HAG = 'hag';
	public const string T_DREAD = 'dreadloch';
	public const string T_UNIQUES = 'unique';
	public const string T_LEGCHOPPER = 'legchopper';
	public const string T_RECK = 'reck';
	public const string T_HI = 'hi';

	public const string STATUS_UP = 'up';
	public const string STATUS_DOWN = 'down';
	public const string STATUS_ATTACKED = 'under_attack';
	public const string STATUS_OUT_OF_RANGE = 'out_of_range';
	public const string STATUS_UNKNOWN = 'unknown';

	private const array NAME_MAPPING = [
		self::T_HAG => [
			'omni-zn' => 'Omni Hag 1 - ZN (%s)',
			'omni-or' => 'Omni Hag 2 - OR (%s)',
			'omni-e'  => 'Omni Hag 3 - E (%s)',
			'clan-no' => 'Clan Hag 1 - NO (%s)',
			'clan-ph' => 'Clan Hag 3 - PH (%s)',
			'clan-ex' => 'Clan Hag 2 - EX (%s)',
		],
		self::T_LEGCHOPPER => [
			'clone1' => 'Clone #1 (%s)',
			'clone2' => 'Clone #2 (%s)',
			'clone3' => 'Clone #3 (%s)',
			'clone4' => 'Clone #4 (%s)',
			'clone5' => 'Clone #5 (%s)',
		],
		self::T_DREAD => [
			'moxy' => [
				'Unexplained Alien Tower' => 'Special Agent Moxy (Placeholder)',
			],
			'deko' => [
				'Mysterious Alien Tower' => 'Special Agent Deko (Placeholder)',
			],
		],
	];

	public function __construct(
		public string $name,
		public string $key,
		public string $type,
		#[MapFrom('coordinates.x', '.')] public int $x,
		#[MapFrom('coordinates.y', '.')] public int $y,
		public Playfield $playfield,
		public ?int $instance,
		#[MapFrom('status.status', '.')] public string $status,
		#[MapFrom('status.last_killed', '.')] public ?int $last_killed,
		#[MapFrom('status.hp_percent', '.')] public ?float $hp_percent,
		public ?int $respawn_timer,
		#[MapFrom('status.last_seen', '.')] public ?int $last_seen=null,
	) {
		$this->fixName();
	}

	public function fixName(): void {
		$newMask = self::NAME_MAPPING[$this->type][$this->key] ?? null;
		if (isset($newMask)) {
			if (is_array($newMask)) {
				if (isset($newMask[$this->name])) {
					$this->name = $newMask[$this->name];
				}
			} else {
				$this->name = sprintf($newMask, $this->name);
			}
		}
	}

	/** The status at the time $now, e.g. "UP, 80% HP" */
	public function renderStatus(int $now): InlineContent {
		switch ($this->status) {
			case self::STATUS_UNKNOWN:
				if (!isset($this->last_seen)) {
					return B::unknown('UNKNOWN');
				}
				// Otherwise, the mob is out of range
			case self::STATUS_OUT_OF_RANGE:
				$status = B::yellow('OUT OF RANGE');
				if (!isset($this->last_seen)) {
					return $status;
				}
				return B::format(
					'{status} (last seen {time} ago with {hp}% HP)',
					status: $status,
					time: B::duration($now - $this->last_seen),
					hp: $this->hitPoints(),
				);
			case self::STATUS_DOWN:
				$status = B::off('DEAD');
				if (!isset($this->last_killed)) {
					return $status;
				}
				if (!isset($this->respawn_timer)) {
					return B::format(
						'{status} (killed {time} ago)',
						status: $status,
						time: B::duration($now - $this->last_killed),
					);
				}
				$respawn = $this->last_killed + $this->respawn_timer - $now;
				if ($respawn <= 0) {
					return B::format('{status} (respawns any moment now)', status: $status);
				}
				return B::format('{status} (respawns in {time})', status: $status, time: B::duration($respawn));
			case self::STATUS_UP:
			case self::STATUS_ATTACKED:
				return B::format('<on>UP</on>, {hp}% HP', hp: $this->hitPoints());
			default:
				return B::unknown('UNKNOWN');
		}
	}

	/** The hit points in percent, coloured by how many are left */
	private function hitPoints(): InlineContent {
		$hp = (int)round($this->hp_percent ?? 100);
		return match (true) {
			$hp > 75 => B::strong($hp),
			$hp <= 25 => B::red($hp),
			default => B::yellow($hp),
		};
	}
}
