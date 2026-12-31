<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RELAY_MODULE;

use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Nadybot\Core\Highway\Parser;
use Nadybot\Core\{LegacyLogger, LoggerWrapper};
use Nadybot\Modules\RELAY_MODULE\Layer\Highway;
use Nadybot\Modules\RELAY_MODULE\{Relay, RelayClients, RelayMessage};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(Highway::class)]
class HighwayTest extends TestCase {
	private const string ROOM = 'bdc964ccbdcfab0857f62ff7104045de8e0649b5';

	/** The packets are what the server really sends */
	#[Test]
	public function itKnowsWhoElseIsInTheRoom(): void {
		$clients = new RelayClients();
		$relay = $this->createStub(Relay::class);
		$relay->name = 'test';
		$relay->clients = $clients;
		$highway = new Highway([self::ROOM]);
		(new \ReflectionProperty(Highway::class, 'logger'))->setValue($highway, new NullLogger());
		LegacyLogger::$loggers['Core/Highway'] ??= new Logger('Core/Highway', [new NullHandler()]);
		(new \ReflectionProperty(Parser::class, 'logger'))->setValue(null, new LoggerWrapper('Core/Highway'));
		$highway->setRelay($relay);
		$receive = static fn (string $packet): RelayMessage => $highway->receive(new RelayMessage(packages: [$packet]));

		$knownWhenReady = null;
		$highway->init(static function () use ($clients, &$knownWhenReady): void {
			$knownWhenReady = $clients->areKnown();
		});
		$this->assertFalse($clients->areKnown());
		$receive('{"type": "room-info", "room": "' . self::ROOM . '", "read-only": false, "extra_info": null, "users": ["a"]}');
		$this->assertTrue($knownWhenReady, 'The protocol starts with the list of the others');
		$clients->setVersions('a', [1, 2]);
		$this->assertSame(2, $clients->commonVersion([1, 2]));

		$receive('{"type": "join", "room": "' . self::ROOM . '", "user": "b"}');
		$this->assertSame(1, $clients->commonVersion([1, 2]));
		$receive('{"type": "leave", "room": "' . self::ROOM . '", "user": "b"}');
		$this->assertSame(2, $clients->commonVersion([1, 2]));

		$message = $receive('{"type":"message","room":"' . self::ROOM . '","user":"a","body":"test"}');
		$this->assertSame(['test'], $message->packages);
		$this->assertSame('a', $message->sender);
	}
}
