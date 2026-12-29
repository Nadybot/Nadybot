<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use Nadybot\Core\Markup\StoredText;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(StoredText::class)]
class StoredTextTest extends TestCase {
	/** @return iterable<string,array{string,string}> */
	public static function clientTexts(): iterable {
		yield 'plain text' => ['Pande', 'Pande'];
		yield 'empty' => ['', ''];
		yield 'entities' => ['Tara &amp; Pande &lt;3 &gt;', 'Tara &amp; Pande &lt;3 &gt;'];
		yield 'quotes' => ['&quot;Beast&quot; kill', '"Beast" kill'];
		yield 'item link' => [
			'<a href="itemref://246660/246661/250">Belt Component Platform</a>',
			'<item id="246660/246661" ql="250">Belt Component Platform</item>',
		];
		yield 'item link with text around it' => [
			'3x QL300 <a href="itemref://1/2/300">Ofab &amp; Armor</a> + bonus',
			'3x QL300 <item id="1/2" ql="300">Ofab &amp; Armor</item> + bonus',
		];
		yield 'single quoted item link' => [
			"<a href='itemref://1/1/300'>X</a>",
			'<item id="1" ql="300">X</item>',
		];
	}

	/** The client escapes "<", ">" and "&", pasted items are its only tags */
	#[Test]
	#[DataProvider('clientTexts')]
	public function storesClientTextAsAoXml(string $aoml, string $expected): void {
		$this->assertSame($expected, StoredText::fromAoml($aoml));
	}

	/** @return iterable<string,array{string,string}> */
	public static function oldTexts(): iterable {
		yield 'plain text' => ['raid participation', 'raid participation'];
		yield 'entities' => ['Tara &amp; Pande', 'Tara &amp; Pande'];
		yield 'quoted item link' => [
			'<a href="itemref://1/2/300">X</a>',
			'<item id="1/2" ql="300">X</item>',
		];
		yield 'auctioned item' => [
			'2x QL300 <a href=itemref://1/2/300>X</a>',
			'2x QL300 <item id="1/2" ql="300">X</item>',
		];
		yield 'refund' => [
			'Refund for <a href=itemref://1/2/300>X</a>',
			'Refund for <item id="1/2" ql="300">X</item>',
		];
		yield 'bbml' => ['<highlight>Beast<end> kill', '<strong>Beast</strong> kill'];
	}

	/** What older versions stored and other bots export */
	#[Test]
	#[DataProvider('oldTexts')]
	public function storesOldTextsAsAoXml(string $bbml, string $expected): void {
		$this->assertSame($expected, StoredText::fromBbml($bbml));
	}

	#[Test]
	public function exportsAsBbml(): void {
		$this->assertSame(
			"2x QL300 <a href='itemref://1/2/300'>Ofab &amp; Armor</a> + bonus",
			StoredText::toBbml('2x QL300 <item id="1/2" ql="300">Ofab &amp; Armor</item> + bonus'),
		);
		$this->assertSame('Tara &amp; Pande &lt;3', StoredText::toBbml('Tara &amp; Pande &lt;3'));
	}

	/** Exporting and importing again keeps the text */
	#[Test]
	#[DataProvider('clientTexts')]
	public function survivesAnExport(string $aoml): void {
		$stored = StoredText::fromAoml($aoml);
		$this->assertSame($stored, StoredText::fromBbml(StoredText::toBbml($stored)));
	}

	#[Test]
	public function readsStoredTextAsPlainText(): void {
		$this->assertSame('Tara & Pande <3', StoredText::plain('Tara &amp; Pande &lt;3'));
		$this->assertSame('3x Pen', StoredText::plain('3x <item id="1/2" ql="3">Pen</item>'));
		$this->assertSame('', StoredText::plain(''));
	}
}
