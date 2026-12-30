<?php declare(strict_types=1);

namespace Nadybot\Modules\NOTES_MODULE\Migrations\Links;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Modules\NOTES_MODULE\{Link, LinksController};
use Psr\Log\LoggerInterface;

/**
 * Link descriptions are stored as AoXML instead of BBML, the URLs as they are
 *
 * The URLs were stored with the entities of the game client, escaped once more.
 */
#[NCA\Migration(order: 2026_12_08_20_00_00, shared: true)]
class MigrateLinksToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, Link::getTable(), 'comments');
		StoredText::migrateColumn(
			$db,
			Link::getTable(),
			'website',
			convert: static fn (string $url): string => LinksController::url(LinksController::url($url))
		);
	}
}
