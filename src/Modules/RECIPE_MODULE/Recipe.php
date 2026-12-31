<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\DBTable;

/** A recipe of the imported recipe data: what a search and a list of recipes need, and the recipe itself */
#[Table(name: 'recipes', shared: Shared::Yes)]
class Recipe extends DBTable {
	/**
	 * @param bool   $meta       A meta recipe: no steps, it lists other recipes
	 * @param bool   $complete   The recipe leaves nothing open (RecipeCompleteness), always true for a meta recipe
	 * @param ?int   $part_of    The ID of the meta recipe this one belongs to
	 * @param string $definition The recipe as JSON, as it is in the export
	 */
	public function __construct(
		#[PK] public int $id,
		public string $name,
		public string $author,
		public bool $meta,
		public bool $complete,
		public ?int $part_of=null,
		public string $definition='',
	) {
	}
}
