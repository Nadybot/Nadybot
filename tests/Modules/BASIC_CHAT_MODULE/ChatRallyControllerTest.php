<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\BASIC_CHAT_MODULE\ChatRallyController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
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

	private function render(Content $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($content), $context));
	}
}
