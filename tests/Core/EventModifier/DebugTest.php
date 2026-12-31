<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\EventModifier;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\EventModifier\Debug;
use Nadybot\Core\MessageHub;
use Nadybot\Core\Routing\Events\Online;
use Nadybot\Core\Routing\RoutableEvent;
use Nadybot\Core\Types\MessageReceiver;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Debug::class)]
class DebugTest extends TestCase {
	use CreatesMarkup;

	#[Test]
	public function theEventIsSentAsAWindowAndPassedOn(): void {
		$received = null;
		$receiver = $this->createMock(MessageReceiver::class);
		$receiver->expects($this->once())->method('receive')->willReturnCallback(
			static function (RoutableEvent $event, string $destination) use (&$received): bool {
				$received = $event->data;
				return $destination === 'aopriv';
			}
		);
		$hub = $this->createStub(MessageHub::class);
		$hub->method('getReceiver')->willReturn($receiver);
		$debug = new Debug('aopriv');
		$this->setProperties($debug, ['markup' => $this->createMarkup(), 'msgHub' => $hub]);

		$event = new RoutableEvent('message', data: 'a <highlight>b<end>');
		$this->assertSame($event, $debug->modify($event));

		$this->assertInstanceOf(Document::class, $received);
		$xml = (new AoXmlSerializer())->export($received, new RenderContext(new ArrayPlaceholderProvider([])));
		$this->assertStringContainsString('title="Debug message"', $xml);
		$this->assertStringContainsString("\n    \"type\": \"message\"", $xml);
		$this->assertStringContainsString('a &lt;strong&gt;b&lt;/strong&gt;', $xml);
	}

	#[Test]
	public function theMessageOfAnEventIsReadable(): void {
		$received = '';
		$receiver = $this->createMock(MessageReceiver::class);
		$receiver->method('receive')->willReturnCallback(
			static function (RoutableEvent $event) use (&$received): bool {
				$received = $event->data;
				return true;
			}
		);
		$hub = $this->createStub(MessageHub::class);
		$hub->method('getReceiver')->willReturn($receiver);
		$debug = new Debug('aopriv');
		$this->setProperties($debug, ['markup' => $this->createMarkup(), 'msgHub' => $hub]);
		$message = B::document(B::strong('Nady'), ' is online');
		$event = new RoutableEvent(RoutableEvent::TYPE_EVENT, data: new Online(message: $message));
		$debug->modify($event);

		$this->assertInstanceOf(Document::class, $received);
		$xml = (new AoXmlSerializer())->export($received, new RenderContext(new ArrayPlaceholderProvider([])));
		$this->assertStringContainsString('"message": "&lt;strong&gt;Nady&lt;/strong&gt; is online"', $xml);
		$this->assertStringContainsString('"online": true', $xml);
		$this->assertInstanceOf(Online::class, $event->data);
		$this->assertSame($message, $event->data->message);
	}
}
