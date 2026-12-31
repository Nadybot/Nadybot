<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Migrations\ArulSaba;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Psr\Log\LoggerInterface;

/** The ingredients of !arulsaba are items of its recipe now, their sources are in item_sources.json */
#[NCA\Migration(order: 2026_12_17_12_00_00, shared: true)]
class DropIngredientTable implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$db->schema()->dropIfExists('ingredient');
	}
}
