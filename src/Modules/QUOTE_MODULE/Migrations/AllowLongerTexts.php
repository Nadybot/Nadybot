<?php declare(strict_types=1);

namespace Nadybot\Modules\QUOTE_MODULE\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\{Attributes as NCA, DB, Types\SchemaMigration};
use Nadybot\Modules\QUOTE_MODULE\Quote;
use Psr\Log\LoggerInterface;

/** The texts become AoXML with the next migrations, which is longer than BBML */
#[NCA\Migration(order: 2026_12_08_11_00_00, shared: true)]
class AllowLongerTexts implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$db->schema()->table(Quote::getTable(), static function (Blueprint $table): void {
			$table->text('msg')->change();
		});
	}
}
