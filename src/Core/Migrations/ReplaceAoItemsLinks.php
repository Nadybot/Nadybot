<?php declare(strict_types=1);

namespace Nadybot\Core\Migrations;

use Nadybot\Core\{Attributes as NCA, DB, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Setting;
use Psr\Log\LoggerInterface;

/** Links to items on aoitems.com, which no longer exists, go to auno.org now */
#[NCA\Migration(order: 2026_12_30_22_00_00)]
class ReplaceAoItemsLinks implements SchemaMigration {
	private const string AUNO = 'https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}';

	public function migrate(LoggerInterface $logger, DB $db): void {
		$db->table(Setting::getTable())
			->whereIn('name', ['item_website', 'console_item_display'])
			->where('value', 'like', '%aoitems.com/%')
			->update(['value' => self::AUNO]);
	}
}
