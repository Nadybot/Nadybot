<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\SPIRITS_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\ImplantSlot;
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\SPIRITS_MODULE\{Spirit, SpiritsController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(SpiritsController::class)]
class SpiritsControllerTest extends TestCase {
	#[Test]
	public function showsTheSpiritWithIconLinkAndRequirements(): void {
		$spirit = new Spirit(id: 1_001, name: 'Bitter Spirit of Feet Strength', ql: 1, spot: ImplantSlot::Feet, level: 1, agility: 3, sense: 3);
		$item = new AODBEntry(
			lowid: 1_001,
			highid: 1_002,
			lowql: 1,
			highql: 10,
			name: 'Bitter Spirit of Feet Strength',
			icon: 12_345,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Spirit,
			froob_friendly: true,
			properties: 0,
		);
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$this->assertSame(
			"<ul>\n\t<li>\n".
				"\t\t<img src=\"rdb:12345\"/> <item id=\"1001/1002\" ql=\"10\">Bitter Spirit of Feet Strength</item>\n".
				"\t\tMinimum Level=1, Slot=Feet, Agility/Sense Needed=3\n".
				"\t</li>\n</ul>\n",
			(new AoXmlSerializer())->export(B::document(B::ul()->add(SpiritsController::renderSpirit($spirit, $item))), $context),
		);
	}
}
