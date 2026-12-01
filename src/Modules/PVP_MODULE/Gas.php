<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE;

use AO\Markup\{Build as B, InlineContent};

class Gas {
	public function __construct(public int $gas) {
	}

	public function __toString(): string {
		return (string)$this->gas;
	}

	public function color(): string {
		if ($this->gas === 75) {
			return '<red>';
		}
		return '<green>';
	}

	/** The gas in percent, red if it is 75%, green otherwise */
	public function styled(): InlineContent {
		return ($this->gas === 75) ? B::red("{$this->gas}%") : B::green("{$this->gas}%");
	}

	public function colored(): string {
		return $this->color() . $this->gas . '%<end>';
	}
}
