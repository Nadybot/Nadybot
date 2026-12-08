<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\DBTable;

#[Table(name: 'recipes', shared: Shared::Yes)]
class Recipe extends DBTable {
	/**
	 * @param string  $recipe  The recipe as it is in its file: text with markup, or JSON
	 * @param int     $date    Last modification of the recipe
	 * @param ?string $search  Lower-case text that a search looks in: the name and the item names
	 * @param ?int    $part_of The ID of the meta recipe this one belongs to
	 */
	public function __construct(
		#[PK] public int $id,
		public string $name,
		public string $author,
		public string $recipe,
		public int $date,
		public RecipeFileFormat $format=RecipeFileFormat::Text,
		public ?string $search=null,
		public ?int $part_of=null,
	) {
	}
}
