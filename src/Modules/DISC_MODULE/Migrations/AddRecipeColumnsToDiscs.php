<?php declare(strict_types=1);

namespace Nadybot\Modules\DISC_MODULE\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Modules\DISC_MODULE\Disc;
use Psr\Log\LoggerInterface;

/** The nano school and the intermediate items of building a nano from its disc */
#[NCA\Migration(order: 2026_12_15_18_00_00, shared: true)]
class AddRecipeColumnsToDiscs implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$db->schema()->table(Disc::getTable(), static function (Blueprint $table): void {
			$table->string('school', 10)->nullable();
			$table->integer('compiled_id')->nullable();
			$table->integer('programmed_id')->nullable();
		});
	}
}
