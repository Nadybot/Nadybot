<?php declare(strict_types=1);

namespace Nadybot\Modules\FUN_MODULE\Migrations;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\Markup\StoredText;
use Nadybot\Core\Types\SchemaMigration;
use Nadybot\Modules\FUN_MODULE\{Fun, GreetController};
use Psr\Log\LoggerInterface;

/** The custom greetings and death messages are stored as AoXML instead of what the game client sent */
#[NCA\Migration(order: 2026_12_30_13_00_00, shared: true)]
class MigrateFunTextsToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		// All other types are loaded from the CSV files
		foreach ([GreetController::TYPE_CUSTOM, 'death-custom'] as $type) {
			StoredText::migrateColumn($db, Fun::getTable(), 'content', ['type' => $type]);
		}
	}
}
