<?php declare(strict_types=1);

namespace Nadybot\Modules\ONLINE_MODULE;

use AO\Markup\InlineContent;

/**
 * The inline pieces to show for a player's raid status in the online list
 */
class RaidInfo {
	public function __construct(
		/** Piece to show in front of the player name */
		public ?InlineContent $pre=null,
		/** Piece to show after the player's other org/admin info */
		public ?InlineContent $post=null,
	) {
	}
}
