<?php declare(strict_types=1);

namespace Nadybot\Core\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\DB\DBType;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Psr\Log\LoggerInterface;

/**
 * Convert all tables that don't use the utf8mb4 charset to utf8mb4
 *
 * Legacy database dumps (Budabot 4, Nadybot 5.0.0) were created without
 * explicitly defining a charset, so the tables ended up with the default
 * charset of the database (latin1 in many installations). As of the AoXML
 * migration, the bot stores glyphs like ✗ as part of template settings
 * in those tables, which cannot be represented in latin1 and fails with
 * "Incorrect string value" errors.
 *
 * The conversion is data-preserving: MySQL converts existing characters
 * to their utf8mb4 equivalents, so no data is lost or mangled. This runs
 * only for MySQL/MariaDB and is a no-op on databases that are already
 * utf8mb4 everywhere.
 *
 * Note for MySQL 5.6 users: converting tables with indexed varchar(255)
 * columns to utf8mb4 can exceed the InnoDB index length limit without
 * `innodb_large_prefix` enabled. MySQL 5.7+ and MariaDB 10.2+ are fine.
 */
#[NCA\Migration(order: 2026_12_06_12_00_00)]
class ConvertLegacyTablesToUtf8Mb4 implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		if ($db->getType() !== DBType::MySQL) {
			return;
		}
		$connection = $db->schema()->getConnection();
		$tables = $db->table('information_schema.TABLES')
			->where('TABLE_SCHEMA', $connection->getDatabaseName())
			->whereNotNull('TABLE_COLLATION')
			->where('TABLE_COLLATION', 'not like', 'utf8mb4%')
			->select('TABLE_NAME')
			->pluckStrings('TABLE_NAME');
		if ($tables->isEmpty()) {
			return;
		}
		$logger->info('Converting {numTables} table(s) to charset utf8mb4 with collation utf8mb4_unicode_ci...', [
			'numTables' => $tables->count(),
		]);
		$grammar = $connection->getSchemaGrammar();
		foreach ($tables as $table) {
			$sql = 'ALTER TABLE ' . $grammar->wrapTable($table).
				' CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
			$connection->statement($sql);
		}
		$logger->info('Converting done');
	}
}
