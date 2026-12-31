<?php declare(strict_types=1);

namespace Nadybot\Modules\BANK_MODULE\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\SchemaMigration;
use Nadybot\Modules\BANK_MODULE\Wish;
use Psr\Log\LoggerInterface;

/** The items of wishes are stored as AoXML instead of what the game client sent */
#[NCA\Migration(order: 2026_12_30_13_00_00, shared: true)]
class MigrateWishesToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = Wish::getTable();
		$db->schema()->table($table, static function (Blueprint $table): void {
			$table->text('item')->change();
		});
		StoredText::migrateColumn($db, $table, 'item');
	}
}
