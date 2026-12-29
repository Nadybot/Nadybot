<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\GUIDE_MODULE;

use Amp\Cancellation;
use Amp\Http\Client\{ApplicationInterceptor, DelegateHttpClient, HttpClientBuilder, Request, Response};
use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\{CmdContext, Types\CommandReply};
use Nadybot\Modules\GUIDE_MODULE\AOUController;
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use ReflectionProperty;

#[CoversClass(AOUController::class)]
class AOUControllerTest extends TestCase {
	#[Test]
	public function convertsTheVocabularyOfTheAouGuideText(): void {
		$aou = $this->controller();
		$this->assertSame(
			'<strong>bold and </strong><strong><i>italic</i></strong>'.
				"\n".'<url href="https://www.ao-universe.com">Guide</url> | a sizea tag',
			$this->render($aou->processInput(
				'[b]bold and [i]italic[/i][/b][br][url=https://www.ao-universe.com]Guide[/url][cttd][size=20]a size[/size][unknown]a tag[/unknown]'
			)),
		);
	}

	#[Test]
	public function separatesParagraphsAtEmptyLines(): void {
		$aou = $this->controller();
		$this->assertSame(
			"first\n\nsecond",
			$this->render($aou->processInput("first\n\nsecond")),
		);
	}

	#[Test]
	public function joinsConsecutiveLinesOfAParagraph(): void {
		$aou = $this->controller();
		$this->assertSame(
			"+ first\nsecond",
			$this->render($aou->processInput("[ts_ts]first\nsecond")),
		);
	}

	#[Test]
	public function centersParagraphs(): void {
		$aou = $this->controller();
		$this->assertSame(
			"<center>\n\tcentered\n</center>",
			$this->render($aou->processInput('[center]centered[/center]')),
		);
	}

	#[Test]
	public function replacesWaypointsWithWaypointLinks(): void {
		$aou = $this->controller();
		$this->assertSame(
			'<waypoint x="952" y="1843" pf="4542">TC (952.0x1842.8)</waypoint>',
			$this->render($aou->processInput(
				'[waypoint x=952.0 y=1842.8 pf=4542]TC[/waypoint]'
			)),
		);
	}

	#[Test]
	public function incompleteWaypointsStayText(): void {
		$aou = $this->controller();
		$this->assertSame(
			'nowhere',
			$this->render($aou->processInput('[waypoint x=1 pf=3]nowhere[/waypoint]')),
		);
	}

	#[Test]
	public function replacesLocalLinksAndGuideLinks(): void {
		$aou = $this->controller();
		$this->assertSame(
			'<cmd label="Home">aou 616</cmd><url href="https://example.com">External</url>',
			$this->render($aou->processInput(
				'[localurl=main.php?site=knowledge&mid=8&pid=616]Home[/localurl]'.
				'[url=https://example.com]External[/url]'
			)),
		);
	}

	#[Test]
	public function imagesStayPlaceholdersAndUnmatchedTagsAreDropped(): void {
		$aou = $this->controller();
		$this->assertSame(
			'-image- a picture',
			$this->render($aou->processInput('[img]https://example.com/pic[/img] a picture')),
		);
	}

	#[Test]
	public function decodesTheEntitiesOfTheAouText(): void {
		$aou = $this->controller();
		$this->assertSame(
			"Tom &amp; Jerry's",
			$this->render($aou->processInput('Tom &amp; Jerry&#39;s')),
		);
	}

	#[Test]
	public function itemsBecomeLinksAndUnknownItemsStayTheId(): void {
		$aou = $this->controller(item: self::screwdriver(), knownId: 2_342);
		$this->assertSame(
			'<item id="2342/2343" ql="10" icon="41157">Screwdriver</item>654321',
			$this->render($aou->processInput('[item]2342[/item][itemicon]654321[/itemicon]')),
		);
	}

	#[Test]
	public function theItemNameIsTextAndTheIconIconOnly(): void {
		$item = self::screwdriver();
		$this->assertSame(
			'<item id="2342/2343" ql="10" icon="41157" show="text">Screwdriver</item>'.
				'<item id="2342/2343" ql="10" icon="41157" show="icon">Screwdriver</item>',
			$this->render([
				AOUController::itemContent('itemname', $item),
				AOUController::itemContent('itemicon', $item),
			]),
		);
	}

	#[Test]
	public function processInlineWritesSingleLineContent(): void {
		$aou = $this->controller();
		$this->assertSame(
			"The <strong>author</strong>&amp;'s name",
			$this->render($aou->processInline("The [b]author[/b]&amp;'s name")),
		);
	}

	#[Test]
	public function centersParagraphsAfterSeveralEmptyLines(): void {
		$this->assertSame(
			"text\n\n<center>\n\tTitle\n</center>\n\nmore",
			$this->render($this->controller()->processInput("text\n\n\n\n[center]Title[/center]\nmore")),
		);
	}

	#[Test]
	public function endsTheCenteringBeforeSeveralEmptyLines(): void {
		$this->assertSame(
			"<center>\n\tTitle\n</center>\n\ntext",
			$this->render($this->controller()->processInput("[center]Title\n\n\n[/center]text")),
		);
	}

	/** @return iterable<string,array{int,string}> */
	public static function brokenGuides(): iterable {
		yield 'empty' => [200, ''];
		yield 'no XML' => [200, '<html><p>Maintenance</html>'];
		yield 'server error' => [503, '<guide/>'];
	}

	/** A broken answer is reported once, and neither cached nor shown */
	#[Test]
	#[DataProvider('brokenGuides')]
	public function reportsAGuideItCannotFetch(int $status, string $body): void {
		$cache = $this->createMock(CacheInterface::class);
		$cache->method('get')->willReturn(null);
		$cache->expects($this->never())->method('set');
		$sendto = $this->createMock(CommandReply::class);
		$sendto->expects($this->once())->method('reply');

		$interceptor = new class ($status, $body) implements ApplicationInterceptor {
			public function __construct(private readonly int $status, private readonly string $body) {
			}

			public function request(Request $request, Cancellation $cancellation, DelegateHttpClient $httpClient): Response {
				return new Response('1.1', $this->status, null, [], $this->body, $request);
			}
		};
		$aou = $this->controller();
		(new ReflectionProperty(AOUController::class, 'cache'))->setValue($aou, $cache);
		(new ReflectionProperty(AOUController::class, 'builder'))->setValue($aou, (new HttpClientBuilder())->intercept($interceptor));

		$aou->aouView(self::commandContext($sendto), 1);
	}

	/** A made-up AODBEntry for [item] replacements */
	private static function screwdriver(): AODBEntry {
		return new AODBEntry(
			lowid: 2_342,
			highid: 2_343,
			lowql: 1,
			highql: 10,
			name: 'Screwdriver',
			icon: 41_157,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Misc,
			froob_friendly: true,
			properties: 0,
		);
	}

	/**
	 * Render content as AoXML, the pieces of an array in one document
	 *
	 * @param \AO\Markup\Content|array<int, \AO\Markup\Content> $content
	 */
	private function render(\AO\Markup\Content|array $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$document = is_array($content) ? B::document(...$content) : B::document($content);
		return trim((new AoXmlSerializer())->export($document, $context));
	}

	private function controller(?AODBEntry $item=null, ?int $knownId=null): AOUController {
		return new class ($item, $knownId) extends AOUController {
			public function __construct(
				private readonly ?AODBEntry $testItem,
				private readonly ?int $knownId,
			) {
			}

			protected function itemAt(int $id): ?AODBEntry {
				return $this->knownId === $id ? $this->testItem : null;
			}
		};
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
