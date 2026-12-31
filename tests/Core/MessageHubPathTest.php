<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\Channels\DiscordRouting;
use Nadybot\Core\DBSchema\{RouteHopColor, RouteHopFormat};
use Nadybot\Core\{Markup, MessageHub, SettingManager};
use Nadybot\Core\Routing\{Character, RoutableEvent, Source};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(MessageHub::class)]
class MessageHubPathTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	private Markup $markup;

	/** @return iterable<string,array{list<Source>,?array{string,int},?string}> */
	public static function paths(): iterable {
		$org = new Source(Source::ORG, 'A & B', dimension: 5);
		$nady = ['Nady', 5];
		yield 'org' => [[$org], $nady, '[A &amp; B] <char>Nady</char>:'];
		yield 'guest' => [[$org, new Source(Source::PRIV, 'Bot', dimension: 5)], $nady, '[A &amp; B] [Guest] <char>Nady</char>:'];
		yield 'no sender' => [[$org], null, '[A &amp; B]'];
		yield 'other dimension' => [[$org], ['Nady', 6], '[A &amp; B] Nady@RK19:'];
		yield 'not from the game' => [[new Source(Source::DISCORD_PRIV, 'chat', dimension: 5)], $nady, '[chat] Nady:'];
		yield 'tell' => [[new Source(Source::TELL, 'Nady', dimension: 5)], $nady, '[Nady]'];
		yield 'no path' => [[], $nady, 'Nady:'];
		yield 'nothing' => [[], null, null];
	}

	/**
	 * @param list<Source>       $path
	 * @param ?array{string,int} $sender Name and dimension
	 */
	#[Test]
	#[DataProvider('paths')]
	public function thePathShowsHopsAndSender(array $path, ?array $sender, ?string $expected): void {
		$char = isset($sender) ? new Character($sender[0], 1, $sender[1]) : null;
		$this->assertSame($expected, $this->render($this->createMessageHub($this->markup), $path, $char));
	}

	#[Test]
	public function hopsHaveTheirColorAndFormat(): void {
		$hub = $this->createMessageHub($this->markup);
		$hub::$colors->push(new RouteHopColor(hop: Source::ORG, tag_color: 'FF0000'));
		Source::$format->push(new RouteHopFormat(hop: Source::ORG, format: 'Org:%s'));
		$path = [new Source(Source::ORG, 'Foo', dimension: 5)];
		$this->assertSame('<color value="#FF0000">[Org:Foo]</color>', $this->render($hub, $path, null));
		$event = new RoutableEvent(RoutableEvent::TYPE_MESSAGE, path: $path);
		$this->assertSame('[Org:Foo]', $this->markup->plain($hub->renderPath($event, '*', false) ?? ''));
		$this->assertStringNotContainsString('color', $this->markup->filterText($hub->renderPath($event, '*', false) ?? ''));
	}

	#[Test]
	public function discordHighlightsTheWholeNameInsteadOfLinkingIt(): void {
		$routing = new DiscordRouting();
		$this->setProperties($routing, ['messageHub' => $this->createMessageHub($this->markup, '{char} (Main)')]);
		$event = new RoutableEvent(RoutableEvent::TYPE_MESSAGE, path: [new Source(Source::ORG, 'Foo')], char: new Character('Nady', 1, 5));
		$path = (new \ReflectionMethod($routing, 'renderPath'))->invoke($routing, $event, '*');
		$this->assertInstanceOf(InlineContent::class, $path);
		$this->assertSame('[Foo] <strong>Nady (Main)</strong>:', $this->markup->filterText($path));
	}

	#[Test]
	public function hiddenHopsAreLeftOut(): void {
		$hub = $this->createMessageHub($this->markup);
		Source::$format->push(new RouteHopFormat(hop: Source::ORG, render: false));
		$this->assertNull($this->render($hub, [new Source(Source::ORG, 'Foo', dimension: 5)], null));
	}

	#[Test]
	public function thePathIsOnTheFirstLineOfAnyMessage(): void {
		$hub = $this->createMessageHub($this->markup);
		$path = $hub->renderPath(
			new RoutableEvent(RoutableEvent::TYPE_MESSAGE, path: [new Source(Source::ORG, 'Org', dimension: 5)], char: new Character('Nady', 1, 5)),
			'*'
		);
		$this->assertNotNull($path);
		$literal = '<a href="text://<font color=#FFFF00>T</font>' . "\n\nx" . '">pop</a>';
		$this->assertSame(
			["[Org] <a href='user://Nady'>Nady</a>: Foreign: {$literal}"],
			$this->markup->aoml(B::prepend($this->markup->importExternal("Foreign: {$literal}"), $path, ' '))
		);
		$tinted = B::tint($this->markup->importBbml("a  b\n<tab>c"), '#00FF00');
		$this->assertSame(
			["[Org] <a href='user://Nady'>Nady</a>: <font color=#00FF00>a  b</font>\n<font color=#00FF00>    c</font>"],
			$this->markup->aoml(B::prepend($tinted, $path, ' '))
		);
	}

	/** @return iterable<string,array{?array{string,string},bool,?string}> Hop, whether it has a sender, color */
	public static function textColors(): iterable {
		$org = [Source::ORG, 'Org'];
		yield 'color of the hop' => [$org, true, '#00FF00'];
		yield 'no color for the hop' => [[Source::PRIV, 'Bot'], true, null];
		yield 'nobody sent it' => [$org, false, '#89D2E8'];
		yield 'system messages use the color of the hop' => [[Source::SYSTEM, 'gmi'], false, null];
		yield 'no path' => [null, false, null];
	}

	/** @param ?array{string,string} $hop */
	#[Test]
	#[DataProvider('textColors')]
	public function theTextColorIsAPlainColor(?array $hop, bool $hasSender, ?string $expected): void {
		$hub = $this->createMessageHub($this->markup);
		$settings = $this->createStub(SettingManager::class);
		$settings->method('getString')->willReturn("<font color='#89D2E8'>");
		$this->setProperties($hub, ['settingManager' => $settings]);
		$hub::$colors->push(new RouteHopColor(hop: Source::ORG, text_color: '00FF00'));
		$path = isset($hop) ? [new Source(...$hop)] : [];
		$event = new RoutableEvent(RoutableEvent::TYPE_MESSAGE, path: $path, char: $hasSender ? new Character('Nady', 1) : null);
		$this->assertSame($expected, $hub->getTextColor($event, '*'));
	}

	#[Test]
	public function aBrokenSystemColorIsNoColor(): void {
		$hub = $this->createMessageHub($this->markup);
		$settings = $this->createStub(SettingManager::class);
		$settings->method('getString')->willReturn('');
		$this->setProperties($hub, ['settingManager' => $settings]);
		$event = new RoutableEvent(RoutableEvent::TYPE_MESSAGE, path: [new Source(Source::ORG, 'Org')]);
		$this->assertNull($hub->getTextColor($event, '*'));
	}

	protected function setUp(): void {
		$this->markup = $this->createMarkup();
		$this->register(['botconfig' => $this->configOf($this->markup)]);
	}

	/** @param list<Source> $path */
	private function render(MessageHub $hub, array $path, ?Character $char): ?string {
		$rendered = $hub->renderPath(new RoutableEvent(RoutableEvent::TYPE_MESSAGE, path: $path, char: $char), '*');
		return isset($rendered) ? $this->markup->filterText($rendered) : null;
	}
}
