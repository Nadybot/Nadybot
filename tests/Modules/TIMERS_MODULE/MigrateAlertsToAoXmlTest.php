<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\TIMERS_MODULE;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Import\BbmlImporter;
use Nadybot\Modules\TIMERS_MODULE\Migrations\MigrateAlertsToAoXml;
use Nadybot\Modules\TIMERS_MODULE\Timer;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(MigrateAlertsToAoXml::class)]
class MigrateAlertsToAoXmlTest extends TestCase {
	#[Test]
	public function convertsTheMessagesToAoXml(): void {
		$alerts = json_encode([
			['message' => 'Reminder: Timer <highlight>Bio<end> has <highlight>15 mins<end> left.', 'time' => 100],
			['message' => '<highlight>Nady<end>, your timer has gone off.', 'time' => 200],
		]);
		$converted = Timer::decodeAlerts(MigrateAlertsToAoXml::convertAlerts($alerts, self::toAoXml(...)));
		$this->assertSame(
			[
				'Reminder: Timer <strong>Bio</strong> has <strong>15 mins</strong> left.',
				'<strong>Nady</strong>, your timer has gone off.',
			],
			array_map(static fn ($alert): string => $alert->message, $converted),
		);
		$this->assertSame([100, 200], array_map(static fn ($alert): int => $alert->time, $converted));
	}

	#[Test]
	public function keepsTheExtraData(): void {
		$alerts = json_encode([['message' => 'Wave 1 incoming.', 'time' => 100, 'extra' => ['wave' => 1]]]);
		$this->assertSame(
			json_encode([['message' => 'Wave 1 incoming.', 'time' => 100, 'extra' => ['wave' => 1]]]),
			MigrateAlertsToAoXml::convertAlerts($alerts, self::toAoXml(...)),
		);
	}

	#[Test]
	public function leavesBrokenAlertsAlone(): void {
		$this->assertNull(MigrateAlertsToAoXml::convertAlerts(null, self::toAoXml(...)));
		$this->assertSame('{broken', MigrateAlertsToAoXml::convertAlerts('{broken', self::toAoXml(...)));
	}

	private static function toAoXml(string $bbml): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export((new BbmlImporter())->import($bbml), $context));
	}
}
