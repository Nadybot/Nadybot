<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** An item one needs for a recipe, and how many */
final class NeededItem {
	/**
	 * @param string $alias    Alias of the item in the recipe's items
	 * @param int    $amount   How many are needed: the number of uses that consume it, 1 if none does
	 * @param bool   $consumed Whether at least one use consumes the item
	 */
	public function __construct(
		public readonly string $alias,
		public readonly ItemRef|WorldObjectRef|NpcRef $item,
		public readonly int $amount,
		public readonly bool $consumed,
	) {
	}
}
