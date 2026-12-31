<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\BAN\Migrations;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\DBSchema\BanEntry;
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Modules\BAN\BannedOrg;
use Nadybot\Core\Types\SchemaMigration;
use Psr\Log\LoggerInterface;

/** The reasons of bans are stored as AoXML instead of what the game client sent */
#[NCA\Migration(order: 2026_12_30_13_00_00)]
class MigrateBanReasonsToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, BanEntry::getTable(), 'reason');
		StoredText::migrateColumn($db, BannedOrg::getTable(), 'reason');
	}
}
