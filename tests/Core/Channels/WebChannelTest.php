<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Channels;

use AO\Markup\Build as B;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Nadybot\Core\Channels\WebChannel;
use Nadybot\Core\DBSchema\RouteHopColor;
use Nadybot\Core\Routing\{Character, RoutableEvent, Source};
use Nadybot\Core\{EventManager, LegacyLogger, Markup, MessageHub, SettingManager};
use Nadybot\Modules\WEBSERVER_MODULE\{AOWebChatEvent, WebChatConverter};
use Nadybot\Tests\Core\{CreatesMarkup, CreatesMessageHub};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WebChannel::class)]
class WebChannelTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	private Markup $markup;
	private MessageHub $messageHub;
	private WebChannel $channel;
	private ?AOWebChatEvent $sent = null;

	#[Test]
	public function theWebChatGetsItsXmlAndTheColorWithoutHash(): void {
		$this->messageHub::$colors->push(new RouteHopColor(hop: Source::ORG, text_color: '00FF00'));
		$this->assertTrue($this->channel->receive($this->message(), 'web'));
		$this->assertSame('00FF00', $this->sent?->color);
		$this->assertSame('Nady', $this->sent->sender);
		$this->assertSame(
			"<?xml version='1.0' standalone='yes'?><message><text><strong>Hi</strong> &amp; bye, see <popup ref=\"ao-1\">this</popup>\n"
			. '</text><data><section id="ao-1"><h1>Info</h1>Some <color fg="#000000">text</color>' . "\n"
			. '</section></data></message>',
			$this->sent->message
		);
	}

	#[Test]
	public function withoutAColorItIsEmpty(): void {
		$this->assertTrue($this->channel->receive($this->message(), 'web'));
		$this->assertSame('', $this->sent?->color);
	}

	#[Test]
	public function eventsAndMessagesWithoutSenderAreIgnored(): void {
		$this->assertFalse($this->channel->receive(new RoutableEvent(RoutableEvent::TYPE_EVENT), 'web'));
		$this->assertFalse($this->channel->receive($this->markup->routableMessage(B::text('Hi')), 'web'));
		$this->assertFalse($this->channel->receive(new RoutableEvent(RoutableEvent::TYPE_MESSAGE, char: new Character('Nady', 1)), 'web'));
		$this->assertNull($this->sent);
	}

	protected function setUp(): void {
		$this->markup = $this->createMarkup();
		$this->messageHub = $this->createMessageHub($this->markup);
		$settings = $this->createStub(SettingManager::class);
		$settings->method('getString')->willReturn('');
		LegacyLogger::$loggers['Core/Blob'] ??= new Logger('Core/Blob', [new NullHandler()]);
		$this->register(['settingmanager' => $settings, 'botconfig' => $this->configOf($this->markup), 'markup' => $this->markup]);
		$converter = new WebChatConverter();
		$this->setProperties($converter, [
			'config' => $this->configOf($this->markup),
			'settingManager' => $settings,
			'messageHub' => $this->messageHub,
		]);
		$events = $this->createStub(EventManager::class);
		$events->method('dispatch')->willReturnCallback(function (object $event): bool {
			$this->assertInstanceOf(AOWebChatEvent::class, $event);
			$this->sent = $event;
			return true;
		});
		$this->channel = new WebChannel();
		$this->setProperties($this->channel, [
			'webChatConverter' => $converter,
			'eventManager' => $events,
			'messageHub' => $this->messageHub,
			'markup' => $this->markup,
		]);
	}

	private function message(): RoutableEvent {
		return $this->markup->routableMessage(B::document(
			B::strong('Hi'),
			' & bye, see ',
			B::window('Info')->add(B::p('Some ', B::on('text')))->link('this')
		))->setCharacter(new Character('Nady', 1, 5))->appendPath(new Source(Source::ORG, 'Org'));
	}
}
