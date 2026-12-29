<?php declare(strict_types=1);

namespace Nadybot\Modules\NEWS_MODULE\Migrations;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\SchemaMigration;
use Nadybot\Modules\NEWS_MODULE\News;
use Psr\Log\LoggerInterface;

/** News are stored as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_30_13_00_00, shared: true)]
class MigrateNewsToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, News::getTable(), 'news');
	}
}
