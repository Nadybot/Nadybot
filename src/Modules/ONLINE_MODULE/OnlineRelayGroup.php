<?php declare(strict_types=1);

namespace Nadybot\Modules\ONLINE_MODULE;

use AO\Markup\Node\Image;

/**
 * One group of the relay online list: the characters to group under one header
 */
class OnlineRelayGroup {
	/**
	 * @param ?Image             $icon  The profession icon to show in front of the label, if any
	 * @param string             $label The label of this group
	 * @param list<OnlinePlayer> $chars The characters in this group
	 */
	public function __construct(
		public ?Image $icon=null,
		public string $label='',
		public array $chars=[],
	) {
	}
}
