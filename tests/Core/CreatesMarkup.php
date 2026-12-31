<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use Nadybot\Core\Config\{BotConfig, Credentials, Database, General, Paths};
use Nadybot\Core\DB\DBType;
use Nadybot\Core\{Markup, SettingManager};
use Nadybot\Core\Modules\COLORS\ColorsController;
use Psr\Log\NullLogger;

/** Builds the Markup service without a running bot */
trait CreatesMarkup {
	/** @param array<string,null|int|string|bool> $values */
	private function createMarkup(array $values=[]): Markup {
		$settingManager = new class ($values) extends SettingManager {
			/** @param array<string,null|int|string|bool> $values */
			public function __construct(private array $values) {
			}

			public function getBool(string $name): ?bool {
				$value = $this->values[$name] ?? null;
				return is_bool($value) ? $value : null;
			}

			public function getInt(string $name): ?int {
				$value = $this->values[$name] ?? null;
				return is_int($value) ? $value : null;
			}

			public function getString(string $name): ?string {
				$value = $this->values[$name] ?? null;
				return is_string($value) ? $value : null;
			}
		};
		$colors = new ColorsController();
		$colors->defaultHeaderColor = "<font color='#FFFF00'>";
		$colors->defaultHeader2Color = "<font color='#FCA712'>";
		$colors->defaultHighlightColor = "<font color='#FFFFFF'>";
		$colors->defaultWindowColor = "<font color='#89D2E8'>";
		$config = new BotConfig(
			filePath: '/tmp/bot.ini',
			orgId: null,
			database: new Database(type: DBType::SQLite, host: ':memory:'),
			paths: new Paths(
				cache: '/tmp/opencode/cache',
				html: '/tmp/opencode/html',
				data: '/tmp/opencode/data',
				logs: '/tmp/opencode/logs',
				modules: []
			),
			main: new Credentials(login: 'x', password: 'y', character: 'Nadybot', dimension: 5),
			general: new General(orgName: 'Org', superAdmins: []),
		);
		$markup = new Markup();
		$this->setProperties($markup, [
			'logger' => new NullLogger(),
			'settingManager' => $settingManager,
			'colors' => $colors,
			'config' => $config,
		]);
		return $markup;
	}

	/**
	 * Set the values of private properties, like `#[NCA\Inject]` would
	 *
	 * @param array<string,object> $values
	 */
	private function setProperties(object $instance, array $values): void {
		foreach ($values as $name => $value) {
			$property = new \ReflectionProperty($instance::class, $name);
			$property->setValue($instance, $value);
		}
	}
}
