<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Migrations;

use Closure;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Nadybot\Core\{Attributes as NCA, BotRunner, Config\BotConfig, DB, Filesystem, LegacyLogger, Migration, Registry};
use Nadybot\Core\Config\{Credentials, Database, General, Paths};
use Nadybot\Core\DB\DBType;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use ReflectionClass;

/**
 * Text that old versions stored must still say the same after all migrations
 *
 * This builds the tables like an old bot had them, fills them, and lets a new
 * bot migrate them. It uses SQLite, unless NADYBOT_TEST_DB is set to another
 * type (mysql or postgresql). Then it needs a database on 127.0.0.1 whose
 * name, user and password are "nadybot_test". ALL ITS TABLES ARE DROPPED.
 */
final class StoredTextMigrationsTest extends TestCase {
	use CreatesMarkup;

	/** The first migrations that convert text are newer than this */
	private const float OLD = 2026_12_01_00_00_00;

	/** Text with markup, by what it must be as AoXML */
	private const array MARKUP = [
		'<strong>R&amp;D</strong> rocks' => '<highlight>R&amp;D<end> rocks',
		// Some databases think that these are the same
		'<red>Raid</red> bar' => '<red>Raid<end> bar',
		'<red>raid</red> bar' => '<red>raid<end> bar',
		'<red>Raid</red> bär' => '<red>Raid<end> bär',
		'I &lt;3 it' => 'I <3 it',
		"two\nlines &amp; 😀" => "two\nlines & 😀",
		'<item id="1/2" ql="3">Item</item>' => '<a href="itemref://1/2/3">Item</a>',
		// These need no conversion
		'<item id="4/5" ql="6">R&amp;D</item>' => '<item id="4/5" ql="6">R&amp;D</item>',
		'50% off, it\'s "plain"' => '50% off, it\'s "plain"',
	];

	/** Escaped text, by what it must be as readable text */
	private const array ESCAPED = [
		'R&D <3' => 'R&amp;D &lt;3',
		'r&d <3' => 'r&amp;d &lt;3',
		'bar & co' => 'bar &amp; co',
		'bär & co' => 'bär &amp; co',
		// The result of the first one is the second one
		'&lt;' => '&amp;lt;',
		'<' => '&lt;',
		"it's" => "it's",
	];

	/** The SQLite database of an old bot, because creating it takes most of the time */
	private static ?string $oldDatabase = null;

	private string $dir;

	private DB $db;

	private int $number = 1_000;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/nadybot-' . bin2hex(random_bytes(8));
		mkdir($this->dir, 0o700);
		new BotRunner([]);
		foreach (['Core/QueryBuilder', 'Core/Registry'] as $channel) {
			LegacyLogger::$loggers[$channel] ??= new Logger($channel, [new NullHandler()]);
		}
		$file = $this->dir . '/test.db';
		if (isset(self::$oldDatabase)) {
			file_put_contents($file, self::$oldDatabase);
			$this->connect();
			return;
		}
		$this->connect();
		$this->migrate(static fn (float $order): bool => $order < self::OLD);
		if ($this->db->getType() === DBType::SQLite) {
			(new \PDO("sqlite:{$file}"))->exec("VACUUM INTO '{$this->dir}/old.db'");
			self::$oldDatabase = (string)file_get_contents($this->dir . '/old.db');
		}
	}

	public static function tearDownAfterClass(): void {
		self::$oldDatabase = null;
	}

	protected function tearDown(): void {
		if ($this->db->getType() !== DBType::SQLite) {
			$this->db->schema()->dropAllTables();
		}
		unset($this->db);
		array_map(unlink(...), glob($this->dir . '/*') ?: []);
		rmdir($this->dir);
	}

	/** @return iterable<string,array{0:string,1:string,2?:array<string,string>}> A table, a column, and values of other columns */
	public static function markup(): iterable {
		yield 'bans' => ['banlist_<myname>', 'reason'];
		yield 'banned orgs' => ['banned_orgs_<myname>', 'reason'];
		yield 'quotes' => ['quote', 'msg'];
		yield 'notes' => ['notes', 'note'];
		yield 'org notes' => ['org_notes', 'note'];
		yield 'links' => ['links', 'comments'];
		yield 'raids' => ['raid_<myname>', 'description'];
		yield 'raid logs' => ['raid_log_<myname>', 'description'];
		yield 'auctions' => ['auction_<myname>', 'item'];
		yield 'raid points' => ['raid_points_log_<myname>', 'reason'];
		yield 'raid rewards' => ['raid_reward_<myname>', 'reason'];
		yield 'raid blocks' => ['raid_block_<myname>', 'reason'];
		yield 'names of events' => ['events', 'event_name'];
		yield 'events' => ['events', 'event_desc'];
		yield 'news' => ['news', 'news'];
		yield 'fun' => ['fun', 'content', ['type' => 'greeting-custom']];
		yield 'wishes' => ['wishlist', 'item'];
		yield 'polls' => ['polls_<myname>', 'question'];
		yield 'votes' => ['votes_<myname>', 'answer'];
		yield 'comments' => ['comments_<myname>', 'comment'];
		yield 'loot' => ['loot_history_<myname>', 'display'];
		yield 'comments of loot' => ['loot_history_<myname>', 'comment'];
	}

	/** @param array<string,string> $values */
	#[Test]
	#[DataProvider('markup')]
	public function markupBecomesAoXml(string $table, string $column, array $values=[]): void {
		$this->converts($table, $column, self::MARKUP, $values);
	}

	/**
	 * AoXML is longer than BBML, so the longest possible text needs more space
	 *
	 * @param array<string,string> $values
	 */
	#[Test]
	#[DataProvider('markup')]
	public function longTextIsNotCut(string $table, string $column, array $values=[]): void {
		$text = str_pad('', ($this->maxLength($table, $column) ?? 5_000) - 1, 'R&D ') . '!';
		$this->converts($table, $column, [str_replace('&', '&amp;', $text) => $text], $values);
	}

	/** @return iterable<string,array{0:string,1:string,2?:bool}> A table, a column, and if every value is unique */
	public static function escaped(): iterable {
		yield 'nicknames' => ['nickname', 'nick', true];
		yield 'timers' => ['timers_<myname>', 'name'];
		yield 'names of raid rewards' => ['raid_reward_<myname>', 'name'];
		yield 'route formats' => ['route_hop_format_<myname>', 'format'];
		yield 'categories' => ['comment_categories_<myname>', 'name', true];
		yield 'categories of comments' => ['comments_<myname>', 'category'];
	}

	#[Test]
	#[DataProvider('escaped')]
	public function escapedTextBecomesReadable(string $table, string $column, bool $unique=false): void {
		$texts = self::ESCAPED;
		if ($unique) {
			// Databases that think these are the same cannot store both
			unset($texts['r&d <3'], $texts['bär & co']);
		}
		$this->converts($table, $column, $texts);
	}

	#[Test]
	public function linksKeepTheirUrl(): void {
		$this->converts('links', 'website', [
			'https://example.org/?v=AbC&t=1' => 'https://example.org/?v=AbC&amp;t=1',
			'https://example.org/?v=abc&t=1' => 'https://example.org/?v=abc&amp;t=1',
			'https://example.org/' => 'https://example.org/',
		]);
	}

	#[Test]
	public function settingsAreConvertedByTheirName(): void {
		$old = [
			'topic' => '<red>Raid<end>',
			'lock_reason' => '<red>raid<end>',
			'startpage_startmsg' => '<highlight>Hi<end>',
			'some_other_text' => '<red>Raid<end>',
		];
		foreach ($old as $name => $value) {
			$this->insert('settings_<myname>', ['name' => $name, 'value' => $value, 'mode' => 'noedit', 'type' => 'text']);
		}
		$this->migrate(static fn (): bool => true);
		$new = [];
		foreach (array_keys($old) as $name) {
			$new[$name] = $this->db->table('settings_<myname>')->where('name', $name)->value('value');
		}
		$this->assertSame([
			'topic' => '<red>Raid</red>',
			'lock_reason' => '<red>raid</red>',
			'startpage_startmsg' => '<strong>Hi</strong>',
			'some_other_text' => '<red>Raid<end>',
		], $new);
	}

	/**
	 * @param array<string,string> $texts  The stored texts, by what they must be after the migrations
	 * @param array<string,string> $values
	 */
	private function converts(string $table, string $column, array $texts, array $values=[]): void {
		// Some migrations add rows of their own
		$this->db->table($table)->delete();
		foreach ($texts as $text) {
			$this->insert($table, [$column => $text, ...$values]);
		}
		$this->migrate(static fn (): bool => true);
		$stored = $this->db->table($table)->pluckStrings($column)->toArray();
		$expected = array_keys($texts);
		sort($expected);
		sort($stored);
		$this->assertSame($expected, $stored);
	}

	/**
	 * Insert a row, with some value in every other column that needs one
	 *
	 * @param array<string,string> $values
	 */
	private function insert(string $table, array $values): void {
		$row = $values;
		foreach ($this->db->schema()->getColumns($this->db->formatSql($table)) as $column) {
			if (isset($values[$column['name']]) || $column['nullable'] || $column['default'] !== null || $column['auto_increment']) {
				continue;
			}
			$this->number++;
			$row[$column['name']] = match (true) {
				str_contains($column['type_name'], 'bool') => false,
				$column['type_name'] === 'tinyint' => 0,
				str_contains($column['type_name'], 'int') => $this->number,
				$column['name'] === 'id', str_contains($column['type_name'], 'uuid'), $column['type'] === 'char(36)' => Uuid::uuid7()->toString(),
				$column['name'] === 'alerts' => '[]',
				default => "x{$this->number}",
			};
		}
		$this->db->table($table)->insert($row);
	}

	/** How many characters fit into a column, or null if there is no such limit */
	private function maxLength(string $table, string $column): ?int {
		// SQLite does not know the length, so only the other databases test this
		foreach ($this->db->schema()->getColumns($this->db->formatSql($table)) as $info) {
			if ($info['name'] === $column && preg_match('/char.*\((\d+)\)/', $info['type'], $match) === 1) {
				return (int)$match[1];
			}
		}
		return null;
	}

	/** @param Closure(float):bool $filter Which migrations to run, by their order */
	private function migrate(Closure $filter): void {
		$root = dirname(__DIR__, 3) . '/src/';
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
		$migrations = [];

		/** @var \SplFileInfo $file */
		foreach ($files as $file) {
			$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
			if (!str_contains($path, '/Migrations/') || !str_ends_with($path, '.php')) {
				continue;
			}
			$class = 'Nadybot\\' . str_replace('/', '\\', substr($path, 0, -4));
			if (!class_exists($class)) {
				continue;
			}
			$attributes = (new ReflectionClass($class))->getAttributes(NCA\Migration::class);
			if (count($attributes) !== 1) {
				continue;
			}
			$attribute = $attributes[0]->newInstance();
			if (!$filter($attribute->order)) {
				continue;
			}
			$migrations []= new Migration(
				filePath: $file->getPathname(),
				baseName: $attribute->order . '_' . class_basename($class) . ($attribute->shared ? '.shared' : ''),
				className: $class,
				order: $attribute->order,
				module: preg_match('#Modules/([^/]+)/#', $path, $match) === 1 ? $match[1] : 'Core',
				shared: $attribute->shared,
			);
		}
		$this->db->runMigrations(...$migrations);
	}

	private function connect(): void {
		$type = DBType::tryFrom((string)getenv('NADYBOT_TEST_DB')) ?? DBType::SQLite;
		$database = $type === DBType::SQLite
			? new Database(type: $type, name: 'test.db', host: $this->dir, migrationBackups: false)
			: new Database(type: $type, name: 'nadybot_test', host: '127.0.0.1', username: 'nadybot_test', password: 'nadybot_test');
		$config = new BotConfig(
			filePath: $this->dir . '/bot.toml',
			orgId: null,
			database: $database,
			paths: new Paths(cache: $this->dir, html: $this->dir, data: $this->dir, logs: $this->dir, modules: []),
			main: new Credentials(login: 'x', password: 'y', character: 'Nadybot', dimension: 5),
			general: new General(orgName: 'Org', superAdmins: []),
		);
		$this->db = new DB();
		$fs = new Filesystem(\Amp\File\filesystem());
		Registry::setInstance('filesystem', $fs);
		$this->setProperties($this->db, ['config' => $config, 'fs' => $fs, 'logger' => new NullLogger()]);
		Registry::setInstance('db', $this->db);
		Registry::setInstance('botconfig', $config);
		$this->db->connect($database);
		if ($type !== DBType::SQLite) {
			$this->db->schema()->dropAllTables();
		}
	}
}
