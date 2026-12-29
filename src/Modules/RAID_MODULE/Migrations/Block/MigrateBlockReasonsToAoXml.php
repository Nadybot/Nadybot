<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE\Migrations\Block;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\SchemaMigration;
use Nadybot\Modules\RAID_MODULE\RaidBlock;
use Psr\Log\LoggerInterface;

/** The reasons of raid blocks are stored as AoXML instead of what the game client sent */
#[NCA\Migration(order: 2026_12_30_13_00_00)]
class MigrateBlockReasonsToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, RaidBlock::getTable(), 'reason');
	}
}
