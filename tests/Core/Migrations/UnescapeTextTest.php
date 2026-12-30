<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Migrations;

use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Nadybot\Core\{BotRunner, CommandManager, Config\BotConfig, DB, Filesystem, LegacyLogger, Registry, Text, Types\SchemaMigration};
use Nadybot\Core\Config\{Credentials, Database, General, Paths};
use Nadybot\Core\Migrations\{MigrateErrorMessagesToAoXml, ReplaceAoItemsLinks, UnescapeHopFormats, UnescapeTextSettings};
use Nadybot\Core\Modules\ALTS\Migrations\UnescapeNicknames;
use Nadybot\Core\DB\DBType;
use Nadybot\Modules\COMMENT_MODULE\Migrations\UnescapeCategories;
use Nadybot\Modules\RAID_MODULE\Migrations\Points\UnescapeRewardNames;
use Nadybot\Modules\TIMERS_MODULE\Migrations\UnescapeTimerNames;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class UnescapeTextTest extends TestCase {
	use CreatesMarkup;

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/nadybot-' . bin2hex(random_bytes(8));
		mkdir($this->dir, 0o700);
		new BotRunner([]);
		foreach (['Core/QueryBuilder', 'Core/Registry'] as $channel) {
			LegacyLogger::$loggers[$channel] ??= new Logger($channel, [new NullHandler()]);
		}
	}

	protected function tearDown(): void {
		array_map(unlink(...), glob($this->dir . '/*') ?: []);
		rmdir($this->dir);
	}

	/** @return iterable<string,array{SchemaMigration,string,string}> The migration, and a table and column it converts */
	public static function columns(): iterable {
		yield 'nicknames' => [new UnescapeNicknames(), 'nickname', 'nick'];
		yield 'timers' => [new UnescapeTimerNames(), 'timers_nadybot', 'name'];
		yield 'raid rewards' => [new UnescapeRewardNames(), 'raid_reward_nadybot', 'name'];
		yield 'route formats' => [new UnescapeHopFormats(), 'route_hop_format_nadybot', 'format'];
		yield 'categories' => [new UnescapeCategories(), 'comment_categories_nadybot', 'name'];
		yield 'categories of comments' => [new UnescapeCategories(), 'comments_nadybot', 'category'];
	}

	#[Test]
	#[DataProvider('columns')]
	public function makesStoredTextReadable(SchemaMigration $migration, string $table, string $column): void {
		$db = $this->createDb();
		$pdo = $this->openDb();
		foreach ([
			'nickname' => 'nick',
			'timers_nadybot' => 'name',
			'raid_reward_nadybot' => 'name',
			'route_hop_format_nadybot' => 'format',
			'comment_categories_nadybot' => 'name',
			'comments_nadybot' => 'category',
		] as $name => $text) {
			$pdo->exec("CREATE TABLE {$name} ({$text} TEXT)");
		}
		$pdo->exec("INSERT INTO {$table} VALUES ('R&amp;D &lt;3'), ('it''s'), ('a & b')");
		$migration->migrate(new NullLogger(), $db);
		$this->assertSame(
			['R&D <3', "it's", 'a & b'],
			$pdo->query("SELECT {$column} FROM {$table}")->fetchAll(\PDO::FETCH_COLUMN)
		);
	}

	/** The migration skips them by name, so a renamed setting must be renamed there, too */
	#[Test]
	public function knowsTheNamesOfTheErrorMessages(): void {
		$this->assertTrue(property_exists(CommandManager::class, 'noMemberErrorMsg'));
		$this->assertTrue(property_exists(CommandManager::class, 'accessDeniedErrorMsg'));
		$this->assertSame('no_member_error_msg', Text::toSnakeCase('noMemberErrorMsg'));
		$this->assertSame('access_denied_error_msg', Text::toSnakeCase('accessDeniedErrorMsg'));
	}

	#[Test]
	public function keepsSettingsThatAreMarkup(): void {
		$db = $this->createDb();
		$pdo = $this->openDb();
		$pdo->exec("INSERT INTO settings_nadybot (name, mode, type, value) VALUES
			('rank_name_mod', 'edit', 'text', 'R&amp;D'),
			('topic', 'noedit', 'text', 'R&amp;D'),
			('no_member_error_msg', 'edit', 'text', 'R&amp;D'),
			('orgnotes_format', 'edit', 'template', 'R&amp;D')");
		(new UnescapeTextSettings())->migrate(new NullLogger(), $db);
		$this->assertSame(
			['R&D', 'R&amp;D', 'R&amp;D', 'R&amp;D'],
			$pdo->query('SELECT value FROM settings_nadybot')->fetchAll(\PDO::FETCH_COLUMN)
		);
	}

	/** A connection of our own to the file of the database, to look past the DB class */
	private function openDb(): \PDO {
		return new \PDO("sqlite:{$this->dir}/test.db");
	}

	#[Test]
	public function errorMessagesBecomeAoXml(): void {
		$db = $this->createDb();
		$pdo = $this->openDb();
		$pdo->exec("INSERT INTO settings_nadybot (name, mode, type, value) VALUES
			('no_member_error_msg', 'edit', 'text', 'Only <highlight>R&amp;D<end>!'),
			('access_denied_error_msg', 'edit', 'text', 'Error! Access denied.')");
		(new MigrateErrorMessagesToAoXml())->migrate(new NullLogger(), $db);
		$this->assertSame(
			['Only <strong>R&amp;D</strong>!', 'Error! Access denied.'],
			$pdo->query('SELECT value FROM settings_nadybot')->fetchAll(\PDO::FETCH_COLUMN)
		);
	}

	#[Test]
	public function linksToAoItemsGoToAuno(): void {
		$auno = 'https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}';
		$aoGalaxy = 'https://www.aogalaxy.com/_items/item.php?aoid={id}{?ql:&ql={ql}}';
		$db = $this->createDb();
		$pdo = $this->openDb();
		$pdo->exec("INSERT INTO settings_nadybot (name, mode, type, value) VALUES
			('item_website', 'edit', 'template', 'https://aoitems.com/item/{id}{?ql:/{ql}}'),
			('console_item_display', 'edit', 'template', '{$aoGalaxy}'),
			('topic', 'noedit', 'text', 'https://aoitems.com/ is gone')");
		(new ReplaceAoItemsLinks())->migrate(new NullLogger(), $db);
		$this->assertSame(
			[$auno, $aoGalaxy, 'https://aoitems.com/ is gone'],
			$pdo->query('SELECT value FROM settings_nadybot')->fetchAll(\PDO::FETCH_COLUMN)
		);
	}

	private function createDb(): DB {
		$database = new Database(type: DBType::SQLite, name: 'test.db', host: $this->dir);
		$config = new BotConfig(
			filePath: $this->dir . '/bot.toml',
			orgId: null,
			database: $database,
			paths: new Paths(cache: $this->dir, html: $this->dir, data: $this->dir, logs: $this->dir, modules: []),
			main: new Credentials(login: 'x', password: 'y', character: 'Nadybot', dimension: 5),
			general: new General(orgName: 'Org', superAdmins: []),
		);
		$db = new DB();
		$this->setProperties($db, ['config' => $config, 'fs' => new Filesystem(\Amp\File\filesystem()), 'logger' => new NullLogger()]);
		Registry::setInstance('db', $db);
		Registry::setInstance('botconfig', $config);
		$db->connect($database);
		$this->openDb()->exec('CREATE TABLE settings_nadybot (name TEXT, mode TEXT, module TEXT, type TEXT, value TEXT)');
		return $db;
	}
}
