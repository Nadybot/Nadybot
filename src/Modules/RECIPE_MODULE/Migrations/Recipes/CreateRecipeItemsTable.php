<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Migrations\Recipes;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Modules\RECIPE_MODULE\RecipeItemIndex;
use Psr\Log\LoggerInterface;

/**
 * (Re-)create the item index of the recipes. Like the recipes table, it is
 * filled again from the recipe files, which the recipes table makes happen.
 */
#[NCA\Migration(order: 2026_12_15_12_00_01, shared: true)]
class CreateRecipeItemsTable implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = RecipeItemIndex::getTable();
		$db->schema()->dropIfExists($table);
		$db->schema()->create($table, static function (Blueprint $table): void {
			$table->integer('recipe_id');
			$table->integer('item_id')->index();
			$table->string('role', 20);
			$table->integer('min_ql');
			$table->integer('max_ql');
			$table->primary(['recipe_id', 'item_id', 'role']);
		});
	}
}
