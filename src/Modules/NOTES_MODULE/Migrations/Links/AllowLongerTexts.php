<?php declare(strict_types=1);

namespace Nadybot\Modules\NOTES_MODULE\Migrations\Links;

use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\{Attributes as NCA, DB, Types\SchemaMigration};
use Nadybot\Modules\NOTES_MODULE\Link;
use Psr\Log\LoggerInterface;

/** The texts become AoXML with the next migrations, which is longer than BBML */
#[NCA\Migration(order: 2026_12_08_11_00_00, shared: true)]
class AllowLongerTexts implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$db->schema()->table(Link::getTable(), static function (Blueprint $table): void {
			$table->text('comments')->change();
		});
	}
}
