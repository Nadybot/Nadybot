<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\EventModifier;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\EventModifier\Debug;
use Nadybot\Core\MessageHub;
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
}
