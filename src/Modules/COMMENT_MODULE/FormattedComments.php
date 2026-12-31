<?php declare(strict_types=1);

namespace Nadybot\Modules\COMMENT_MODULE;

use AO\Markup\Content;

class FormattedComments {
	/**
	 * @param list<Content> $blocks      One section per character or main, with the comments about them
	 * @param int           $numChars    How many different characters have comments in here?
	 * @param int           $numMains    How many different players have comments in here?
	 * @param int           $numComments How many comments are there in total?
	 */
	public function __construct(
		public array $blocks,
		public int $numChars=0,
		public int $numMains=0,
		public int $numComments=0,
	) {
	}
}
