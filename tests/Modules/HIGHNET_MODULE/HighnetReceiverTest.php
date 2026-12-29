<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\HIGHNET_MODULE;

use AO\Markup\Build as B;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Nadybot\Core\Routing\RoutableEvent;
use Nadybot\Core\{LegacyLogger, Markup, SettingManager};
use Nadybot\Modules\HIGHNET_MODULE\{HighnetChannel, HighnetController, HighnetReceiver};
use Nadybot\Tests\Core\{CreatesMarkup, CreatesMessageHub};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** What is sent to Highnet must not change, because other bots parse it */
#[CoversClass(HighnetReceiver::class)]
#[CoversClass(HighnetChannel::class)]
class HighnetReceiverTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	private Markup $markup;
	private HighnetController $controller;

	/** @var list<array{string,string}> */
	private array $sent = [];

	#[Test]
	public function thePrefixSelectsTheChannel(): void {
		$receiver = new HighnetReceiver();
		$this->setProperties($receiver, ['logger' => new NullLogger(), 'highnetController' => $this->controller, 'markup' => $this->markup]);
		$message = B::text('.pvm LFM ', B::strong('Pande'), ' & more');
		$this->assertTrue($receiver->receive($this->markup->routableMessage($message), 'highnet'));
		$this->assertSame([['PVM', 'LFM <highlight>Pande<end> &amp; more']], $this->sent);

		foreach ([B::text('pvm x'), B::text('.nothing x'), B::text('.pvm')] as $ignored) {
			$this->assertFalse($receiver->receive($this->markup->routableMessage($ignored), 'highnet'));
		}
		$this->assertFalse($receiver->receive(new RoutableEvent(RoutableEvent::TYPE_EVENT), 'highnet'));
		$this->assertCount(1, $this->sent);
	}

	#[Test]
	public function aChannelSendsTheWholeMessage(): void {
		$channel = new HighnetChannel('PVM');
		$this->setProperties($channel, ['highnetController' => $this->controller, 'markup' => $this->markup]);
		$message = B::text('LFM ', B::strong('Pande'), ' & more');
		$this->assertTrue($channel->receive($this->markup->routableMessage($message), 'PVM'));
		$this->assertSame([['PVM', 'LFM <highlight>Pande<end> &amp; more']], $this->sent);
		$this->assertFalse($channel->receive(new RoutableEvent(RoutableEvent::TYPE_EVENT), 'PVM'));
	}

	protected function setUp(): void {
		$this->markup = $this->createMarkup();
		LegacyLogger::$loggers['Core/Blob'] ??= new Logger('Core/Blob', [new NullHandler()]);
		$this->register(['settingmanager' => $this->createStub(SettingManager::class), 'markup' => $this->markup]);
		$this->controller = $this->createStub(HighnetController::class);
		$this->controller->highnetEnabled = true;
		$this->controller->highnetPrefix = '.';
		$this->controller->method('handleIncoming')->willReturnCallback(
			function (RoutableEvent $event, string $channel, string $message): bool {
				$this->sent []= [$channel, $message];
				return true;
			}
		);
	}
}
