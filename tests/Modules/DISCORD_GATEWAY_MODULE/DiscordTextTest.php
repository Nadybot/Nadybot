<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\DISCORD_GATEWAY_MODULE;

use AO\Markup\Build as B;
use Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordText;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(DiscordText::class)]
class DiscordTextTest extends TestCase {
	use CreatesMarkup;

	/** @return iterable<string,array{string,string}> A text on Discord and its AoXML */
	public static function texts(): iterable {
		yield 'plain text' => ['Hello', 'Hello'];
		yield 'bold' => ['a **b** c', 'a <strong>b</strong> c'];
		yield 'italic' => ['a *b* c', 'a <i>b</i> c'];
		yield 'bold and italic' => ['***a***', '<strong><i>a</i></strong>'];
		yield 'bold in italic' => ['*a **b** c*', '<i>a <strong>b</strong> c</i>'];
		yield 'no italic in a calculation' => ['2 * 3 * 4', '2 * 3 * 4'];
		yield 'stars that are never closed' => ['**a *b', '**a *b'];
		yield 'escaped' => ['\*a\* \- \_', '*a* - _'];
		yield 'backslash in front of a letter' => ['C:\temp', 'C:\temp'];
		yield 'code keeps its characters' => ['`**a** <b>`', '**a** &lt;b&gt;'];
		yield 'block of code' => ["```php\n*a*\n```", '*a*'];
		yield 'HTML is text' => ['<red>x</red> & y', '&lt;red>x&lt;/red> &amp; y'];
		yield 'game links are text' => [
			"<a href='chatcmd:///tell Nady hi'>x</a>",
			"&lt;a href='chatcmd:///tell Nady hi'>x&lt;/a>",
		];
		yield 'BBML is text' => ['<highlight>x<end> <myname> <symbol>', '&lt;highlight>x&lt;end> &lt;myname> &lt;symbol>'];
		yield 'entities are text' => ['&lt;', '&amp;lt;'];
		yield 'link' => ['[**a** b](https://x.org/?a=1&b=2)', '<url href="https://x.org/?a=1&amp;b=2"><strong>a</strong> b</url>'];
		yield 'link to something else' => ['[a](/tell Nady hi)', '[a](/tell Nady hi)'];
		yield 'link without a preview' => ['<https://x.org>', 'https://x.org'];
		yield 'user' => ['<@1> and <@!2>', '@Na*dy* and @Two'];
		yield 'unknown user' => ['<@3>', '&lt;@3>'];
		yield 'custom emojis' => ['<:foo:12> <a:bar:34>', ':foo: :bar:'];
		yield 'emoji' => ['a 🙂 b', 'a <emoji alt=":-)">🙂</emoji> b'];
		yield 'emoji with a special character' => ['❤️', '<emoji alt="&lt;3">❤️</emoji>'];
		yield 'emoji with a skin tone' => ['🤷🏽', '<emoji alt=":shrug:">🤷🏽</emoji>'];
		yield 'two emojis' => ['🙂😉', '<emoji alt=":-)">🙂</emoji><emoji alt=";-)">😉</emoji>'];
		yield 'flag' => ['🇩🇪🇫🇷', '<emoji alt="DE">🇩🇪</emoji><emoji alt="FR">🇫🇷</emoji>'];
		yield 'keycap' => ['1️⃣', '<emoji alt="1">1️⃣</emoji>'];
		yield 'letters with accents' => ['äöü é', 'äöü é'];
	}

	#[Test]
	#[DataProvider('texts')]
	public function convertsTheFormattingOfDiscord(string $text, string $expected): void {
		$content = self::converter()->convert($text);
		$markup = $this->createMarkup();
		// Reading the expectation makes the test independent of how the serializer escapes
		$this->assertSame($markup->aoxml($markup->parse($expected)), $markup->aoxml(B::p($content)));
	}

	#[Test]
	public function keepsLineBreaks(): void {
		$markup = $this->createMarkup();
		$this->assertSame("a\nb\n\nc", $markup->plain(self::converter()->convert("a\n**b**\r\n\nc")));
	}

	/** Anybody can write on Discord, so no text may keep the bot busy */
	#[Test]
	public function hostileTextIsNoProblem(): void {
		$start = microtime(true);
		foreach (['*' . str_repeat('\\', 1_999), str_repeat('*a**', 500), str_repeat('**a ', 500), str_repeat('[a](', 500), str_repeat('*', 2_000)] as $text) {
			$this->assertNotSame('', $this->createMarkup()->plain(self::converter()->convert($text)));
		}
		$this->assertLessThan(1.0, microtime(true) - $start);
	}

	/** An emoji of several characters is one emoji */
	#[Test]
	public function keepsEmojiSequencesTogether(): void {
		$xml = $this->createMarkup()->aoxml(self::converter()->convert('🤦🏽‍♂️!'));
		$this->assertMatchesRegularExpression('#<emoji alt=":facepalm:[^"]*">🤦🏽‍♂️</emoji>!#u', $xml);
	}

	#[Test]
	public function theGameShowsSmileysAndNoEmojis(): void {
		$markup = $this->createMarkup();
		$content = self::converter()->convert('**Hi** 🙂');
		$this->assertStringEndsWith(' :-)', $markup->aoml($content)[0]);
		$this->assertSame('Hi :-)', $markup->plainWithoutEmoji($content));
		$this->assertSame('Hi 🙂', $markup->plain($content));
	}

	private static function converter(): DiscordText {
		return new DiscordText(static fn (string $id): ?string => ['1' => 'Na*dy*', '2' => 'Two'][$id] ?? null);
	}
}
