<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Filigree;

use Nadybot\Core\Safe;
use Nadybot\Modules\RECIPE_MODULE\Format\QlResolver;

/** The rules for making a Filigree Ring set with a Perfectly Cut gem */
final class Filigree {
	/** The highest QL the liquid metals, wires and rings exist in */
	public const int MAX_QL = 250;

	/** Mechanical Engineering × QL of the gem to cut it */
	public const float CUT_ME = 5.0;

	/** Agility × QL of the gem to cut it */
	public const float CUT_AGI = 1.9;

	/** The Wire Drawing Machine needs at least this share of the liquid metal's QL */
	public const float MACHINE_SHARE = 0.3;

	public const int GEM_CUTTER = 151_366;
	public const int RING_TEMPLATE = 151_365;

	/** @var array{int,int} */
	public const array WIRE_MACHINE = [150_916, 150_917];

	/** The gems of the Shadowlands; the others are from Rubi-Ka */
	public const array SHADOWLANDS_GEMS = [
		'Almandine', 'Amber', 'Aquamarine', 'Balas ruby', 'Black opal', 'Chrysoberyl', 'Coral',
		'Demantoid', 'Diamond', 'Emerald', 'Fire opal', 'Jet', 'Pearl', 'Red beryl', 'Ruby Pearl',
		'Sapphire', 'Star Ruby', 'Topaz', 'Water opal', 'White opal',
	];

	/** A skill value: factor × QL, rounded up */
	public static function atLeast(float $factor, int $ql): int {
		return QlResolver::atLeast($factor * $ql);
	}

	/** The lowest QL of the Perfectly Cut gem for a ring of $ringQl */
	public static function gemQl(FiligreeMetal $metal, int $ringQl): int {
		return QlResolver::minQl($metal->gemShare() * $ringQl);
	}

	/**
	 * The highest QL of a ring that a gem of $gemQl can be set into
	 *
	 * The lowest QL of the gem is rounded down, so this is the last ring before
	 * the one that needs a gem of the next QL.
	 */
	public static function maxRingQl(FiligreeMetal $metal, int $gemQl): int {
		return min(self::MAX_QL, (int)ceil(round(($gemQl + 1) / $metal->gemShare(), 6)) - 1);
	}

	/**
	 * The gem an item is about: a Filigree Ring set with it, or the gem, cut or not
	 *
	 * @return array{string,bool} the gem's name, and whether the item is a ring
	 */
	public static function gemOf(string $itemName): array {
		if (count($match = Safe::pregMatch('/^(?:Silver|Gold|Platinum) Filigree Ring set with a (?:Perfectly Cut )?(.+)$/', $itemName)) > 1) {
			return [$match[1], true];
		}
		return [Safe::pregReplace('/^Perfectly Cut /', '', $itemName), false];
	}

	public static function isShadowlands(string $gem): bool {
		return in_array(strtolower($gem), array_map(strtolower(...), self::SHADOWLANDS_GEMS), true);
	}
}
