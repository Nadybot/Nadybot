<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\PVP_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\Playfield;
use Nadybot\Modules\PVP_MODULE\FeedMessage\{Coordinates, SiteUpdate};
use Nadybot\Modules\PVP_MODULE\{Gas, GasInfo, Timing};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Safe\DateTimeImmutable;

#[CoversClass(GasInfo::class)]
#[CoversClass(Gas::class)]
class GasInfoDumpTest extends TestCase {
	#[Test]
	public function theDumpListsTheTimings(): void {
		$site = new SiteUpdate(
			playfield: Playfield::from(585),
			site_id: 6,
			enabled: true,
			min_ql: 30,
			max_ql: 45,
			name: 'Giant Green River Bank South',
			timing: Timing::US,
			center: new Coordinates(x: 2_100, y: 1_340),
			gas: 75,
			plant_time: new DateTimeImmutable('@1679602200'),
			ql: 45,
		);
		$xml = (new AoXmlSerializer())->export(
			B::document((new GasInfo($site, null, 1_679_782_200 + 6*3_600))->dump()),
			new RenderContext(new ArrayPlaceholderProvider([]))
		);
		$this->assertMatchesRegularExpression('/<section title="\w+ 6">/', $xml);
		$this->assertStringContainsString('<dt>75%</dt><dd>04:10:00</dd>', $xml);
		$this->assertStringContainsString('<dt>25%</dt><dd>22:10:00</dd>', $xml);
		$this->assertStringContainsString('<dt>Current gas</dt><dd><red>75%</red></dd>', $xml);
		$this->assertStringContainsString('<dt>Last attack</dt><dd>-</dd>', $xml);
		$this->assertStringContainsString('<dt>Going hot</dt>', $xml);
		$this->assertStringNotContainsString('Going cold', $xml);
	}
}
