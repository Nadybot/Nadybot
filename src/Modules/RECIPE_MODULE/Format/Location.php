<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Nadybot\Core\Types\Playfield;

/** A place on a playfield, optionally with its coordinates */
final class Location {
	/**
	 * @param ?int $x Set together with $y
	 * @param ?int $y Set together with $x
	 */
	public function __construct(
		public readonly Playfield $playfield,
		public readonly ?int $x=null,
		public readonly ?int $y=null,
	) {
	}
}
