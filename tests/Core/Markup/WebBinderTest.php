<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\Build as B;
use AO\Markup\Node\CommandDisplay;
use Nadybot\Core\{CommandText, Markup, Markup\WebBinder};
use Nadybot\Core\Modules\COLORS\ColorsController;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WebBinder::class)]
final class WebBinderTest extends TestCase {
	use CreatesMarkup;

	private Markup $markup;

	protected function setUp(): void {
		$this->markup = $this->createMarkup(['symbol' => '#']);
	}

	/** @return iterable<string,array{string,string}> */
	public static function messages(): iterable {
		yield 'text' => ['a &lt; <strong>b</strong>', 'a &lt; <strong>b</strong>'];
		yield 'command' => ['<cmd>help</cmd>', '<cmd label="#help">help</cmd>'];
		yield 'command with a label' => ['<cmd label="x">help</cmd>', '<cmd label="x">help</cmd>'];
		yield 'command with an item' => [
			'<cmd label="x">wish add <item id="1/2" ql="3">A &amp; B</item></cmd>',
			'<cmd label="x">wish add <item id="1/2" ql="3">A &amp; B</item></cmd>',
		];
		yield 'syntax' => ['<syntax>help <param>x</param></syntax>', '<strong>#help &lt;x&gt;</strong>'];
		yield 'symbol' => ['<symbol/>help', '#help'];
		yield 'widget' => ['<duration seconds="60"/>', '1 min'];
	}

	#[Test]
	#[DataProvider('messages')]
	public function fillsInWhatTheUiCannotKnow(string $aoxml, string $expected): void {
		$this->assertSame($expected, $this->markup->webAoXml($this->markup->parse($aoxml)));
	}

	#[Test]
	public function showsTheChatCommandOfACommand(): void {
		$name = $this->markup->plain($this->markup->parse('<myname/>'));
		$this->assertSame(
			"<cmd label=\"/tell {$name} #help\">help</cmd>",
			$this->markup->webAoXml(B::cmd('help', CommandDisplay::Tell))
		);
	}

	#[Test]
	public function windowsStayWindowsAndTheResultIsXml(): void {
		$aoxml = $this->markup->webAoXml(B::document(
			"a\x02 & ",
			B::window('W <1>')->add(B::p('text'))->link('here'),
		));
		$xml = new \DOMDocument();
		$this->assertTrue($xml->loadXML("<message>{$aoxml}</message>"));
		$this->assertSame('W <1>', $xml->getElementsByTagName('window')->item(0)?->getAttribute('title'));
		$this->assertSame(1, $xml->getElementsByTagName('popup')->length);
	}

	#[Test]
	public function typedTagsAreShownAsText(): void {
		$content = CommandText::toContent(CommandText::fromPlainWithItems('<red>x</red> <3 <a href="itemref://1/2/3">A & B</a>'));
		$this->assertSame(
			'&lt;red&gt;x&lt;/red&gt; &lt;3 <item id="1/2" ql="3">A &amp; B</item>',
			$this->markup->webAoXml($content)
		);
	}

	#[Test]
	public function theUiGetsTheConfiguredColors(): void {
		$colors = new ColorsController();
		$colors->defaultOmniColor = "<font color='#abcdef'>";
		$this->setProperties($this->markup, ['colors' => $colors]);
		$this->assertSame([
			'on' => '#00DE42',
			'off' => '#FF6666',
			'neutral' => '#E6E1A6',
			'omni' => '#ABCDEF',
			'clan' => '#F79410',
			'unknown' => '#FF0000',
		], get_object_vars($this->markup->webColors()));
	}
}
