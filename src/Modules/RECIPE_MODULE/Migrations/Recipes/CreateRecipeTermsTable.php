<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Migrations\Recipes;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Modules\RECIPE_MODULE\RecipeTerm;
use Psr\Log\LoggerInterface;

/** Create the names of world objects and NPCs a word search finds a recipe by */
#[NCA\Migration(order: 2026_12_15_12_00_02, shared: true)]
class CreateRecipeTermsTable implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = RecipeTerm::getTable();
		$db->schema()->dropIfExists($table);
		$db->schema()->create($table, static function (Blueprint $table): void {
			$table->integer('recipe_id');
			$table->string('term', 255);
			$table->primary(['recipe_id', 'term']);
		});
	}
}
