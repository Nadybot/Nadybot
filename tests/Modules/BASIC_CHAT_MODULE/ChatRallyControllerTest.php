<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\BASIC_CHAT_MODULE\ChatRallyController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(ChatRallyController::class)]
class ChatRallyControllerTest extends TestCase {
	#[Test]
	public function hasNoRallyWithoutCoordinates(): void {
		$controller = new ChatRallyController();
		$controller->rally = '';
		$this->assertNull($controller->get());
		$this->assertNull($controller->rallyTile('Nady'));
	}

	#[Test]
	public function showsTheRallyAsWaypointWindow(): void {
		$controller = new ChatRallyController();
		$controller->rally = 'AV:505:2091.6:3803.3';
		$rally = $controller->get();
		$this->assertNotNull($rally);
		$this->assertSame(
			<<<'AOXML'
				<popup window="window1">Rally: 2091.6x3803.3 AV</popup>

				<window id="window1" title="Rally: 2091.6x3803.3 AV">
					Click here to use rally: <waypoint x="2092" y="3803" pf="505">Rally: 2091.6x3803.3 AV</waypoint>

					<cmd label="Clear Rally">rally clear</cmd>
				</window>
				AOXML,
			$this->render($rally),
		);
	}

	#[Test]
	public function showsTheRallyAsNewsTile(): void {
		$controller = new ChatRallyController();
		$controller->rally = 'AV:505:2091.4:3803.5';
		$tile = $controller->rallyTile('Nady');
		$this->assertNotNull($tile);
		$this->assertSame(
			<<<'AOXML'
				<section title="Rally">
					We are rallying <waypoint x="2091" y="3804" pf="505">here</waypoint>
				</section>
				AOXML,
			$this->render($tile),
		);
	}

	#[Test]
	public function readsTheStoredRally(): void {
		$this->assertSame(['4HO', 760, 10.9, 30.0], ChatRallyController::parseRally('4HO:760:10.9:30'));
	}

	/** @return iterable<string,array{string}> */
	public static function brokenRallies(): iterable {
		yield 'too few parts' => ['4HO:760:10.9'];
		yield 'too many parts' => ['4HO:760:10.9:30:1'];
		yield 'playfield no number' => ['4HO:abc:10.9:30'];
		yield 'x no number' => ['4HO:760:x:30'];
		yield 'y empty' => ['4HO:760:10.9:'];
	}

	/** Broken data in the setting shows no rally instead of one at 0x0 */
	#[Test]
	#[DataProvider('brokenRallies')]
	public function hasNoRallyForBrokenData(string $data): void {
		$this->assertNull(ChatRallyController::parseRally($data));
		$controller = new ChatRallyController();
		$controller->rally = $data;
		$this->assertNull($controller->get());
		$this->assertNull($controller->rallyTile('Nady'));
	}

	private function render(Content $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($content), $context));
	}
}
