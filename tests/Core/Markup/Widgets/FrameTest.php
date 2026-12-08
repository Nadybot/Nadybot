<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup\Widgets;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Metric\MonospaceMetric;
use AO\Markup\Node\{Node, Text};
use AO\Markup\Widget\ExpansionContext;
use Nadybot\Core\Markup\Widgets\Frame;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Frame::class)]
class FrameTest extends TestCase {
	#[Test]
	public function putsTheContentIndentedBetweenTwoRules(): void {
		$rule = str_repeat('-', 10);
		$this->assertSame(
			"<yellow>{$rule}</yellow><br/>    A<br/>    B\n<yellow>{$rule}</yellow>",
			self::fallback(new Frame(10), new Text('A'), B::br(), new Text('B')),
		);
	}

	/** @return iterable<string,array{string,string}> */
	public static function colors(): iterable {
		yield 'raw colour' => ['red', '<red>----------</red>'];
		yield 'hex colour' => ['#ff1493', '<color value="#FF1493">----------</color>'];
		yield 'rainbow' => ['rainbow', '<color value="#FF0000">-----</color><color value="#FFA500">-----</color>'];
		yield 'semantic style' => ['strong', '<yellow>----------</yellow>'];
		yield 'unknown' => ['pinkish', '<yellow>----------</yellow>'];
	}

	#[Test]
	#[DataProvider('colors')]
	public function colorsTheRules(string $color, string $rule): void {
		$this->assertSame("{$rule}<br/>    A\n{$rule}", self::fallback(new Frame(10, color: $color), new Text('A')));
	}

	#[Test]
	public function putsTheTitleInTheOnlyRule(): void {
		$this->assertSame(
			'<yellow>----[ AUCTION ]-----</yellow><br/>    A',
			self::fallback(new Frame(20, title: 'AUCTION'), new Text('A')),
		);
	}

	private static function fallback(Frame $frame, Node ...$children): string {
		$render = new RenderContext(new ArrayPlaceholderProvider([]));
		$node = $frame->fallback(new ExpansionContext($render, new MonospaceMetric()), ...$children);
		return trim((new AoXmlSerializer())->export(B::document(B::p($node)), $render));
	}
}
