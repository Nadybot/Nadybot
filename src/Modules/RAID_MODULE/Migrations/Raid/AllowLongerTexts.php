<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE\Migrations\Raid;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\{Attributes as NCA, DB, Types\SchemaMigration};
use Nadybot\Modules\RAID_MODULE\{Raid, RaidLog, RaidReward};
use Psr\Log\LoggerInterface;

/** The texts become AoXML with the next migrations, which is longer than BBML */
#[NCA\Migration(order: 2026_12_08_11_00_00)]
class AllowLongerTexts implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$db->schema()->table(Raid::getTable(), static function (Blueprint $table): void {
			$table->text('description')->nullable()->change();
		});
		$db->schema()->table(RaidLog::getTable(), static function (Blueprint $table): void {
			$table->text('description')->nullable()->change();
		});
		$db->schema()->table(RaidReward::getTable(), static function (Blueprint $table): void {
			$table->text('reason')->change();
		});
	}
}
