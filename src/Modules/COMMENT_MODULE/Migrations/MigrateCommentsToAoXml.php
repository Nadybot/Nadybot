<?php declare(strict_types=1);

namespace Nadybot\Modules\COMMENT_MODULE\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Markup\StoredText, QueryBuilder, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Setting;
use Psr\Log\LoggerInterface;

/** Comments about players are stored as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_08_18_00_00)]
class MigrateCommentsToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = $db->table(Setting::getTable())
			->where('name', 'table_name_comments')
			->firstObj(Setting::class)
			->value ?? 'comments_<myname>';
		$comments = $db->table($table)
			->where(static function (QueryBuilder $query): void {
				$query->where('comment', 'like', '%<%')
					->orWhere('comment', 'like', '%>%')
					->orWhere('comment', 'like', '%&%');
			})
			->select('comment')
			->distinct()
			->pluckStrings('comment')
			->toList();
		foreach ($comments as $comment) {
			$converted = StoredText::fromBbml($comment);
			if ($converted !== $comment) {
				$db->table($table)->where('comment', $comment)->update(['comment' => $converted]);
			}
		}
	}
}
