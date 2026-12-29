<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RELAY_MODULE;

use Nadybot\Modules\RELAY_MODULE\RelayClients;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RelayClients::class)]
class RelayClientsTest extends TestCase {
	#[Test]
	public function withoutKnowingWhoIsThereOnlyVersion1IsSafe(): void {
		$clients = new RelayClients();
		$clients->setVersions('a', [1, 2]);
		$this->assertFalse($clients->areKnown());
		$this->assertSame(1, $clients->commonVersion([1, 2]));

		$clients->expect('one', 'two');
		$clients->setRoom('one', 'a');
		$this->assertFalse($clients->areKnown(), 'The second room is still missing');
		$this->assertSame(1, $clients->commonVersion([1, 2]));

		$clients->setRoom('two');
		$this->assertTrue($clients->areKnown());
		$this->assertSame(2, $clients->commonVersion([1, 2]));
	}

	#[Test]
	public function theVersionFollowsWhoIsInTheRelay(): void {
		$clients = new RelayClients();
		$clients->setRoom('room', 'a');
		$this->assertSame(1, $clients->commonVersion([1, 2]), 'Nothing announced yet');
		$clients->setVersions('a', [1, 2, 3]);
		$this->assertSame(2, $clients->commonVersion([1, 2]));

		$clients->join('old', 'room');
		$this->assertSame(1, $clients->commonVersion([1, 2]));
		$clients->setName('old', 'Oldbot');
		$clients->join('b', 'room');
		$this->assertSame(['Oldbot', null], $clients->withoutVersion(2));

		$clients->leave('old', 'room');
		$clients->setVersions('b', [1, 2]);
		$this->assertSame(2, $clients->commonVersion([1, 2]));
		$this->assertSame([], $clients->withoutVersion(2));
	}

	#[Test]
	public function whoComesBackHasToAnnounceItsVersionsAgain(): void {
		$clients = new RelayClients();
		$clients->setRoom('one', 'a');
		$clients->setRoom('two', 'a');
		$clients->setVersions('a', [1, 2]);
		$clients->leave('a', 'one');
		$this->assertSame(2, $clients->commonVersion([1, 2]), 'Still in the other room');
		$clients->leave('a', 'two');
		$clients->join('a', 'two');
		$this->assertSame(1, $clients->commonVersion([1, 2]));
	}

	#[Test]
	public function withoutACommonVersionItIsVersion1(): void {
		$clients = new RelayClients();
		$clients->setRoom('room', 'a');
		$clients->setVersions('a', [3]);
		$this->assertSame(1, $clients->commonVersion([1, 2]));
	}
}
