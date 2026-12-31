<?php declare(strict_types=1);

namespace Nadybot\Modules\ONLINE_MODULE;

use AO\Markup\Content;

/**
 * The formatted online list of one channel (or one relay)
 */
class OnlineList {
	/**
	 * @param int           $count      How many characters are in this list
	 * @param int           $countMains How many mains (or pseudo-main groups) does this list represent
	 * @param list<Content> $blocks     The rendered blocks (group sections and paragraphs)
	 * @param list<string>  $mains      The names of the mains (or groups) in this list
	 */
	public function __construct(
		public int $count,
		public int $countMains,
		public array $blocks,
		public array $mains,
	) {
	}
}
