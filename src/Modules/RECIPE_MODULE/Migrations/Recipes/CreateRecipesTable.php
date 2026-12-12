<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Migrations\Recipes;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Modules\RECIPE_MODULE\Recipe;
use Psr\Log\LoggerInterface;

/**
 * (Re-)create the recipes table in its final shape.
 *
 * This one migration replaces the former chain of CreateRecipesTable (2021),
 * CleanBrokenRecipes (2022), AddFormatAndSearch (2026-12-08) and AddPartOf
 * (2026-12-08). The table only ever mirrors the recipe files and is fully
 * re-imported after being dropped, so old entries for the removed migrations
 * in the migrations tables are harmless left-overs.
 */
#[NCA\Migration(order: 2026_12_12_12_00_00, shared: true)]
class CreateRecipesTable implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = Recipe::getTable();
		$db->schema()->dropIfExists($table);
		$db->schema()->create($table, static function (Blueprint $table): void {
			$table->integer('id')->primary();
			$table->string('name', 255);
			$table->string('author', 255);
			$table->text('recipe');
			$table->integer('date');
			$table->string('format', 10)->default('text');
			$table->text('search')->nullable();
			$table->integer('part_of')->nullable()->index();
		});
	}
}
