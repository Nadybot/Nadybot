<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\SKILLS_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\{CmdContext, Types\CommandReply};
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\SKILLS_MODULE\{SkillsController, WeaponAttribute};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(SkillsController::class)]
class SkillsControllerTest extends TestCase {
	#[Test]
	public function aggDefShowsTheSliderAndItsValue(): void {
		$controller = new SkillsController();
		$aoxml = self::render($controller->getAggDefOutput(2.2, 2.4, 1_000));
		$this->assertStringContainsString('<window id="window1" title="Agg/Def Results">', $aoxml);
		$this->assertStringContainsString('<dt>Attack</dt><dd unit="second(s)">2.2</dd>', $aoxml);
		$this->assertStringContainsString('<dt>Init Skill</dt><dd>1000</dd>', $aoxml);
		$this->assertStringContainsString('<strong>64% (5)</strong>', $aoxml);
		$this->assertStringContainsString('<strong>28</strong>', $aoxml);
		$this->assertStringContainsString('<skill id="51">Agg/def-Slider</skill>', $aoxml);
		$this->assertMatchesRegularExpression(
			'/<slider pos="64(?:\.17)?" left="2910 DEF" right="AGG 570" marker="You: 1000"\/>/',
			$aoxml,
		);
		$this->assertStringContainsString('</footer>', $aoxml);
	}

	#[Test]
	public function initDisplaysOneSliderPerTenPercent(): void {
		$controller = new SkillsController();
		$sliders = $controller->getInitDisplay(2.2, 2.4);
		$this->assertCount(11, $sliders);
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$aoxml = trim((new AoXmlSerializer())->export(
			B::window('Agg/Def')->add(...$sliders)->asDocument(),
			$context,
		));
		$this->assertStringContainsString('left="DEF" right="AGG 570  (100%)"', $aoxml);
		$this->assertStringContainsString('left="DEF" right="AGG 690  (90%)"', $aoxml);
		$this->assertStringContainsString('left="DEF" right="AGG 2910  (0%)"', $aoxml);
		$this->assertStringNotContainsString('87.5%', $aoxml);
	}

	#[Test]
	public function theInitHelpersCoverTheirBoundaries(): void {
		$controller = new SkillsController();
		$this->assertSame(2_910, $controller->getInitsNeededFullDef(2.2, 2.4));
		$this->assertSame(570, $controller->getInitsNeededFullAgg(2.2, 2.4));
		$this->assertSame(720, $controller->getInitsNeededNeutral(2.2, 2.4));
		// the reduction and bar calculation of !nanoinit
		$this->assertSame(0.0, $controller->calcAttackTimeReduction(0));
		$this->assertSame(6.0, $controller->calcAttackTimeReduction(1_200));
		$this->assertSame(6.166_666_666_667, round($controller->calcAttackTimeReduction(1_300), 12));
		$this->assertSame(87.5, $controller->calcBarSetting(0));
		$this->assertSame(93.5, $controller->calcBarSetting(0.5));
		$this->assertSame(0.0, $controller->calcInits(-1));
		$this->assertSame(1_000.0, $controller->calcInits(5));
		$this->assertSame(1_800.0, $controller->calcInits(7));
	}

	#[Test]
	public function theFistSpeedInterpolatesOverItsRanges(): void {
		$controller = new SkillsController();
		$this->assertSame(1.25, $controller->fistSpeedForQL(100));
		$this->assertSame(1.35, $controller->fistSpeedForQL(350));
		$this->assertSame(1.51, $controller->fistSpeedForQL(650));
		$this->assertSame(1.73, $controller->fistSpeedForQL(1_200));
	}

	#[Test]
	public function theWeaponWindowShowsStatsAttackAndRecharge(): void {
		$weapon = self::testWeapon();
		$args = [2807_27, 220, 240, null, null, false, false, false, false, false, null, null];
		$low = new WeaponAttribute(...$args);
		$high = new WeaponAttribute(...$args);
		$controller = new SkillsController();
		$aoxml = self::render($controller->getWeaponInfo($weapon, $low, $high, 300));
		$this->assertStringContainsString('<window id="window1" title="Weapon Info for Sloth of the Xan">', $aoxml);
		$this->assertStringContainsString('<section title="Stats">', $aoxml);
		$this->assertStringContainsString('<dd><item id="280727" ql="300">Sloth of the Xan</item></dd>', $aoxml);
		$this->assertStringContainsString('right="AGG 2910  (0%)"', $aoxml);
		$this->assertStringContainsString('There are no specials on this weapon that could be calculated.', $aoxml);
	}

	#[Test]
	public function theWeaponWindowListsItsSpecials(): void {
		$weapon = self::testWeapon();
		$args = [2807_27, 220, 240, 20_000, null, true, false, false, false, false, null, null];
		$low = new WeaponAttribute(...$args);
		$high = new WeaponAttribute(...$args);
		$controller = new SkillsController();
		$aoxml = self::render($controller->getWeaponInfo($weapon, $low, $high, 300));
		$this->assertStringContainsString('<section title="Fling Shot">', $aoxml);
		$this->assertStringContainsString('to cap your recharge at <strong>7</strong>s.', $aoxml);
		$this->assertStringContainsString('Full Auto', $aoxml);
	}

	#[Test]
	public function dimachShowsTheSkillAndItsAuthor(): void {
		$aoxml = self::render((new SkillsController())->getDimachResult(1_100, 1, 2, 3, 4, 5, 6, 7));
		$this->assertStringContainsString('<dt>Dimach Skill</dt><dd>1100</dd>', $aoxml);
		$this->assertStringContainsString('by Imoutochan, RK1', $aoxml);
	}

	#[Test]
	public function maFistShowsTheSkillAsTyped(): void {
		$sendto = new class () implements CommandReply {
			/** @var list<Content> */
			public array $replies = [];

			public function reply(string|array|Content $msg): void {
				if ($msg instanceof Content) {
					$this->replies []= $msg;
				}
			}
		};
		(new SkillsController())->maFistCommand(self::commandContext($sendto), 3_100);
		$this->assertStringContainsString('<dt>MA Skill</dt><dd>3100</dd>', self::render(...$sendto->replies));
	}

	private static function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}

	private static function testWeapon(): AODBEntry {
		return new AODBEntry(
			lowid: 2807_27,
			highid: 2807_27,
			lowql: 1,
			highql: 500,
			name: 'Sloth of the Xan',
			icon: 62_335,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Weapon,
			froob_friendly: true,
			properties: 0,
		);
	}

	/** A command context without a bot behind it */
	private static function commandContext(CommandReply $replies): CmdContext {
		return new class ($replies) extends CmdContext {
			public function __construct(CommandReply $replies) {
				$this->sendto = $replies;
			}

			public function __destruct() {
			}
		};
	}
}
