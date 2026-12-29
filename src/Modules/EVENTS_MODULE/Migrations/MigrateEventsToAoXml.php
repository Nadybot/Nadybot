<?php declare(strict_types=1);

namespace Nadybot\Modules\EVENTS_MODULE\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Modules\EVENTS_MODULE\EventModel;
use Psr\Log\LoggerInterface;

/** Event names and descriptions are stored as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_29_15_00_00, shared: true)]
class MigrateEventsToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, EventModel::getTable(), 'event_name');
		StoredText::migrateColumn($db, EventModel::getTable(), 'event_desc');
	}
}
