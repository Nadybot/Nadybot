<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\PLAYER_LOOKUP\Directory\LostEden;

use EventSauce\ObjectHydrator\PropertyCasters\CastListToType;

/** The list of all organizations in Lost Eden's directory API */
class OrgList {
	/**
	 * @param Org[] $organizations Without their members, the API's list has only id, name, and faction
	 *
	 * @psalm-param list<Org> $organizations
	 */
	public function __construct(
		#[CastListToType(Org::class)] public array $organizations,
	) {
	}
}
