<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\BESTQL_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\ParamClass\PItem;
use Nadybot\Modules\BESTQL_MODULE\BestQLController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(BestQLController::class)]
class BestQLControllerTest extends TestCase {
	#[Test]
	public function needsTwoQualityLevels(): void {
		$this->assertSame(
			'<error>You have to provide at least 2 bonuses at 2 different QLs.</error>',
			self::render((new BestQLController())->bestQL(['1', '2', '3'])),
		);
	}

	#[Test]
	public function listsTheBreakpointsInATable(): void {
		$result = self::render((new BestQLController())->bestQL(['1', '6', '400', '23']));
		$this->assertStringStartsWith('Found <strong>18</strong> <popup window="window1">breakpoints</popup> with different stats.', $result);
		$this->assertStringContainsString('<window id="window1" title="Calculated breakpoints for your item">', $result);
		$this->assertMatchesRegularExpression(
			'#<tr>\s*<td>QL</td>\s*<td align="right"><strong>13</strong></td>\s*<td>has stat <strong>7</strong>\.</td>\s*</tr>#',
			$result,
		);
	}

	#[Test]
	public function linksThePastedItemAtEachBreakpoint(): void {
		$item = new PItem("<a href='itemref://270339/270338/77'>Miy's Melee Armor Cloak</a>");
		$this->assertStringContainsString(
			'<td><item id="270339/270338" ql="51">Miy\'s Melee Armor Cloak</item></td>',
			self::render((new BestQLController())->bestQL(['1', '1', '300', '10'], $item)),
		);
	}

	#[Test]
	public function findsTheHighestUsableQL(): void {
		$this->assertSame(
			'The highest QL is <strong>82</strong> with a requirement of <strong>198</strong>. QL 83 already requires 201.',
			self::render((new BestQLController())->bestQL(['1', '8', '200', '476', '199'])),
		);
		$this->assertSame(
			'The highest QL is <strong>300</strong> with a requirement of <strong>10</strong>.',
			self::render((new BestQLController())->bestQL(['1', '1', '300', '10', '70'])),
		);
		$this->assertSame(
			'Your stats are too low to equip any QL of this item.',
			self::render((new BestQLController())->bestQL(['1', '10', '300', '20', '5'])),
		);
	}

	private static function render(Content $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($content), $context));
	}
}
