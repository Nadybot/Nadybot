<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\TIMERS_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\PlainExporter;
use Nadybot\Modules\TIMERS_MODULE\{Stopwatch, StopwatchLap};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;

#[CoversClass(Stopwatch::class)]
class StopwatchTest extends TestCase {
	#[Test]
	public function listsTheLapsRelativeToEachOther(): void {
		$stopwatch = new Stopwatch(new DateTimeImmutable('2026-12-07 10:00:00 UTC'));
		$lap = new StopwatchLap();
		$lap->time = new DateTimeImmutable('2026-12-07 10:01:05 UTC');
		$named = new StopwatchLap('boss');
		$named->time = new DateTimeImmutable('2026-12-07 10:03:00 UTC');
		$stopwatch->laps = [$lap, $named];
		$stopwatch->end = new DateTimeImmutable('2026-12-07 10:03:30 UTC');

		$text = trim((new PlainExporter())->export(B::document($stopwatch->render()), new RenderContext(new ArrayPlaceholderProvider([]))));
		$this->assertMatchesRegularExpression('/Start.*2026-Dec-07 10:00:00 UTC/', $text);
		$this->assertMatchesRegularExpression('/Lap.*\+01:05\n/', $text);
		$this->assertMatchesRegularExpression('/Lap.*\+01:55 \(boss\)/', $text);
		$this->assertMatchesRegularExpression('/End.*\+00:30/', $text);
	}

	#[Test]
	public function showsTheTimeSinceTheLastLapWhileRunning(): void {
		$text = trim((new PlainExporter())->export(B::document((new Stopwatch())->render()), new RenderContext(new ArrayPlaceholderProvider([]))));
		$this->assertMatchesRegularExpression('/Now.*\+00:0\d/', $text);
	}
}
