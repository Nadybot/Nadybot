<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE\Migrations\Raid;

use Nadybot\Core\{
	Attributes as NCA,
	DB,
	Markup\StoredText,
	QueryBuilder,
	Types\SchemaMigration,
};
use Nadybot\Modules\RAID_MODULE\{
	DBAuction,
	Raid,
	RaidLog,
	RaidPointsLog,
	RaidReward,
};
use Psr\Log\LoggerInterface;

/** Raid descriptions, auctioned items and points log reasons are stored as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_08_12_00_00)]
class MigrateStoredTextToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$columns = [
			[Raid::getTable(), 'description'],
			[RaidLog::getTable(), 'description'],
			[DBAuction::getTable(), 'item'],
			[RaidPointsLog::getTable(), 'reason'],
			[RaidReward::getTable(), 'reason'],
		];
		foreach ($columns as [$table, $column]) {
			$this->migrateColumn($db, $table, $column);
		}
	}

	/** Convert every distinct value of a column that has markup or entities in it */
	private function migrateColumn(DB $db, string $table, string $column): void {
		$values = $db->table($table)
			->where(static function (QueryBuilder $query) use ($column): void {
				$query->where($column, 'like', '%<%')
					->orWhere($column, 'like', '%>%')
					->orWhere($column, 'like', '%&%');
			})
			->select($column)
			->distinct()
			->pluckStrings($column)
			->toList();
		foreach ($values as $value) {
			$converted = StoredText::fromBbml($value);
			if ($converted === $value) {
				continue;
			}
			$db->table($table)->where($column, $value)->update([$column => $converted]);
		}
	}
}
