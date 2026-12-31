<?php declare(strict_types=1);

namespace Nadybot\Modules\COMMENT_MODULE\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{CommandText, DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Setting;
use Psr\Log\LoggerInterface;

/** The names of categories are stored as readable text, not escaped like the game client sends them */
#[NCA\Migration(order: 2026_12_30_20_00_02, shared: true)]
class UnescapeCategories implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		$categories = self::tableName($db, 'table_name_comment_categories', 'comment_categories_<myname>');
		$comments = self::tableName($db, 'table_name_comments', 'comments_<myname>');
		StoredText::migrateColumn($db, $categories, 'name', convert: CommandText::toPlain(...));
		StoredText::migrateColumn($db, $comments, 'category', convert: CommandText::toPlain(...));
	}

	/** The tables can be shared with other bots, their names are settings */
	private static function tableName(DB $db, string $setting, string $default): string {
		return $db->table(Setting::getTable())
			->where('name', $setting)
			->firstObj(Setting::class)
			->value ?? $default;
	}
}
