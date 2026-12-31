<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\DBTable;

/**
 * Which recipe has which item: one row per item of the recipe and role
 *
 * The family of an item is not in here: a search looks it up in the item database.
 */
#[Table(name: 'recipe_items', shared: Shared::Yes)]
class RecipeItemIndex extends DBTable {
	/**
	 * @param int $item_id The item's lowId in the recipe, the lowid of its row in aodb
	 * @param int $min_ql  The lowest QL of the item in the recipe: its ql or minQl
	 * @param int $max_ql  The highest QL of the item in the recipe: its ql or maxQl
	 */
	public function __construct(
		#[PK] public int $recipe_id,
		#[PK] public int $item_id,
		#[PK] public RecipeItemRole $role,
		public int $min_ql,
		public int $max_ql,
	) {
	}
}
