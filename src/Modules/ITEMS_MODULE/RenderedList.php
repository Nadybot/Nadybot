<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE;

use AO\Markup\Content;

class RenderedList {
	public function __construct(
		public int $numItems,
		public Content $content,
	) {
	}
}
