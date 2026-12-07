<?php declare(strict_types=1);

namespace Nadybot\Modules\BANK_MODULE;

use AO\Markup\Content;

class RenderedWishlist {
	/** @param list<Content> $sections One section per character */
	public function __construct(
		public array $sections,
		public int $numItems,
	) {
	}
}
