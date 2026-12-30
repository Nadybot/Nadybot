<?php declare(strict_types=1);

namespace Nadybot\Core\Migrations;

use Nadybot\Core\{Attributes as NCA, DB, Types\SchemaMigration};
use Psr\Log\LoggerInterface;

/** The replies to characters without access to a command are AoXml templates now */
#[NCA\Migration(order: 2026_12_30_21_00_00)]
class MigrateErrorMessagesToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		ConvertTemplatesToAoXml::convertSetting($logger, $db, 'no_member_error_msg');
		ConvertTemplatesToAoXml::convertSetting($logger, $db, 'access_denied_error_msg');
	}
}
