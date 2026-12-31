<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Routing;

use Nadybot\Core\Routing\{FilterConverter, FilterTextType};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(FilterConverter::class)]
class FilterConverterTest extends TestCase {
	/** @return iterable<string,array{FilterTextType,string,?string}> */
	public static function texts(): iterable {
		$text = FilterTextType::Text;
		$regexp = FilterTextType::Regexp;
		$snippet = FilterTextType::Snippet;
		yield 'plain text' => [$text, 'Alice (1-2)', 'Alice (1-2)'];
		yield 'faction' => [$text, '<clan>Team Rainbow<end>', '<clan>Team Rainbow</clan>'];
		yield 'nested' => [$text, '<HIGHLIGHT><omni>a<end>b<end>', '<strong><omni>a</omni>b</strong>'];
		yield 'only the start' => [$text, '<highlight>Ali', '<strong>Ali'];
		yield 'color' => [$text, "<font color='#ff00aa'>x</font>", '<color value="#FF00AA">x</color>'];
		yield 'character' => [$text, "<a href='user://Nady'>Nady</a>: hi", '<char>Nady</char>: hi'];
		yield 'entities' => [$text, 'a & b &quot;c&quot; &lt;', 'a &amp; b "c" &lt;'];
		yield 'unknown end' => [$text, 'Rainbow<end> attacked', null];
		yield 'tab' => [$text, '<tab>x', null];
		yield 'popup' => [$text, '<a href="text://abc">x</a>', null];
		yield 'alternatives' => [$regexp, '(<clan>|<omni>).+<end>', '(<clan>|<omni>).+</(?:clan|omni)>'];
		yield 'grouped alternatives' => [$regexp, '(?:(<clan>)|(<omni>)|<red>)x<end>', '(?:(<clan>)|(<omni>)|<red>)x</(?:clan|omni|red)>'];
		yield 'alternatives in the tag' => [$regexp, '<(clan|highlight)>x<end>', '<(clan|strong)>x</(?:clan|strong)>'];
		yield 'complete alternatives' => [$regexp, '<clan>a<end>|<omni>b<end>', '<clan>a</clan>|<omni>b</omni>'];
		yield 'ambiguous alternatives' => [$regexp, '(<clan>a|<omni>b)<end>', null];
		yield 'escaped tags' => [$regexp, '\<highlight\>x\<end\>', '<strong>x</strong>'];
		yield 'named group' => [$regexp, '(?<clan>a)', '(?<clan>a)'];
		yield 'any tag' => [$regexp, '<.+?>Foo<end>', '<.+?>Foo</\w+>'];
		yield 'unknown end in regexp' => [$regexp, 'Foo<end>$', 'Foo</\w+>$'];
		yield 'optional ampersand' => [$regexp, 'a&?b', 'a(?:&amp;)?b'];
		yield 'link in regexp' => [$regexp, '<a href=.+>', null];
		yield 'snippet' => [$snippet, '<red>[X]<end> <3 ', '<red>[X]</red> &lt;3 '];
		yield 'reference' => [FilterTextType::RegexpReplacement, '<$1>$2<end>', '<$1>$2</$1>'];
	}

	#[Test]
	#[DataProvider('texts')]
	public function textsAreConverted(FilterTextType $type, string $bbml, ?string $aoxml): void {
		$this->assertSame($aoxml, FilterConverter::convert($bbml, $type)[0] ?? null);
	}

	/** @return iterable<string,array{string,list<array{string,string}>,?list<array{string,string}>}> */
	public static function modifiers(): iterable {
		yield 'several texts' => [
			'if-matches',
			[['text', '<clan>a<end>'], ['text', 'b'], ['inverse', 'true']],
			[['text', '<clan>a</clan>'], ['text', 'b'], ['inverse', 'true']],
		];
		yield 'regexp' => [
			'IF-MATCHES',
			[['text', 'a<end>'], ['regexp', 'true']],
			[['text', 'a</\w+>'], ['regexp', 'true']],
		];
		yield 'replacement' => [
			'change-message',
			[['search', '<highlight>(.+?)<end>'], ['replace', '<red>$1<end>'], ['regexp', 'true']],
			[['search', '<strong>(.+?)</strong>'], ['replace', '<red>$1</red>'], ['regexp', 'true']],
		];
		yield 'replacement of an opening tag' => ['change-message', [['search', '<highlight>'], ['replace', '<red>']], null];
		yield 'colored rest of the message' => ['change-message', [['add-prefix', '<red>[x] ']], null];
		yield 'other modifiers' => ['if-not-by', [['sender', '<clan>a<end>']], [['sender', '<clan>a<end>']]];
	}

	/**
	 * @param list<array{string,string}>  $arguments
	 * @param ?list<array{string,string}> $expected
	 */
	#[Test]
	#[DataProvider('modifiers')]
	public function modifiersAreConvertedAsAWhole(string $modifier, array $arguments, ?array $expected): void {
		$this->assertSame($expected, FilterConverter::convertArguments($modifier, $arguments));
	}
}
