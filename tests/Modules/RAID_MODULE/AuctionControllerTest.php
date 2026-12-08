<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RAID_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\RAID_MODULE\AuctionController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(AuctionController::class)]
class AuctionControllerTest extends TestCase {
	/** @return iterable<string,array{int,string}> */
	public static function winnerLayouts(): iterable {
		$dashes = str_repeat('-', 65);
		yield 'simple' => [1, 'X won.'];
		yield 'yellow border' => [2, "<br/><yellow>{$dashes}</yellow>\nX won.\n<yellow>{$dashes}</yellow>"];
		yield 'yellow header' => [3, '<br/><yellow>' . str_repeat('-', 25) . '[ AUCTION ]' . str_repeat('-', 25) . "</yellow>\nX won."];
		yield 'pink border' => [4, "<br/><color value=\"#FF1493\">{$dashes}</color>\nX won.\n<color value=\"#FF1493\">{$dashes}</color>"];
	}

	/** A wide line never shares the first line with the sender of the message */
	#[Test]
	#[DataProvider('winnerLayouts')]
	public function framesTheWinner(int $layout, string $expected): void {
		$this->assertSame($expected, self::aoxml((new AuctionController())->getAuctionWinnerLayout($layout, B::text('X won.'))));
	}

	#[Test]
	public function paintsTheRainbowInChunks(): void {
		$aoxml = self::aoxml((new AuctionController())->getAuctionWinnerLayout(6, B::text('X won.')));
		$this->assertStringStartsWith('<br/><color value="#FF0000">C</color><color value="#FFA500">O</color>', $aoxml);
		$this->assertStringEndsWith('</color>  X won.', $aoxml);
	}

	#[Test]
	public function hasNoBordersForTheSimpleLayout(): void {
		$auction = new AuctionController();
		$auction->auctionAnnouncementLayout = 1;
		$this->assertSame([null, null], $auction->getAnnouncementBorders());
		$auction->auctionAnnouncementLayout = 3;
		[$top, $bottom] = $auction->getAnnouncementBorders();
		$this->assertNotNull($top);
		$this->assertNull($bottom);
	}

	private static function aoxml(InlineContent $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(B::p($content)), $context));
	}
}
