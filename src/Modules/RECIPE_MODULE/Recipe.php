<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\DBTable;

/** A recipe file in recipes/: what a search and a list of recipes need, without the recipe itself */
#[Table(name: 'recipes', shared: Shared::Yes)]
class Recipe extends DBTable {
	/**
	 * @param int  $date     Last modification of the recipe file
	 * @param bool $meta     A meta recipe: no steps, it lists other recipes
	 * @param bool $complete The recipe leaves nothing open (RecipeCompleteness), always true for a meta recipe
	 * @param ?int $part_of  The ID of the meta recipe this one belongs to
	 */
	public function __construct(
		#[PK] public int $id,
		public string $name,
		public string $author,
		public int $date,
		public bool $meta,
		public bool $complete,
		public ?int $part_of=null,
	) {
	}
}
