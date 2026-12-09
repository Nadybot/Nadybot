<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** An NPC or mob that an item is used on or given to */
final class NpcRef {
	/**
	 * @param string               $name     The name of the NPC or mob
	 * @param ?int                 $minLevel The lowest level that works, null if any
	 * @param ?int                 $maxLevel The highest level that works, null if any
	 * @param null|string|Location $location Where it is: free text or a playfield
	 * @param ?string              $notes    AoXML
	 */
	public function __construct(
		public readonly string $name,
		public readonly ?int $minLevel=null,
		public readonly ?int $maxLevel=null,
		public readonly null|string|Location $location=null,
		public readonly ?string $notes=null,
	) {
	}
}
