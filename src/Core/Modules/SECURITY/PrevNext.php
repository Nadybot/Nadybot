<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SECURITY;

use AO\Markup\InlineContent;

class PrevNext {
	public function __construct(
		public ?InlineContent $prev=null,
		public ?InlineContent $next=null,
	) {
	}
}
