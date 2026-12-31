<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Modules\ALTS;

use Nadybot\Core\Modules\ALTS\AltInfo;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(AltInfo::class)]
class AltInfoTest extends TestCase {
	use CreatesMarkup;

	/** @return iterable<string,array{?bool,string}> */
	public static function names(): iterable {
		yield 'online' => [true, "<a href='user://Nady'>Nady</a>"];
		yield 'offline' => [false, 'Nady'];
		yield 'unknown' => [null, 'Nady'];
	}

	#[Test]
	#[DataProvider('names')]
	public function linksOnlyTheNamesOfOnlineCharacters(?bool $online, string $expected): void {
		$this->assertSame([$expected], $this->createMarkup()->aoml((new AltInfo('Nady'))->formatCharName('Nady', $online)));
	}
}
