<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE;

use AO\Markup\{Build as B, InlineContent};

/** The status of a relay = error, warning, or ready */
class RelayStatus {
	public function __construct(
		public RelayStatusType $type=RelayStatusType::ERROR,
		public string $text='Unknown',
	) {
	}

	/** The text in the color of its type */
	public function styled(): InlineContent {
		return B::style($this->type->getColor(), $this->text);
	}
}
