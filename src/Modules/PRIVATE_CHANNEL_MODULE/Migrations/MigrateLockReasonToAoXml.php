<?php declare(strict_types=1);

namespace Nadybot\Modules\PRIVATE_CHANNEL_MODULE\Migrations;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\DBSchema\Setting;
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\SchemaMigration;
use Psr\Log\LoggerInterface;

/** The reason of a private channel lock is stored as AoXML instead of what the game client sent */
#[NCA\Migration(order: 2026_12_30_13_00_00)]
class MigrateLockReasonToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, Setting::getTable(), 'value', ['name' => 'lock_reason']);
	}
}
