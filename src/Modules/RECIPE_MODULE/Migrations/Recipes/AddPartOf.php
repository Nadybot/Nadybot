<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Migrations\Recipes;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Modules\RECIPE_MODULE\Recipe;
use Psr\Log\LoggerInterface;

#[NCA\Migration(order: 2026_12_08_18_00_00, shared: true)]
class AddPartOf implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = Recipe::getTable();
		$db->schema()->table($table, static function (Blueprint $table): void {
			$table->integer('part_of')->nullable()->index();
		});
		// Read every recipe file again, so the new column gets filled
		$db->table($table)->update(['date' => 0]);
	}
}
