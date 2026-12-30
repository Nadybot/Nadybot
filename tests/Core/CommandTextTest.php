<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use Nadybot\Core\{CommandText, Markup\StoredText};
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use PHPUnit\Framework\TestCase;

final class CommandTextTest extends TestCase {
	/** @return iterable<string,array{string,string,string}> The command, its readable text, and its content as AoXML */
	public static function typedTexts(): iterable {
		yield 'plain text' => ['raid tonight', 'raid tonight', 'raid tonight'];
		yield 'escaped characters' => ["a &lt; b &amp; it's", "a < b & it's", "a &lt; b &amp; it's"];
		yield 'raw characters, e.g. from the web chat' => ["a < b & it's", "a < b & it's", "a &lt; b &amp; it's"];
		yield 'a typed tag' => ['&lt;red&gt;x&lt;/red&gt;', '<red>x</red>', '&lt;red&gt;x&lt;/red&gt;'];
		yield 'a raw tag' => ['<red>x</red>', '<red>x</red>', '&lt;red&gt;x&lt;/red&gt;'];
		yield 'a typed entity' => ['&amp;lt;', '&lt;', '&amp;lt;'];
		yield 'a typed command link' => [
			'&lt;a href="chatcmd:///tell Bot !x"&gt;here&lt;/a&gt;',
			'<a href="chatcmd:///tell Bot !x">here</a>',
			'&lt;a href="chatcmd:///tell Bot !x"&gt;here&lt;/a&gt;',
		];
		yield 'a raw command link' => [
			'<a href="chatcmd:///tell Bot !x">here</a>',
			'<a href="chatcmd:///tell Bot !x">here</a>',
			'&lt;a href="chatcmd:///tell Bot !x"&gt;here&lt;/a&gt;',
		];
		yield 'items between text' => [
			'WTB <a href="itemref://1/2/300">Tara &amp; Pande</a> &lt;3 <a href=\'itemref://4/4/1\'>B</a>!',
			'WTB Tara & Pande <3 B!',
			'WTB <item id="1/2" ql="300">Tara &amp; Pande</item> &lt;3 <item id="4" ql="1">B</item>!',
		];
		yield 'an item in a command link' => [
			'<a href=itemref://1/2/3>Ring</a>',
			'Ring',
			'<item id="1/2" ql="3">Ring</item>',
		];
		yield 'the same item twice' => [
			'<a href=itemref://1/2/3>A</a><a href=itemref://1/2/3>A</a>',
			'AA',
			'<item id="1/2" ql="3">A</item><item id="1/2" ql="3">A</item>',
		];
		yield 'lines' => ["a\nb", "a\nb", "a\nb"];
		yield 'nothing' => ['', '', ''];
	}

	#[Test]
	#[DataProvider('typedTexts')]
	public function readsCommands(string $command, string $plain, string $aoxml): void {
		$this->assertSame($plain, CommandText::toPlain($command));
		$this->assertSame($aoxml, StoredText::fromContent(CommandText::toContent($command)));
	}

	/** @return iterable<string,array{string,string}> The text from the web UI, and the command */
	public static function webTexts(): iterable {
		yield 'plain text' => ["it's a \"raid\"", "it's a \"raid\""];
		yield 'markup' => ['<red>a & b</red> &lt;', '&lt;red&gt;a &amp; b&lt;/red&gt; &amp;lt;'];
		yield 'a command link' => ['<a href="chatcmd:///x">y</a>', '&lt;a href="chatcmd:///x"&gt;y&lt;/a&gt;'];
		yield 'items between text' => [
			'a <a href="itemref://1/2/3">T & P</a> < <a href=itemref://1/2/3>T &amp; P</a> > b',
			'a <a href="itemref://1/2/3">T &amp; P</a> &lt; <a href="itemref://1/2/3">T &amp; P</a> &gt; b',
		];
		yield 'a tag in the name of an item' => [
			'<a href="itemref://1/2/3"><red>X</a>',
			'<a href="itemref://1/2/3">&lt;red&gt;X</a>',
		];
		yield 'nothing' => ['', ''];
	}

	#[Test]
	#[DataProvider('webTexts')]
	public function escapesTextFromTheWebUi(string $text, string $command): void {
		$this->assertSame($command, CommandText::fromPlainWithItems($text));
	}

	/** @return iterable<string,array{string}> */
	public static function plainTexts(): iterable {
		yield 'markup' => ['<red>a & b</red>'];
		yield 'entity' => ['&lt;'];
		yield 'item link' => ['<a href="itemref://1/2/3">X</a>'];
		yield 'quotes' => ['"it\'s"'];
	}

	#[Test]
	#[DataProvider('plainTexts')]
	public function survivesFromConsoleToCommand(string $text): void {
		$this->assertSame($text, CommandText::toPlain(CommandText::unescapeQuotes(CommandText::fromPlain($text))));
	}

	#[Test]
	public function keepsRealQuotesForParameters(): void {
		$this->assertSame('alias add "a b" x', CommandText::fromPlain('alias add "a b" x'));
		$this->assertSame('alias add "a b" it\'s', CommandText::unescapeQuotes('alias add &quot;a b&quot; it&#39;s'));
		$this->assertSame('typed &amp;#39;', CommandText::unescapeQuotes('typed &amp;#39;'));
	}

	#[Test]
	public function buildsItems(): void {
		$item = CommandText::item(1, 2, 3, 'Tara & <Pande>');
		$this->assertSame('<a href="itemref://1/2/3">Tara &amp; &lt;Pande&gt;</a>', $item);
		$this->assertSame('Tara & <Pande>', CommandText::toPlain($item));
	}

	#[Test]
	public function readsTemplates(): void {
		$this->assertSame(
			'<red>{name}</red> &lt;3 <item id="1/2" ql="3">Tara &amp; Pande</item>',
			CommandText::toTemplate('&lt;red&gt;{name}&lt;/red&gt; &amp;lt;3 <a href="itemref://1/2/3">Tara &amp; Pande</a>')
		);
	}
}
