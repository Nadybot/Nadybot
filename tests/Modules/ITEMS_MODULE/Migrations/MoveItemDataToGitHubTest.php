<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\ITEMS_MODULE\Migrations;

use Illuminate\Database\Schema\Blueprint;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Nadybot\Core\{BotRunner, Config\BotConfig, DB, Filesystem, LegacyLogger, Registry};
use Nadybot\Core\Config\{Credentials, Database, General, Paths};
use Nadybot\Core\DB\DBType;
use Nadybot\Core\DBSchema\Setting;
use Nadybot\Modules\ITEMS_MODULE\Migrations\Items\MoveItemDataToGitHub;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(MoveItemDataToGitHub::class)]
final class MoveItemDataToGitHubTest extends TestCase {
	use CreatesMarkup;

	private string $dir;

	private DB $db;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/nadybot-' . bin2hex(random_bytes(8));
		mkdir($this->dir, 0o700);
		new BotRunner([]);
		foreach (['Core/QueryBuilder', 'Core/Registry'] as $channel) {
			LegacyLogger::$loggers[$channel] ??= new Logger($channel, [new NullHandler()]);
		}
		$database = new Database(type: DBType::SQLite, name: 'test.db', host: $this->dir, migrationBackups: false);
		$config = new BotConfig(
			filePath: $this->dir . '/bot.toml',
			orgId: null,
			database: $database,
			paths: new Paths(cache: $this->dir, html: $this->dir, data: $this->dir, logs: $this->dir, modules: []),
			main: new Credentials(login: 'x', password: 'y', character: 'Nadybot', dimension: 5),
			general: new General(orgName: 'Org', superAdmins: []),
		);
		$fs = new Filesystem(\Amp\File\filesystem());
		$this->db = new DB();
		$this->setProperties($this->db, ['config' => $config, 'fs' => $fs, 'logger' => new NullLogger()]);
		Registry::setInstance('filesystem', $fs);
		Registry::setInstance('db', $this->db);
		Registry::setInstance('botconfig', $config);
		$this->db->connect($database);
		$this->db->schema()->create(Setting::getTable(), static function (Blueprint $table): void {
			$table->string('name')->primary();
			$table->string('value')->nullable();
		});
	}

	protected function tearDown(): void {
		unset($this->db);
		array_map(unlink(...), glob($this->dir . '/*') ?: []);
		rmdir($this->dir);
	}

	/** @return iterable<string,array{string,string,string}> The setting, its value before and after */
	public static function settings(): iterable {
		$old = 'https://items.aobots.org/';
		$new = 'https://nadybot.github.io/Items/';
		foreach (['4', '5', '6', '{dimension}'] as $dimension) {
			yield "items of {$dimension}" => ['item_data_url', "{$old}rk{$dimension}-items.json", "{$new}rk{$dimension}-items.json"];
			yield "not in game of {$dimension}" => ['item_not_in_game_url', "{$old}rk{$dimension}-not-in-game.json", "{$new}rk{$dimension}-not-in-game.json"];
		}
		$kept = [
			'Lost Eden' => ['item_data_url', 'https://rubi-ka.org/api/items/export/lost-eden-items.json'],
			'own URL' => ['item_data_url', 'https://example.org/rk5-items.json'],
			'own file on the old host' => ['item_data_url', "{$old}my-items.json"],
			'turned off' => ['item_not_in_game_url', 'none'],
			'another setting' => ['item_data_source', "{$old}rk5-items.json"],
		];
		foreach ($kept as $name => [$setting, $value]) {
			yield $name => [$setting, $value, $value];
		}
	}

	#[Test]
	#[DataProvider('settings')]
	public function onlyTheOldDefaultsMove(string $setting, string $before, string $after): void {
		$this->db->table(Setting::getTable())->insert(['name' => $setting, 'value' => $before]);
		(new MoveItemDataToGitHub())->migrate(new NullLogger(), $this->db);
		$this->assertSame($after, $this->db->table(Setting::getTable())->where('name', $setting)->value('value'));
	}
}
