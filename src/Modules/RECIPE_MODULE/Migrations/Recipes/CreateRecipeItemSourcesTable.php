<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Migrations\Recipes;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Modules\RECIPE_MODULE\RecipeItemSources;
use Psr\Log\LoggerInterface;

#[NCA\Migration(order: 2026_12_09_12_00_00, shared: true)]
class CreateRecipeItemSourcesTable implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = RecipeItemSources::getTable();
		$db->schema()->dropIfExists($table);
		$db->schema()->create($table, static function (Blueprint $table): void {
			$table->integer('low_id')->primary();
			$table->integer('high_id');
			$table->text('sources');
		});
	}
}
