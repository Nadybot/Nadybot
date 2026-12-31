<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE\Migrations\Items;

use Nadybot\Core\{Attributes as NCA, DB, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Setting;
use Psr\Log\LoggerInterface;

/**
 * The item data of RK4, RK5 and RK6 is on GitHub Pages now
 *
 * The bot stores the default URLs for its dimension, so changing the default
 * alone does not reach it. A URL an admin has set is kept.
 */
#[NCA\Migration(order: 2027_01_01_10_00_00)]
class MoveItemDataToGitHub implements SchemaMigration {
	private const string OLD = 'https://items.aobots.org/';
	private const string NEW = 'https://nadybot.github.io/Items/';

	public function migrate(LoggerInterface $logger, DB $db): void {
		$files = ['item_data_url' => 'items.json', 'item_not_in_game_url' => 'not-in-game.json'];
		foreach ($files as $setting => $file) {
			foreach (['4', '5', '6', '{dimension}'] as $dimension) {
				$db->table(Setting::getTable())
					->where('name', $setting)
					->where('value', self::OLD . "rk{$dimension}-{$file}")
					->update(['value' => self::NEW . "rk{$dimension}-{$file}"]);
			}
		}
	}
}
