<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\DEV_MODULE;

use Nadybot\Modules\DEV_MODULE\{DevController, HttpRequestController};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(DevController::class)]
#[CoversClass(HttpRequestController::class)]
class DevFormattingTest extends TestCase {
	/** @return iterable<string,array{string,string}> */
	public static function bodies(): iterable {
		yield 'json is laid out' => ['{"a":"b/c"}', "{\n    \"a\": \"b/c\"\n}"];
		yield 'text stays' => ["<b>a</b>\r\n  b", "<b>a</b>\n  b"];
		yield 'long lines are wrapped' => [str_repeat('a', 501), implode("\n", str_split(str_repeat('a', 501), 75))];
		yield 'invalid UTF-8 is replaced' => ["a\xFFb", 'a?b'];
	}

	#[Test]
	#[DataProvider('bodies')]
	public function bodiesAreReadable(string $body, string $expected): void {
		$this->assertSame($expected, HttpRequestController::formatBody($body));
	}

	#[Test]
	public function regexesHaveTheirModifiersInFrontAndNoGroupNames(): void {
		$this->assertSame('(?is)  ^bio (.+)$', DevController::readableRegex('/^bio (?<item>.+)$/is'));
		$this->assertSame('bio', DevController::readableRegex('bio'));
	}
}
