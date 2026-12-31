<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * What a step produces, the same for all of its ways
 *
 * Usually an item; a result that is not one defined item (a random implant)
 * is a text instead, and no later step can use it.
 */
final class StepResult {
	/**
	 * @param ?string $item Alias of the item in the recipe's items, null for a text result
	 * @param ?string $text AoXML that describes the result, null for an item
	 */
	public function __construct(
		public readonly ?string $item,
		public readonly ?ResultQl $ql=null,
		public readonly ?string $text=null,
	) {
	}
}
