<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Modules\CONSOLE;

use function Amp\Socket\createSocketPair;

use AO\Markup\Build as B;
use Nadybot\Core\Modules\CONSOLE\SocketCommandReply;
use Nadybot\Core\Safe;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(SocketCommandReply::class)]
class SocketCommandReplyTest extends TestCase {
	use CreatesMarkup;

	#[Test]
	public function stringsAndContentLookTheSame(): void {
		[$client, $server] = createSocketPair();
		$reply = new SocketCommandReply($server);
		$this->setProperties($reply, ['markup' => $this->createMarkup()]);
		$reply->reply(['a <highlight>b<end>', B::text('a ', B::strong('b'))]);
		$server->close();
		$lines = explode("\n", trim((string)$client->read()));
		$this->assertCount(2, $lines);
		$this->assertSame($lines[0], $lines[1]);
		$this->assertStringContainsString('a b', Safe::pregReplace("/\e\[[\d;]*[a-zA-Z]/", '', $lines[0]));
	}
}
