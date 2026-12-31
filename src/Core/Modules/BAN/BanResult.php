<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\BAN;

use AO\Markup\InlineContent;

class BanResult {
	/** @param list<InlineContent> $messages */
	public function __construct(
		public bool $success,
		public array $messages,
	) {
	}
}
