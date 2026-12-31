<?php declare(strict_types=1);

namespace Nadybot\Modules\LOOT_MODULE\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\SchemaMigration;
use Nadybot\Modules\LOOT_MODULE\LootHistory;
use Psr\Log\LoggerInterface;

/** Items and comments of the loot history are stored as AoXML, older entries were BBML or plain text */
#[NCA\Migration(order: 2026_12_30_13_00_00)]
class MigrateLootHistoryToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = LootHistory::getTable();
		$db->schema()->table($table, static function (Blueprint $table): void {
			$table->text('display')->change();
			$table->text('comment')->change();
		});
		StoredText::migrateColumn($db, $table, 'display');
		StoredText::migrateColumn($db, $table, 'comment');
	}
}
