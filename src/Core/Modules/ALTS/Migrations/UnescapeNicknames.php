<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\ALTS\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{CommandText, DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Nickname;
use Psr\Log\LoggerInterface;

/** Nicknames are stored as readable text, not escaped like the game client sends them */
#[NCA\Migration(order: 2026_12_30_20_00_00, shared: true)]
class UnescapeNicknames implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, Nickname::getTable(), 'nick', convert: CommandText::toPlain(...));
	}
}
