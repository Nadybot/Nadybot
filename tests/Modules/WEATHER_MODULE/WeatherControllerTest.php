<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\WEATHER_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\WEATHER_MODULE\WeatherController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WeatherController::class)]
class WeatherControllerTest extends TestCase {
	#[Test]
	public function linksTheUrlsInTheLicence(): void {
		$this->assertSame(
			'data © OpenStreetMap contributors, ODbL 1.0. '.
			'<url href="https://osm.org/copyright">https://osm.org/copyright</url>',
			self::render('data © OpenStreetMap contributors, ODbL 1.0. https://osm.org/copyright'),
		);
	}

	#[Test]
	public function keepsTextAroundSeveralUrls(): void {
		$this->assertSame(
			'see <url href="http://a.example">http://a.example</url> and '.
			'<url href="https://b.example/x">https://b.example/x</url> &amp; more',
			self::render('see http://a.example and https://b.example/x & more'),
		);
	}

	#[Test]
	public function leavesTextWithoutUrlsAlone(): void {
		$this->assertSame('no links here', self::render('no links here'));
	}

	private static function render(string $text): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(WeatherController::linkUrls($text)), $context));
	}
}
