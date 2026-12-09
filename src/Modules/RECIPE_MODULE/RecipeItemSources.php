<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\DBTable;

/** Where to get an item: one entry of item_sources.json */
#[Table(name: 'recipe_item_sources', shared: Shared::Yes)]
class RecipeItemSources extends DBTable {
	/** @param string $sources The entry as JSON, as it is in the file */
	public function __construct(
		#[PK] public int $low_id,
		public int $high_id,
		public string $sources,
	) {
	}
}
