<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\GUILD_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\{Collection, DBSchema\Player};
use Nadybot\Core\Modules\PLAYER_LOOKUP\Guild;
use Nadybot\Core\Types\{Faction, Government, Profession};
use Nadybot\Modules\GUILD_MODULE\GuildController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(GuildController::class)]
class GuildControllerTest extends TestCase {
	#[Test]
	public function rendersTheOrgStatistics(): void {
		$members = new Collection([
			new Player(1, 'Nady', 5, level: 220, breed: 'Opifex', gender: 'Female', profession: Profession::Agent),
			new Player(2, 'Nadya', 5, level: 100, breed: 'Opifex', gender: 'Male', profession: Profession::Doctor),
			new Player(3, 'Nadyb', 5, level: 15, breed: 'Solitus', gender: 'Female', profession: Profession::Agent),
		]);
		$this->assertSame(
			<<<'AOXML'
				<section title="Troet">
					<dl>
						<dt>Faction</dt><dd><clan>Clan</clan></dd>
						<dt>Government</dt><dd>Monarchy</dd>
						<dt>Members</dt><dd>3</dd>
						<dt>Min level</dt><dd>15</dd>
						<dt>Avg level</dt><dd>112</dd>
						<dt>Max level</dt><dd>220</dd>
					</dl>
				</section>

				<section title="Numbers by breed">
					<table>
						<tr><td align="right">67 %</td><td><strong>Opifex</strong>: 2 members, level 100 / <strong>160</strong> / 220</td></tr>
						<tr><td align="right">33 %</td><td><strong>Solitus</strong>: 1 member, level 15 / <strong>15</strong> / 15</td></tr>
					</table>
				</section>

				<section title="Numbers by profession">
					<table>
						<tr><td align="right">67 %</td><td><strong>Agent</strong>: 2 members, level 15 / <strong>118</strong> / 220</td></tr>
						<tr><td align="right">33 %</td><td><strong>Doctor</strong>: 1 member, level 100 / <strong>100</strong> / 100</td></tr>
					</table>
				</section>

				<section title="Numbers by gender">
					<table>
						<tr><td align="right">67 %</td><td><strong>Female</strong>: 2 members, level 15 / <strong>118</strong> / 220</td></tr>
						<tr><td align="right">33 %</td><td><strong>Male</strong>: 1 member, level 100 / <strong>100</strong> / 100</td></tr>
					</table>
				</section>

				<section title="Numbers by title level">
					<table>
						<tr><td align="right">33 %</td><td><strong>TL 2</strong>: 1 member, level 15 / <strong>15</strong> / 15</td></tr>
						<tr><td align="right">33 %</td><td><strong>TL 4</strong>: 1 member, level 100 / <strong>100</strong> / 100</td></tr>
						<tr><td align="right">33 %</td><td><strong>TL 7</strong>: 1 member, level 220 / <strong>220</strong> / 220</td></tr>
					</table>
				</section>
				AOXML,
			$this->render(...$this->orgStats(new Guild(1, 'Troet', Faction::Clan, Government::Monarchy), 'Troet', $members)),
		);
	}

	#[Test]
	public function leavesOutFactionAndGovernmentWithoutOrgData(): void {
		$members = new Collection([new Player(1, 'Nady', 5, level: 220, breed: 'Opifex', gender: 'Female', profession: Profession::Agent)]);
		$sections = $this->orgStats(null, 'Troet', $members);
		$this->assertCount(5, $sections);
		$first = $this->render($sections[0]);
		$this->assertStringNotContainsString('Faction', $first);
		$this->assertStringContainsString('<dt>Members</dt><dd>1</dd>', $first);
	}

	/**
	 * @param Collection<int,Player> $members
	 *
	 * @return list<Content>
	 */
	private function orgStats(?Guild $guild, string $name, Collection $members): array {
		$sections = (new ReflectionMethod(GuildController::class, 'orgStats'))->invoke(null, $guild, $name, $members);
		$this->assertIsArray($sections);
		$result = [];
		foreach ($sections as $section) {
			$this->assertInstanceOf(Content::class, $section);
			$result []= $section;
		}
		return $result;
	}

	private function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
