<?php declare(strict_types=1);

namespace Nadybot\Modules\TIMERS_MODULE\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{CommandText, DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Modules\TIMERS_MODULE\Timer;
use Psr\Log\LoggerInterface;

/** The names of timers are stored as readable text, not escaped like the game client sends them */
#[NCA\Migration(order: 2026_12_30_20_00_01)]
class UnescapeTimerNames implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, Timer::getTable(), 'name', convert: CommandText::toPlain(...));
	}
}
