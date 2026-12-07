<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\GUILD_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Modules\PLAYER_LOOKUP\Guild;
use Nadybot\Core\Types\{CommandReply, Faction, Government};
use Nadybot\Modules\GUILD_MODULE\GuildRankController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(GuildRankController::class)]
class GuildRankControllerTest extends TestCase {
	#[Test]
	public function listsTheRanksOfTheGovernment(): void {
		$reply = $this->replyCollector();
		(new GuildRankController())->displayGuildRanks(new Guild(1, 'Troet', Faction::Clan, Government::Monarchy), $reply);
		$this->assertSame(
			<<<'AOXML'
				<popup window="window1">Ranks of Monarchy (3)</popup>

				<window id="window1" title="Ranks of Monarchy (3)">
					<section title="Org ranks of Monarchy">
						<dl>
							<dt>0</dt><dd>Monarch</dd>
							<dt>1</dt><dd>Counsil</dd>
							<dt>2</dt><dd>Follower</dd>
						</dl>
					</section>
				</window>
				AOXML,
			$this->render($reply->replies),
		);
	}

	#[Test]
	public function refusesAnUnknownGuild(): void {
		$reply = $this->replyCollector();
		(new GuildRankController())->displayGuildRanks(null, $reply);
		$this->assertSame(
			"<error>This org's governing form cannot be determined.</error>",
			$this->render($reply->replies),
		);
	}

	/** @return CommandReply&object{replies:list<string|Content|list<string|Content>>} */
	private function replyCollector(): CommandReply {
		return new class () implements CommandReply {
			/** @var list<string|Content|list<string|Content>> */
			public array $replies = [];

			public function reply(string|array|Content $msg): void {
				$this->replies []= $msg;
			}
		};
	}

	/** @param list<string|Content|list<string|Content>> $replies */
	private function render(array $replies): string {
		$this->assertCount(1, $replies);
		$this->assertInstanceOf(Content::class, $replies[0]);
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($replies[0]), $context));
	}
}
