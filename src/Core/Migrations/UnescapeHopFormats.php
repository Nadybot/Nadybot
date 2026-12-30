<?php declare(strict_types=1);

namespace Nadybot\Core\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{CommandText, DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Core\DBSchema\RouteHopFormat;
use Psr\Log\LoggerInterface;

/** The display formats of routes are stored as readable text, not escaped like the game client sends them */
#[NCA\Migration(order: 2026_12_30_20_00_04)]
class UnescapeHopFormats implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, RouteHopFormat::getTable(), 'format', convert: CommandText::toPlain(...));
	}
}
