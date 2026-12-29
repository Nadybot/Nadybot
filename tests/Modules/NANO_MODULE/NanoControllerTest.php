<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\NANO_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Collection;
use Nadybot\Modules\NANO_MODULE\{Nano, NanoController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(NanoController::class)]
#[CoversClass(Nano::class)]
class NanoControllerTest extends TestCase {
	#[Test]
	public function aSingleResultIsShownInTheMessage(): void {
		$xml = self::render((new NanoController())->renderSearchResults([self::nano('Heal', 5)]));
		$this->assertStringStartsWith(
			'QL5 ID 1000 [<item id="2000" ql="5">Crystal (Heal)</item>] <nano id="1000">Heal</nano> (Shop) - '.
				'<strong>Doctor</strong>, <strong>Trader</strong> [',
			$xml
		);
		$this->assertStringContainsString('<cmd label="GMI">gmi 2000</cmd>', $xml);
	}

	#[Test]
	public function resultsAreGroupedByNanoline(): void {
		$xml = self::render((new NanoController())->renderSearchResults([
			self::nano('Unknown', 1, strain: ''),
			self::nano('Heal', 5),
			self::nano('Better Heal', 50),
			self::nano('Team Heal', 100, subStrain: 'Team'),
		]));
		$this->assertStringContainsString('title="Nano Search Results (4)"', $xml);
		$this->assertStringContainsString('<section title="Unknown/General">', $xml);
		$this->assertSame(1, substr_count($xml, '<h2>Medical &gt; Heals - ['));
		$this->assertStringContainsString(
			'<h2>Medical &gt; Heals &gt; Team - [<cmd label="see all nanos">nanolines Heals</cmd>]</h2>',
			$xml
		);
		$this->assertStringContainsString('QL<number width="3">50</number>', $xml);
		$this->assertStringContainsString('ID <number width="6">1000</number>', $xml);
	}

	#[Test]
	public function gmiAndIdCanBeTurnedOff(): void {
		$controller = new NanoController();
		$controller->nanoAddGMI = false;
		$controller->nanoAddID = false;
		$xml = self::render($controller->renderSearchResults([self::nano('Heal', 5), self::nano('Better Heal', 50)]));
		$this->assertStringNotContainsString('GMI', $xml);
		$this->assertStringNotContainsString(' ID ', $xml);
	}

	#[Test]
	public function aNanoWithoutCrystalHasNoLinks(): void {
		$nano = self::nano('Heal', 5);
		$nano->crystal_id = null;
		$xml = self::render((new NanoController())->renderNanoline([$nano]));
		$this->assertStringContainsString('QL<number width="3">5</number> [Crystal] <nano id="1000">Heal</nano> (Shop)', $xml);
	}

	#[Test]
	public function subStrainsAreSectionsOfTheNanoline(): void {
		$xml = self::render((new NanoController())->renderNanoline([
			self::nano('Heal', 5),
			self::nano('Team Heal', 100, subStrain: 'Team'),
		]));
		$this->assertStringStartsWith('<section title="Heals">', $xml);
		$this->assertSame(2, substr_count($xml, '</section>'));
		$this->assertGreaterThan(strpos($xml, '>Heal</nano>'), strpos($xml, '<section title="Team">'));
	}

	#[Test]
	public function bestNanosShowTheHighestSkillsNeeded(): void {
		$heal = self::nano('Heal', 5);
		$heal->bm = 1_200;
		$heal->mc = 30;
		$teamHeal = self::nano('Team Heal', 100, subStrain: 'Team');
		$teamHeal->bm = 900;
		$teamHeal->min_level = 50;
		$nanos = new Collection([$heal, $teamHeal]);

		$compact = self::render(...(new NanoController())->renderBestNanos($nanos, true));
		$this->assertStringContainsString('<dt>BM</dt><dd>1,200</dd>', $compact);
		$this->assertStringContainsString('<dt>MC</dt><dd>30</dd>', $compact);
		$this->assertStringContainsString('<dt>TS</dt><dd>0</dd>', $compact);
		$this->assertStringContainsString(
			'<strong>Medical</strong> &gt; <strong>Heals</strong> &gt; <strong>Team</strong> &gt; <nano id="1000">Team Heal</nano>',
			$compact
		);

		$verbose = self::render(...(new NanoController())->renderBestNanos($nanos, false));
		$this->assertStringContainsString('BM: 1200, MC: 30, Nanocost: 10', $verbose);
		$this->assertStringContainsString('BM: 900, Level: 50, Nanocost: 10', $verbose);
	}

	private static function nano(string $name, int $ql, string $strain='Heals', string $subStrain=''): Nano {
		return new Nano(
			nano_id: 1_000,
			ql: $ql,
			nano_name: $name,
			school: 'Medical',
			strain: $strain,
			strain_id: 1,
			sub_strain: $subStrain,
			professions: ['Doctor', 'Trader'],
			location: 'Shop',
			nano_cost: 10,
			froob_friendly: true,
			sort_order: 1,
			nano_deck: false,
			crystal_id: 2_000,
			crystal_name: "Crystal ({$name})",
		);
	}

	private static function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
