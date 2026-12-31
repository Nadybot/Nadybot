<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Migrations\Recipes;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Modules\RECIPE_MODULE\Recipe;
use Psr\Log\LoggerInterface;

/**
 * (Re-)create the recipes table with the recipe itself in it.
 *
 * The recipes are imported from an export for the bot's server now, no
 * longer read from files of the bot while they are shown, so the table keeps
 * every recipe. Like before, the table only mirrors the recipe data and is
 * filled again when the bot connects, so it can be dropped here.
 */
#[NCA\Migration(order: 2026_12_22_12_00_00, shared: true)]
class AddRecipeDefinition implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = Recipe::getTable();
		$db->schema()->dropIfExists($table);
		$db->schema()->create($table, static function (Blueprint $table): void {
			$table->integer('id')->primary();
			$table->string('name', 255);
			$table->string('author', 255);
			$table->boolean('meta');
			$table->boolean('complete');
			$table->integer('part_of')->nullable()->index();
			$table->text('definition');
		});
	}
}
