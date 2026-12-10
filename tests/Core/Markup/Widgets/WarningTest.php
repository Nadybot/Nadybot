<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup\Widgets;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\{AnsiExporter, AomlExporter, BbmlExporter, PlainExporter};
use Nadybot\Core\Markup\Widgets\Warning;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Warning::class)]
class WarningTest extends TestCase {
	#[Test]
	public function bbmlHasAnUnderlinedSignAndYellowText(): void {
		$this->assertSame(
			'<yellow><u>/!\</u> Cannot compute the QLs.<end>',
			(new BbmlExporter())->export(self::warning(), self::context()),
		);
	}

	#[Test]
	public function theGameGetsTheSameInColours(): void {
		$this->assertSame(
			'<font color=#FFFF00><u>/!\</u> Cannot compute the QLs.</font>',
			(new AomlExporter())->export(self::warning(), self::context()),
		);
	}

	#[Test]
	public function targetsWithEmojisShowTheWarningSign(): void {
		$this->assertSame("⚠️ Cannot compute the QLs.\n", (new PlainExporter())->export(self::warning(), self::context()));
	}

	#[Test]
	public function theConsoleShowsTheSignAndTheTextInYellow(): void {
		$ansi = (new AnsiExporter())->export(self::warning(), self::context());
		$this->assertStringContainsString("\e[38;2;255;255;0m", $ansi);
		$this->assertStringContainsString('⚠️ Cannot compute the QLs.', $ansi);
		$this->assertStringNotContainsString('/!\\', $ansi);
	}

	#[Test]
	public function markupInTheContentStays(): void {
		$this->assertSame(
			'<yellow><u>/!\</u> QL <highlight>120<end> is too high.<end>',
			(new BbmlExporter())->export(B::document(B::p(Warning::of('QL ', B::strong('120'), ' is too high.'))), self::context()),
		);
	}

	private static function warning(): Document {
		return B::document(B::p(Warning::of('Cannot compute the QLs.')));
	}

	private static function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider([]));
	}
}
