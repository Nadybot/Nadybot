<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\DBTable;

/** Which recipe contains which item: one row for the low and one for the high ID */
#[Table(name: 'recipe_items', shared: Shared::Yes)]
class RecipeItemIndex extends DBTable {
	public function __construct(
		#[PK] public int $recipe_id,
		#[PK] public int $item_id,
		#[PK] public RecipeItemRole $role,
	) {
	}
}
