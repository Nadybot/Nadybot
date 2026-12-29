<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\PRIVATE_CHANNEL_MODULE\Migrations;

use Nadybot\Modules\PRIVATE_CHANNEL_MODULE\Migrations\MigrateWelcomeMsgToAoXml;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(MigrateWelcomeMsgToAoXml::class)]
class MigrateWelcomeMsgToAoXmlTest extends TestCase {
	/** @return iterable<string,array{string,string}> */
	public static function messages(): iterable {
		yield 'default' => ['<link>Welcome to <myname></link>!', '<link>Welcome to <myname/></link>!'];
		yield 'colors' => [
			'<green>Hi<end>! Read <link><highlight>this<end></link> & enjoy',
			'<green>Hi</green>! Read <link><strong>this</strong></link> &amp; enjoy',
		];
	}

	#[Test]
	#[DataProvider('messages')]
	public function convertsTheTextAroundTheLink(string $message, string $expected): void {
		$this->assertSame($expected, MigrateWelcomeMsgToAoXml::convert($message));
	}
}
