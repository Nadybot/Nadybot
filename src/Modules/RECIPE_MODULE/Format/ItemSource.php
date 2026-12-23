<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** One way to get an item: a shop, an NPC who sells it, a mob that drops it, a quest, a dungeon, a place or something else */
final class ItemSource {
	/**
	 * @param string               $name     The shop, the NPC, the mob, the quest, the dungeon or the place; for other the AoXML text
	 * @param ?int                 $minQl    The lowest QL one gets there, null if unknown; never for location
	 * @param ?int                 $maxQl    The highest QL one gets there, null if unknown; never for location
	 * @param null|string|Location $location Where it is: free text or a playfield; never for other, always for location
	 * @param ?string              $notes    AoXML; never for other
	 */
	public function __construct(
		public readonly SourceType $type,
		public readonly string $name,
		public readonly ?int $minQl=null,
		public readonly ?int $maxQl=null,
		public readonly null|string|Location $location=null,
		public readonly ?string $notes=null,
	) {
	}
}
