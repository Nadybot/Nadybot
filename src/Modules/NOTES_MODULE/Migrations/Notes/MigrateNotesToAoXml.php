<?php declare(strict_types=1);

namespace Nadybot\Modules\NOTES_MODULE\Migrations\Notes;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Modules\NOTES_MODULE\Note;
use Psr\Log\LoggerInterface;

/** Notes and reminders are stored as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_08_20_00_00, shared: true)]
class MigrateNotesToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, Note::getTable(), 'note');
	}
}
