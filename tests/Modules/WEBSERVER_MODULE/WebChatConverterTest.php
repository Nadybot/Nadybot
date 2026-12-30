<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\WEBSERVER_MODULE;

use DOMDocument;
use Nadybot\Core\{CommandText, Markup, SettingManager};
use Nadybot\Modules\WEBSERVER_MODULE\WebChatConverter;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WebChatConverter::class)]
class WebChatConverterTest extends TestCase {
	use CreatesMarkup;

	/** @return iterable<string,array{string}> */
	public static function commandLinks(): iterable {
		yield 'command of the bot' => ["<a href='chatcmd:///tell <myname> calc 1 &lt; 2 &amp; 3'>x</a>"];
		yield 'any command' => ["<a href='chatcmd:///calc 1 &lt; 2 &amp; 3'>x</a>"];
	}

	/** The UI sends the attribute back when someone clicks, and the bot escapes it */
	#[Test]
	#[DataProvider('commandLinks')]
	public function commandsAreEscapedOnce(string $bbml): void {
		$xml = new DOMDocument();
		$this->assertTrue($xml->loadXML($this->converter()->convertMessage($bbml)));
		$command = $xml->getElementsByTagName('command')->item(0)?->getAttribute('cmd');
		$this->assertSame('calc 1 < 2 & 3', $command);
		$this->assertSame('calc 1 &lt; 2 &amp; 3', CommandText::fromPlainWithItems($command));
	}

	#[Test]
	public function typedTagsAreShownAsText(): void {
		$content = CommandText::toContent(CommandText::fromPlainWithItems('<red>x</red> <3 <a href="itemref://1/2/3">A & B</a>'));
		$xml = new DOMDocument();
		$this->assertTrue($xml->loadXML($this->converter()->convertMessage($this->createMarkup()->bbml($content)[0])));
		$this->assertSame('<red>x</red> <3 A & B', trim($xml->textContent));
		$this->assertSame('2', $xml->getElementsByTagName('item')->item(0)?->getAttribute('highid'));
	}

	private function converter(): WebChatConverter {
		$config = (new \ReflectionProperty(Markup::class, 'config'))->getValue($this->createMarkup());
		$converter = new WebChatConverter();
		$this->setProperties($converter, [
			'settingManager' => $this->createStub(SettingManager::class),
			'config' => $config,
		]);
		return $converter;
	}
}
