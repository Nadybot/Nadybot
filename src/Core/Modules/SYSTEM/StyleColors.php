<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

/** The configured colors (#RRGGBB) of the styles in messages that are named like these properties */
class StyleColors {
	/**
	 * @param string $on      Something that is enabled
	 * @param string $off     Something that is disabled
	 * @param string $neutral The neutral faction
	 * @param string $omni    The faction Omni-Tek
	 * @param string $clan    The faction of the clans
	 * @param string $unknown An unknown faction
	 */
	public function __construct(
		public string $on,
		public string $off,
		public string $neutral,
		public string $omni,
		public string $clan,
		public string $unknown,
	) {
	}
}
