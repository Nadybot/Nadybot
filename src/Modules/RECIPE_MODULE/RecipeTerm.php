<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\DBTable;

/**
 * A name a word search finds a recipe by that is in no other table:
 * the name of one of its world objects or NPCs
 */
#[Table(name: 'recipe_terms', shared: Shared::Yes)]
class RecipeTerm extends DBTable {
	/** @param string $term The name as it is in the recipe */
	public function __construct(
		#[PK] public int $recipe_id,
		#[PK] public string $term,
	) {
	}
}
