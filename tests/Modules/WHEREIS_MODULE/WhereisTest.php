<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\WHEREIS_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Content;
use Nadybot\Core\Types\Playfield;
use Nadybot\Modules\WHEREIS_MODULE\{SpawntimeController, Whereis, WhereisController};
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(SpawntimeController::class)]
#[CoversClass(Whereis::class)]
#[CoversClass(WhereisController::class)]
class WhereisTest extends TestCase {
	use CreatesMarkup;

	/** @return iterable<string,array{int,string}> */
	public static function spawnTimes(): iterable {
		yield 'hours and minutes' => [9_000, '2h30m'];
		yield 'minutes only' => [300, '5m'];
		yield 'zero minutes in between' => [3_605, '1h05s'];
		yield 'seconds only' => [42, '42s'];
		yield 'more than a day' => [90_000, '25h'];
		yield 'nothing' => [0, '0s'];
	}

	#[Test]
	#[DataProvider('spawnTimes')]
	public function showsSpawnTimesWithoutUnitsThatAre0(int $seconds, string $expected): void {
		$this->assertSame($expected, SpawntimeController::spawnTime($seconds));
	}

	#[Test]
	public function namesAWaypointByItsCoordinates(): void {
		$this->assertSame(
			'<waypoint x="1600" y="940" pf="550">1600x940 AS</waypoint>',
			self::render(self::npc(Playfield::AthenShire, 1_600, 940)->toWaypoint()),
		);
	}

	#[Test]
	public function showsAPlaceAsSectionWithItsWaypoint(): void {
		$controller = new WhereisController();
		$this->setProperties($controller, ['markup' => $this->createMarkup()]);
		$npc = self::npc(Playfield::Unknown, 0, 0);
		$this->assertFalse($npc->hasLocation());
		$this->assertSame(
			"<section title=\"Ofoz\">\n\tNewland city &amp; more, use <item id=\"1\" ql=\"1\">Key</item>\n</section>",
			self::render(B::document($controller->renderNpc($npc))),
		);
	}

	private static function npc(Playfield $pf, int $x, int $y): Whereis {
		return new Whereis(id: 1, name: 'Ofoz', answer: 'Newland city &amp; more, use <item id="1" ql="1">Key</item>', keywords: null, playfield: $pf, xcoord: $x, ycoord: $y);
	}

	private static function render(Content $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($content), $context));
	}
}
