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
		yield 'simple' => [1, 'X won.'];
		yield 'yellow border' => [2, '<br/><frame>X won.</frame>'];
		yield 'yellow header' => [3, '<br/><frame title="AUCTION">X won.</frame>'];
		yield 'pink border' => [4, '<br/><frame color="#FF1493">X won.</frame>'];
		yield 'rainbow border' => [5, '<br/><frame color="rainbow">X won.</frame>'];
		yield 'congratulations' => [6, '<br/><gradient style="rainbow">CONGRATULATIONS!</gradient> X won.'];
	}

	/** A wide line never shares the first line with the sender of the message */
	#[Test]
	#[DataProvider('winnerLayouts')]
	public function framesTheWinner(int $layout, string $expected): void {
		$this->assertSame($expected, self::aoxml((new AuctionController())->getAuctionWinnerLayout($layout, B::text('X won.'))));
	}

	#[Test]
	public function framesEveryLineOfAnAnnouncement(): void {
		$this->assertSame(
			"<br/><frame>A\nB</frame>",
			self::aoxml(AuctionController::announcementLayout(2, B::text('A'), B::text('B'))),
		);
	}

	#[Test]
	public function putsTheLinesOfASimpleAnnouncementBelowEachOther(): void {
		$this->assertSame("A\nB", self::aoxml(AuctionController::announcementLayout(1, B::text('A'), B::text('B'))));
	}

	private static function aoxml(InlineContent $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(B::p($content)), $context));
	}
}
