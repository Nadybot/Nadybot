<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\ORGLIST_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\DBSchema\Player;
use Nadybot\Core\Modules\PLAYER_LOOKUP\Guild;
use Nadybot\Core\Types\{Faction, Government, Profession};
use Nadybot\Modules\ORGLIST_MODULE\{FindOrgController, Organization, OrglistController, OrgMembersController, WhoisOrgController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(FindOrgController::class)]
#[CoversClass(OrglistController::class)]
#[CoversClass(OrgMembersController::class)]
#[CoversClass(WhoisOrgController::class)]
class OrglistRenderingTest extends TestCase {
	#[Test]
	public function foundOrgsAreSortedByNameAndLinkTheOtherCommands(): void {
		$xml = self::render((new FindOrgController())->formatResults([
			new Organization(id: 2, name: 'Zeta', num_members: 1, faction: Faction::Omni),
			new Organization(id: 1, name: 'alpha', num_members: 3, faction: Faction::Clan, governing_form: Government::Republic),
		]));
		$this->assertStringContainsString(
			'<clan>alpha</clan> (1) - <strong>3</strong> members, Republic [<cmd label="Orglist">orglist 1</cmd>] '.
				'[<cmd label="Whoisorg">whoisorg 1</cmd>] [<cmd label="Orgmembers">orgmembers 1</cmd>]',
			$xml
		);
		$this->assertStringContainsString('<omni>Zeta</omni> (2) - <strong>1</strong> member, Anarchism', $xml);
		$this->assertLessThan(strpos($xml, 'Zeta'), strpos($xml, 'alpha'));
	}

	#[Test]
	public function membersAreGroupedByTheirFirstLetter(): void {
		$xml = self::render(OrgMembersController::renderMembers('Rainbow', [
			self::player('Anna', 1, level: 220, aiLevel: 30),
			self::player('Arne', 1),
			self::player('Bert', 1),
		]));
		$this->assertStringContainsString('title="Org members for \'Rainbow\' (3)"', $xml);
		$this->assertSame(1, substr_count($xml, '<section title="A">'));
		$this->assertSame(1, substr_count($xml, '<section title="B">'));
		$this->assertStringContainsString(
			'<strong>Anna</strong> (220/<green>30</green>, Female Solitus <strong>Trader</strong>, Advisor)',
			$xml
		);
		$this->assertStringContainsString('<strong>Bert</strong> (100, Female', $xml);
	}

	#[Test]
	public function orgInfoShowsLevelsLeaderAndProfessions(): void {
		$xml = self::render((new WhoisOrgController())->getOrgInfo(self::org(
			self::player('Boss', 0, level: 220),
			self::player('Anna', 1, level: 101),
			self::player('Bert', 1, level: null, profession: Profession::Doctor),
		)));
		foreach ([
			'<dt>Faction</dt><dd><clan>Clan</clan></dd>',
			'<dt>Lowest lvl</dt><dd>101</dd>',
			'<dt>Highest lvl</dt><dd>220</dd>',
			'<dt>Average lvl</dt><dd>161</dd>',
			'<section title="President">',
			'<dt>Name</dt><dd>Boss</dd>',
			'<section title="Members (3)">',
			'(67%)',
			'(33%)',
		] as $expected) {
			$this->assertStringContainsString($expected, $xml);
		}
		$this->assertLessThan(strpos($xml, ' Trader</td>'), strpos($xml, ' Doctor</td>'));
	}

	#[Test]
	public function anOrgWithoutMembersHasNoLevels(): void {
		$xml = self::render((new WhoisOrgController())->getOrgInfo(self::org()));
		$this->assertStringContainsString('<section title="Members (0)">', $xml);
		$this->assertStringNotContainsString('lvl', $xml);
	}

	#[Test]
	public function orglistShowsOnlineBeforeOfflineMembers(): void {
		$org = self::org(
			self::player('Boss', 0),
			self::player('Bert', 1),
			self::player('Anna', 1, level: 220, aiLevel: 30),
			self::player('Carl', 1),
		);
		$controller = new OrglistController();
		$xml = self::render($controller->renderOrglist($org, ['Anna' => true], 1.26, true));
		$this->assertStringContainsString('title="Orglist for \'Rainbow\' (1 / 4)"', $xml);
		$this->assertStringContainsString('<section title="President (0/1)">', $xml);
		$this->assertStringContainsString('<section title="Advisor (1/3)">', $xml);
		$this->assertMatchesRegularExpression(
			'~<strong>Anna</strong> \(Level <strong>220</strong><green>/30</green>, Female Solitus <strong>Trader</strong>\)'.
				'(<br/>)?\s*<color value="#555555">Bert,Carl</color>~',
			$xml
		);
		$this->assertStringContainsString('<footer>Lookup took 1.3 seconds.</footer>', $xml);

		$xml = self::render($controller->renderOrglist($org, ['Anna' => true], 1.26, false));
		$this->assertStringNotContainsString('Bert', $xml);
		$this->assertStringContainsString('&lt;none&gt;', $xml);
	}

	#[Test]
	public function manyOfflineMembersAreSplitIntoLines(): void {
		$players = array_map(static fn (int $i): Player => self::player(sprintf('Char%03d', $i), 1), range(1, 51));
		$xml = self::render((new OrglistController())->renderOrglist(self::org(...$players), [], 0, true));
		$this->assertStringContainsString('Char050,</color>', $xml);
		$this->assertStringContainsString('<color value="#555555">Char051</color>', $xml);
	}

	private static function org(Player ...$members): Guild {
		return new Guild(
			guild_id: 1,
			orgname: 'Rainbow',
			orgside: Faction::Clan,
			governing_form: Government::Republic,
			members: array_column($members, null, 'name'),
		);
	}

	private static function player(
		string $name,
		int $rankId,
		?int $level=100,
		?int $aiLevel=null,
		Profession $profession=Profession::Trader,
	): Player {
		return new Player(
			charid: 1,
			name: $name,
			dimension: 5,
			level: $level,
			breed: 'Solitus',
			gender: 'Female',
			profession: $profession,
			ai_level: $aiLevel,
			guild_rank: ['President', 'Advisor'][$rankId],
			guild_rank_id: $rankId,
		);
	}

	private static function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
