<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** The source or target of one way of a step */
final class ItemUse {
	/**
	 * @param string          $item     Alias of the item in the recipe's items
	 * @param bool            $consumed Whether the item is gone after the combine
	 * @param null|int|QlRule $minQl    The lowest QL that works, absolute or relative to the other item
	 * @param null|int|QlRule $maxQl    The highest QL that works, absolute or relative to the other item
	 * @param bool            $anyQl    Whether any QL of the item works (`"ql": "any"`), so its lowest is enough
	 */
	public function __construct(
		public readonly string $item,
		public readonly bool $consumed,
		public readonly null|int|QlRule $minQl=null,
		public readonly null|int|QlRule $maxQl=null,
		public readonly bool $anyQl=false,
	) {
	}
}
