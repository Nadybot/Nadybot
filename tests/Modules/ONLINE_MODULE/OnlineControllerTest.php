<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\ONLINE_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\{Faction, Profession};
use Nadybot\Modules\ONLINE_MODULE\{OnlineController, OnlinePlayer};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(OnlineController::class)]
class OnlineControllerTest extends TestCase {
	#[Test]
	public function showsTheOrgWithItsRank(): void {
		$online = new OnlineController();
		$this->assertSame(
			'Pig - Omni-Pol (Member)',
			$this->render(B::text('Pig', $online->getOrgInfo(2, '-', 'Omni-Pol', 'Member'))),
		);
	}

	#[Test]
	public function showsTheOrgOnly(): void {
		$online = new OnlineController();
		$this->assertSame(
			'Pig - Omni-Pol',
			$this->render(B::text('Pig', $online->getOrgInfo(3, '-', 'Omni-Pol', 'Member'))),
		);
	}

	#[Test]
	public function tellsTheOrglessWhenTheOrgShallBeShown(): void {
		$online = new OnlineController();
		$this->assertSame(
			'Pig - Not in an org',
			$this->render(B::text('Pig', $online->getOrgInfo(3, '-', '', ''))),
		);
	}

	#[Test]
	public function dropsTheOrgInfoWhenConfiguredTo(): void {
		$online = new OnlineController();
		$this->assertNull($online->getOrgInfo(0, '-', 'Omni-Pol', 'Member'));
		$this->assertNull($online->getOrgInfo(1, '-', '', ''));
	}

	#[Test]
	public function keepsNoRaidInfoWhenRaidless(): void {
		$online = new OnlineController();
		$raidInfo = $online->getRaidInfo('Nady', '-');
		$this->assertNull($raidInfo->pre);
		$this->assertNull($raidInfo->post);
	}

	#[Test]
	public function dropsTheSecondsOfTheAfkTimeLikeBefore(): void {
		$online = new OnlineController();
		$afk = (string)(time() - 3_555);
		$this->assertSame(
			'Pig - <strong>AFK for <duration seconds="3540"/></strong>',
			$this->render(B::text('Pig', $online->getAfkInfo($afk, '-'))),
		);
	}

	#[Test]
	public function showsTheAfkReason(): void {
		$online = new OnlineController();
		$afk = (string)(time() - 3_600) . '|dinner';
		$this->assertSame(
			'Pig - <strong>AFK for <duration seconds="3600"/>: dinner</strong>',
			$this->render(B::text('Pig', $online->getAfkInfo($afk, '-'))),
		);
	}

	#[Test]
	public function keepsNoAfkInfoWithoutAnAfkStatus(): void {
		$online = new OnlineController();
		$this->assertNull($online->getAfkInfo('', '-'));
	}

	#[Test]
	public function groupsThePlayersUnderTheirMain(): void {
		$online = new OnlineController();
		$list = $online->formatData(
			[
				$this->player('Pig', 'Main'),
				$this->player('Reg', 'Own'),
			],
			2,
		);
		$this->assertSame(['Main', 'Own'], $list->mains);
		$this->assertSame(2, $list->countMains);
		$this->assertMatchesRegularExpression(
			'#^<pagebreak/>\s*<section title="Main on">\s*'.
				'<img src="tdb:GFX_GUI_ICON_PROFESSION_9"/> Pig - 220/<green>30</green> Enf - Omni-Pol \(Member\)\s*'.
				'</section>\s*<pagebreak/>\s*<section title="Own on">\s*'.
				'<img src="tdb:GFX_GUI_ICON_PROFESSION_9"/> Reg - 100/<green>15</green> Enf - omni \(Member\)\s*'.
				'</section>$#s',
			$this->render(...$list->blocks),
		);
	}

	#[Test]
	public function groupsThePlayersByProfession(): void {
		$online = new OnlineController();
		$list = $online->formatData(
			[
				$this->player('Pig', 'Pig', Profession::Enforcer),
				$this->player('Reg', 'Reg', Profession::Agent),
			],
			0,
			// OnlineController::GROUP_BY_PROFESSION
			2,
		);
		$this->assertMatchesRegularExpression(
			'#^<pagebreak/>\s*<section>\s*<h2><img src="tdb:GFX_GUI_ICON_PROFESSION_9"/><strong>Enforcer</strong></h2>\s*'.
				'Pig - 220/<green>30</green> Enf\s*'.
				'</section>\s*<pagebreak/>\s*<section>\s*<h2><img src="tdb:GFX_GUI_ICON_PROFESSION_5"/><strong>Agent</strong></h2>\s*'.
				'Reg - 100/<green>15</green> Agent\s*</section>$#s',
			$this->render(...$list->blocks),
		);
	}

	#[Test]
	public function groupsThePlayersByFaction(): void {
		$online = new OnlineController();
		$list = $online->formatData(
			[$this->player('Pig', 'Pig')],
			0,
			// OnlineController::GROUP_BY_FACTION
			3,
		);
		$this->assertMatchesRegularExpression(
			'#^<pagebreak/>\s*<section>\s*<h2><neutral>Neutral \(1\)</neutral></h2>\s*'.
				'<img src="tdb:GFX_GUI_ICON_PROFESSION_9"/> Pig.*</section>$#s',
			$this->render(...$list->blocks),
		);
	}

	private function player(
		string $name,
		string $main,
		?Profession $profession=Profession::Enforcer,
	): OnlinePlayer {
		$player = new OnlinePlayer(charid: 0, name: $name, pmain: $main, dimension: 5);
		$player->level = $name === 'Pig' ? 220 : 100;
		$player->ai_level = $name === 'Pig' ? 30 : 15;
		$player->profession = $profession;
		$player->faction = Faction::Neutral;
		$player->guild = $name === 'Pig' ? 'Omni-Pol' : 'omni';
		$player->guild_rank = 'Member';
		return $player;
	}

	private function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
