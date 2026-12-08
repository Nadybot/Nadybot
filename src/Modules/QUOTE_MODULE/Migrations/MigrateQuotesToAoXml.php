<?php declare(strict_types=1);

namespace Nadybot\Modules\QUOTE_MODULE\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Modules\QUOTE_MODULE\Quote;
use Psr\Log\LoggerInterface;

/** Quotes are stored as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_08_22_00_00, shared: true)]
class MigrateQuotesToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, Quote::getTable(), 'msg');
	}
}
