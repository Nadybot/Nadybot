<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\Build as B;
use Nadybot\Core\{CommandText, Markup\StoredText};
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(StoredText::class)]
class StoredTextTest extends TestCase {
	use CreatesMarkup;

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
		$this->assertSame($expected, StoredText::fromContent(CommandText::toContent($aoml)));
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
		$stored = StoredText::fromContent(CommandText::toContent($aoml));
		$this->assertSame($stored, StoredText::fromBbml(StoredText::toBbml($stored)));
	}

	#[Test]
	public function displaysMoreThanOneParagraphAsPlainText(): void {
		$markup = $this->createMarkup();
		$text = static fn (string $bbml): string => $markup->filterText(StoredText::display($markup, StoredText::fromBbml($bbml)));
		$this->assertSame("a\nb <strong>c</strong>", $text("a\nb <highlight>c<end>"));
		$this->assertSame("a\n<br/>b &amp; c", $text("a\n\nb &amp; <highlight>c<end>"));
		$this->assertSame('see this', $text('see <a href="text://foo">this</a>'));
	}

	/** @return iterable<string,array{string,string}> */
	public static function textsWithTags(): iterable {
		yield 'no tags' => ['Hi &lt;3 &amp; bye', 'Hi &lt;3 &amp; bye'];
		yield 'open color' => ['&lt;red&gt;Hi', '<red>Hi</red>'];
		yield 'closed color' => ['&lt;red&gt;Hi&lt;end&gt; all', '<red>Hi</red> all'];
		yield 'item' => ['&lt;green&gt;<a href="itemref://1/2/3">Pen</a>', '<green><item id="1/2" ql="3">Pen</item></green>'];
	}

	#[Test]
	#[DataProvider('textsWithTags')]
	public function storesTagsThatPlayersTyped(string $aoml, string $expected): void {
		$this->assertSame($expected, StoredText::fromAomlWithTags($aoml));
	}

	#[Test]
	#[DataProvider('textsWithTags')]
	public function readsTagsInArguments(string $aoml, string $expected): void {
		$this->assertSame($expected, StoredText::fromContentWithTags(CommandText::toContent($aoml)));
	}

	/** Only tags without attributes are tags, so nobody can type a link */
	#[Test]
	public function neverReadsLinksInArguments(): void {
		$stored = StoredText::fromContentWithTags(CommandText::toContent('<red>x</red> <a href="chatcmd:///tell Bot !x">y</a>'));
		$this->assertStringStartsWith('<red>x</red>', $stored);
		$this->assertStringNotContainsString('<client', $stored);
		$this->assertStringContainsString('&lt;a href', $stored);
	}

	#[Test]
	public function storesContentOfTheBot(): void {
		$this->assertSame('Nuts &amp; Bolts', StoredText::fromContent(B::text('Nuts & Bolts')));
		$this->assertSame('<item id="1/2" ql="3">Pen</item>', StoredText::fromContent(B::item(1, 2, 3, 'Pen')));
	}

	#[Test]
	public function readsStoredTextAsPlainText(): void {
		$this->assertSame('Tara & Pande <3', StoredText::plain('Tara &amp; Pande &lt;3'));
		$this->assertSame('3x Pen', StoredText::plain('3x <item id="1/2" ql="3">Pen</item>'));
		$this->assertSame('', StoredText::plain(''));
	}
}
