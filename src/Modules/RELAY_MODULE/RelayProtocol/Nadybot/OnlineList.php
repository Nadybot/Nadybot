<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE\RelayProtocol\Nadybot;

use EventSauce\ObjectHydrator\PropertyCasters\CastListToType;

class OnlineList {
	public string $type = 'online_list';

	/**
	 * @param list<OnlineBlock> $online
	 * @param list<int>         $versions The protocol versions this bot understands, version 1 bots don't send any
	 */
	public function __construct(
		#[CastListToType(OnlineBlock::class)] public array $online=[],
		public array $versions=[1],
	) {
	}
}
