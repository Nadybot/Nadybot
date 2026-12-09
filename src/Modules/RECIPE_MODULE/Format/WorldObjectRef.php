<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * Something in the world that an item is used on, but that is no item of the
 * item database, e.g. a planted Control Tower
 */
final class WorldObjectRef {
	/**
	 * @param string               $name     The name of the object
	 * @param ?int                 $minQl    The lowest QL that works, null if any
	 * @param ?int                 $maxQl    The highest QL that works, null if any
	 * @param null|string|Location $location Where it is: free text or a playfield
	 * @param ?string              $notes    AoXML
	 */
	public function __construct(
		public readonly string $name,
		public readonly ?int $minQl=null,
		public readonly ?int $maxQl=null,
		public readonly null|string|Location $location=null,
		public readonly ?string $notes=null,
	) {
	}
}
