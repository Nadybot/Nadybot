<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Routing;

use AO\Markup\Build as B;
use Nadybot\Core\Routing\Events\Base;
use Nadybot\Core\Routing\{RoutableEvent, RoutableMessage};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(RoutableEvent::class)]
class RoutableEventTest extends TestCase {
	#[Test]
	public function cloningCopiesTheEventData(): void {
		$original = B::document('original');
		$event = new RoutableEvent(
			type: RoutableEvent::TYPE_EVENT,
			data: new Base(type: 'test', message: $original),
		);
		$clone = clone $event;
		$this->assertInstanceOf(Base::class, $clone->data);
		$clone->data->message = B::document('changed');

		$this->assertInstanceOf(Base::class, $event->data);
		$this->assertSame($original, $event->data->message);
	}

	#[Test]
	public function cloningCopiesObjectData(): void {
		$data = new stdClass();
		$data->message = 'original';
		$event = new RoutableEvent(type: RoutableEvent::TYPE_EVENT, data: $data);
		$clone = clone $event;
		$this->assertNotSame($data, $clone->data);
	}

	#[Test]
	public function cloningKeepsDocuments(): void {
		$document = B::document('Hello');
		$message = new RoutableMessage($document);
		$this->assertSame($document, (clone $message)->getData());
	}
}
