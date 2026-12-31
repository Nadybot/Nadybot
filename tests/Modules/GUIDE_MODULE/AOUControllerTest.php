<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\GUIDE_MODULE;

use Amp\Cancellation;
use Amp\Http\Client\{ApplicationInterceptor, DelegateHttpClient, HttpClientBuilder, Request, Response};
use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\{CmdContext, Types\CommandReply};
use Nadybot\Modules\GUIDE_MODULE\AOUController;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use ReflectionProperty;

#[CoversClass(AOUController::class)]
class AOUControllerTest extends TestCase {
	#[Test]
	public function showsAGuide(): void {
		$guide = '<result><section><url>https://www.ao-universe.com/guides/a/b/</url><content>'.
			'<id>5</id><name>Title</name><update>01.02.2025</update><class>All</class>'.
			'<faction>Clan</faction><level>1</level><author>By [b]me[/b]</author>'.
			'<text>[size=18]Loot[/size]&#10;[item]7;8;Sword[/item]</text></content></section></result>';
		$output = $this->render($this->controller()->renderAOUGuide($guide, 5));
		$this->assertStringContainsString('<window id="window1" title="Title">', $output);
		$this->assertStringContainsString('<url href="https://www.ao-universe.com/guides/a/b/">Guide on AO-Universe</url>', $output);
		$this->assertStringContainsString('<dt>Author</dt><dd>By <strong>me</strong></dd>', $output);
		$this->assertStringContainsString("<section title=\"Loot\">\n\t\t<icon id=\"8\"/>\n\t\tSword\n\t</section>", $output);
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

	private function render(Content $content): string {
		return (new AoXmlSerializer())->export(B::document($content), new RenderContext(new ArrayPlaceholderProvider([])));
	}

	private function controller(): AOUController {
		return new class extends AOUController {
			protected function itemAt(int $id): ?AODBEntry {
				return null;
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
