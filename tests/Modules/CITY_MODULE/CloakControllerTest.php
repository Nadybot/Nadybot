<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\CITY_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\CITY_MODULE\CloakController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(CloakController::class)]
class CloakControllerTest extends TestCase {
	/** @return iterable<string,array{int,int}> */
	public static function durations(): iterable {
		yield 'no time left' => [0, 0];
		yield 'seconds only' => [45, 45];
		yield 'one minute' => [60, 60];
		yield 'minutes and seconds' => [3_599, 3_540];
		yield 'one hour' => [3_600, 3_600];
	}

	#[Test]
	#[DataProvider('durations')]
	public function dropsTheSecondsFromLongerDurations(int $seconds, int $shown): void {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$this->assertSame(
			"<duration seconds=\"{$shown}\"/>",
			trim((new AoXmlSerializer())->export(B::document(CloakController::remaining($seconds)), $context)),
		);
	}
}
