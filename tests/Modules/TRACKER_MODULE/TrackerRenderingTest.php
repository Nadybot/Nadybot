<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\TRACKER_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\DBSchema\Player;
use Nadybot\Core\Types\{Faction, Profession};
use Nadybot\Modules\ORGLIST_MODULE\Organization;
use Nadybot\Modules\TRACKER_MODULE\{OnlineTrackedUser, TrackedUser, TrackerController, TrackerOnlineOption, TrackerOnlineParser, TrackerOnlineParserException, Tracking};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(TrackerController::class)]
#[CoversClass(TrackerOnlineParser::class)]
class TrackerRenderingTest extends TestCase {
	/** @return iterable<string,array{?string,string}> */
	public static function lastStates(): iterable {
		yield 'logged on' => ['logon', '(<on>logon</on> <datetime value="2027-01-15T08:00:00Z"/>)'];
		yield 'logged off' => ['logoff', '(<off>logoff</off> <datetime value="2027-01-15T08:00:00Z"/>)'];
		yield 'never seen' => [null, '(<grey>None</grey>)'];
	}

	#[Test]
	#[DataProvider('lastStates')]
	public function theTrackListShowsTheLastState(?string $event, string $expected): void {
		$state = isset($event) ? new Tracking(uid: 1, dt: 1_800_000_000, event: $event) : null;
		$this->assertSame(
			"<strong>Nady</strong> {$expected} - [<cmd label=\"remove\">track rem 1</cmd>] [<cmd label=\"history\">track show Nady</cmd>]",
			self::render(TrackerController::renderTrackedUser(self::user(), $state))
		);
	}

	#[Test]
	public function removingAnOrgMemberExplainsHowToRemoveTheOrg(): void {
		$known = self::render(TrackerController::renderOrgMemberRemoved('Nady', 7, new Organization(7, 'Rainbow', faction: Faction::Clan)));
		$this->assertStringContainsString('the whole org <clan>Rainbow</clan> is being tracked', $known);
		$this->assertStringEndsWith('with <strong><symbol/>track remorg 7</strong>.', $known);

		$unknown = self::render(TrackerController::renderOrgMemberRemoved('Nady', 7, null));
		$this->assertStringContainsString('the whole org 7 is being tracked', $unknown);
		$this->assertStringEndsWith('with <strong><symbol/>track remorg 7</strong>.', $unknown);
	}

	#[Test]
	public function foundOrgsCanBeTracked(): void {
		$xml = self::render(TrackerController::formatOrglist(
			new Organization(2, 'Zeta', 5, Faction::Omni),
			new Organization(1, 'Alpha & Co', 3, Faction::Clan),
		));
		$this->assertStringContainsString(
			'Alpha &amp; Co (<clan>Clan</clan>), ID 1 - <strong>3</strong> members [<cmd label="track">track addorg 1</cmd>]',
			$xml
		);
		$this->assertLessThan(strpos($xml, 'Zeta'), strpos($xml, 'Alpha'));
	}

	#[Test]
	public function historyShowsInfoAndEvents(): void {
		$xml = self::render(...TrackerController::renderHistory('Nady', 1, self::user(), true, [
			new Tracking(uid: 1, dt: 1_800_000_000, event: 'logoff'),
		]));
		$this->assertStringContainsString('By <strong>Boss</strong> on', $xml);
		$this->assertStringContainsString('<off>no</off> [<cmd label="unhide">track unhide 1</cmd>]', $xml);
		$this->assertStringContainsString('<off>logoff</off> - <datetime value="2027-01-15T08:00:00Z"/>', $xml);

		$xml = self::render(...TrackerController::renderHistory('Nady', 1, null, false, []));
		$this->assertStringNotContainsString('Added', $xml);
		$this->assertStringContainsString('<on>yes</on> [<cmd label="hide">track hide 1</cmd>]', $xml);
		$this->assertStringContainsString('<strong>Nady</strong> has never logged on.', $xml);
	}

	/** @return iterable<string,array{int,list<string>}> */
	public static function groupings(): iterable {
		yield 'none' => [TrackerController::GROUP_NONE, ['All tracked players (3)']];
		yield 'title level' => [TrackerController::GROUP_TL, ['TL5 (1)', 'TL7 (2)']];
		yield 'faction' => [TrackerController::GROUP_FACTION, ['Clan (2)', 'Omni (1)']];
		yield 'org' => [TrackerController::GROUP_ORG, ['&lt;None&gt; (1)', 'Rainbow (2)']];
	}

	/** @param list<string> $expected */
	#[Test]
	#[DataProvider('groupings')]
	public function onlinePlayersAreGrouped(int $groupBy, array $expected): void {
		$controller = new TrackerController();
		$controller->trackerGroupBy = $groupBy;
		$xml = self::render(...$controller->renderOnlineList(self::players(), false));
		preg_match_all('/<section title="([^"]+)">/', $xml, $matches);
		$this->assertSame($expected, $matches[1]);
	}

	#[Test]
	public function professionGroupsHaveTheIconInTheTitle(): void {
		$controller = new TrackerController();
		$controller->trackerGroupBy = TrackerController::GROUP_PROF;
		$xml = self::render(...$controller->renderOnlineList(self::players(), false));
		$this->assertStringContainsString('<h2><img src="tdb:GFX_GUI_ICON_PROFESSION_10"/> Doctor (2)</h2>', $xml);
		$this->assertStringContainsString('? Unknown (1)', $xml);
		$this->assertSame(1, substr_count($xml, '<img'));
	}

	#[Test]
	public function playerLinesShowOrgAndEditLinks(): void {
		[$nady, , $hidden] = self::players();
		$hidden->hidden = true;
		$controller = new TrackerController();
		$this->assertSame(
			'<img src="tdb:GFX_GUI_ICON_PROFESSION_10"/> <clan>Nady</clan> (220/<green>30</green>, Doc) :: <clan>Rainbow</clan> (President)',
			self::render($controller->renderPlayerLine($nady, TrackerController::GROUP_NONE, false))
		);
		$controller->trackerUseFactionColor = false;
		$xml = self::render($controller->renderPlayerLine($hidden, TrackerController::GROUP_NONE, true));
		$this->assertStringStartsWith('? <strong>Omnius</strong> (150/<green>30</green>, Unknown) [', $xml);
		$this->assertStringEndsWith('[<cmd label="unhide">track unhide 1</cmd>]', $xml);
	}

	#[Test]
	public function filtersAreParsed(): void {
		$options = (new TrackerOnlineParser())->parse('clan doc tl2-4 --edit');
		$this->assertSame(
			['faction', 'profession', 'titleLevelRange', 'edit'],
			array_map(static fn (TrackerOnlineOption $option): string => $option->type, $options)
		);
	}

	#[Test]
	public function invalidFiltersAreNamed(): void {
		$this->expectException(TrackerOnlineParserException::class);
		$this->expectExceptionMessage("'foobar' is not a valid filter criteria.");
		(new TrackerOnlineParser())->parse('clan foobar doc');
	}

	private static function user(): TrackedUser {
		return new TrackedUser(uid: 1, name: 'Nady', added_by: 'Boss', added_dt: 1_800_000_000);
	}

	/** @return array{OnlineTrackedUser,OnlineTrackedUser,OnlineTrackedUser} */
	private static function players(): array {
		return [
			self::player('Nady', 220, Faction::Clan, Profession::Doctor, 'Rainbow'),
			self::player('Anna', 210, Faction::Clan, Profession::Doctor, 'Rainbow'),
			self::player('Omnius', 150, Faction::Omni, null, null),
		];
	}

	private static function player(string $name, int $level, Faction $faction, ?Profession $profession, ?string $org): OnlineTrackedUser {
		return OnlineTrackedUser::fromPlayer(new Player(
			charid: 1,
			name: $name,
			dimension: 5,
			level: $level,
			faction: $faction,
			profession: $profession,
			ai_level: 30,
			guild: $org,
			guild_rank: 'President',
		));
	}

	private static function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
