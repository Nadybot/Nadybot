<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\MASSMSG_MODULE;

use AO\Markup\{Build as B, Content};
use Nadybot\Core\Routing\Events\Online;
use Nadybot\Core\Routing\RoutableEvent;
use Nadybot\Core\Types\MessageReceiver;
use Nadybot\Core\{Markup, Nadybot};
use Nadybot\Modules\MASSMSG_MODULE\{MassInviteReceiver, MassMsgController, MassMsgReceiver};
use Nadybot\Tests\Core\{CreatesMarkup, CreatesMessageHub};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;

#[CoversClass(MassMsgReceiver::class)]
#[CoversClass(MassInviteReceiver::class)]
class MassReceiverTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	/** @return iterable<string,array{MessageReceiver}> */
	public static function receivers(): iterable {
		yield 'message' => [new MassMsgReceiver()];
		yield 'invite' => [new MassInviteReceiver()];
	}

	#[Test]
	#[DataProvider('receivers')]
	public function messagesAndEventsAreSentAsMassTells(MessageReceiver $receiver): void {
		$markup = $this->createMarkup();
		$this->register(['markup' => $markup]);
		$tells = [];
		$bot = $this->createStub(Nadybot::class);
		$bot->method('sendMassTell')->willReturnCallback(static function (string|Content $message) use (&$tells, $markup): void {
			$tells []= $markup->filterText($message);
		});
		$controller = $this->createStub(MassMsgController::class);
		$controller->method('massMsgRateLimitCheck')->willReturn(null);
		$controller->method('massMessageColor')->willReturn('#FF0000');
		$controller->method('getMassMsgOptInOutLink')->willReturn(B::text('[Preferences]'));
		$controller->method('massCallback')->willReturnCallback(static function (array $callbacks): array {
			$callbacks[MassMsgController::PREF_MSGS]('Nady');
			return [];
		});
		$this->setProperties($receiver, ['chatBot' => $bot, 'massMsgCtrl' => $controller]);

		$this->assertFalse($receiver->receive(new RoutableEvent(RoutableEvent::TYPE_EVENT, data: new Online()), 'x'));
		$this->assertTrue($receiver->receive($markup->routableMessage(B::text(B::strong('Raid'), ' now')), 'x'));
		$this->assertTrue($receiver->receive(
			new RoutableEvent(RoutableEvent::TYPE_EVENT, data: new Online(message: B::document('Nady is on'))),
			'x'
		));
		EventLoop::run();
		$this->assertSame([
			'<color value="#FF0000"><strong>Raid</strong> now</color> :: [Preferences]',
			'<color value="#FF0000">Nady is on</color> :: [Preferences]',
		], $tells);
	}
}
