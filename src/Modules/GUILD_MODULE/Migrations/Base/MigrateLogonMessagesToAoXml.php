<?php declare(strict_types=1);

namespace Nadybot\Modules\GUILD_MODULE\Migrations\Base;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\DBSchema\Preferences;
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\SchemaMigration;
use Psr\Log\LoggerInterface;

/** The logon and logoff messages of players are stored as AoXML instead of what the game client sent */
#[NCA\Migration(order: 2026_12_30_13_00_00)]
class MigrateLogonMessagesToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		foreach (['logon-msg', 'logoff-msg'] as $name) {
			StoredText::migrateColumn(
				$db,
				Preferences::getTable(),
				'value',
				['name' => $name],
				StoredText::fromAomlWithTags(...)
			);
		}
	}
}
