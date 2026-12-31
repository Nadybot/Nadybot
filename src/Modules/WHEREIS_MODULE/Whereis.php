<?php declare(strict_types=1);

namespace Nadybot\Modules\WHEREIS_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{Attributes as NCA, DBTable};
use Nadybot\Core\Types\Playfield;

#[NCA\DB\Table(name: 'whereis', shared: NCA\DB\Shared::Yes)]
class Whereis extends DBTable {
	/** @param string $answer Where it is, as AoXML */
	public function __construct(
		#[NCA\DB\PK] public int $id,
		public string $name,
		public string $answer,
		public ?string $keywords,
		#[NCA\DB\ColName('playfield_id')] public Playfield $playfield,
		public int $xcoord,
		public int $ycoord,
	) {
	}

	/** Whether the coordinates point to a known place */
	public function hasLocation(): bool {
		return $this->playfield !== Playfield::Unknown && $this->xcoord !== 0 && $this->ycoord !== 0;
	}

	/** A waypoint link, by default named "{x}x{y} {playfield}" */
	public function toWaypoint(?string $name=null): InlineContent {
		if (!isset($name)) {
			$name = "{$this->xcoord}x{$this->ycoord}";
			if ($this->playfield !== Playfield::Unknown) {
				$name .= ' ' . $this->playfield->short();
			}
		}
		return B::waypoint($this->xcoord, $this->ycoord, $this->playfield->value, $name);
	}
}
