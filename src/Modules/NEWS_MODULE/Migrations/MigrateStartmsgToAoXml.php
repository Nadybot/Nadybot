<?php declare(strict_types=1);

namespace Nadybot\Modules\NEWS_MODULE\Migrations;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\Migrations\ConvertTemplatesToAoXml;
use Nadybot\Core\Types\SchemaMigration;
use Psr\Log\LoggerInterface;

/** The message of the startpage is an AoXml template now */
#[NCA\Migration(order: 2026_12_30_14_00_00)]
class MigrateStartmsgToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		ConvertTemplatesToAoXml::convertSetting($logger, $db, 'startpage_startmsg');
	}
}
