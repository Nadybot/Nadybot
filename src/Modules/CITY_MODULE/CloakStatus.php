<?php declare(strict_types=1);

namespace Nadybot\Modules\CITY_MODULE;

use AO\Markup\InlineContent;

class CloakStatus {
	public function __construct(
		public int $status,
		public InlineContent $message,
	) {
	}
}
