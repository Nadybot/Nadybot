<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\WHOMPAH_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\Faction;
use Nadybot\Modules\WHOMPAH_MODULE\{WhompahCity, WhompahController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WhompahController::class)]
class WhompahControllerTest extends TestCase {
	#[Test]
	public function colorsACityByItsFaction(): void {
		$this->assertSame('<omni>Rome Blue</omni>', self::render(Faction::Omni, 'Rome Blue'));
		$this->assertSame('<clan>Old Athen</clan>', self::render(Faction::Clan, 'Old Athen'));
	}

	#[Test]
	public function showsNeutralCitiesInGreen(): void {
		$this->assertSame('<green>Borealis</green>', self::render(Faction::Neutral, 'Borealis'));
	}

	private static function render(Faction $faction, string $name): string {
		$city = new WhompahCity(id: 1, city_name: $name, zone: $name, faction: $faction, short_name: 'x');
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(WhompahController::cityName($city)), $context));
	}
}
