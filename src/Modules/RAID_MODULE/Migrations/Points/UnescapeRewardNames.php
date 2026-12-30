<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE\Migrations\Points;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{CommandText, DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Modules\RAID_MODULE\RaidReward;
use Psr\Log\LoggerInterface;

/** The names of raid rewards are stored as readable text, not escaped like the game client sends them */
#[NCA\Migration(order: 2026_12_30_20_00_03)]
class UnescapeRewardNames implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, RaidReward::getTable(), 'name', convert: CommandText::toPlain(...));
	}
}
