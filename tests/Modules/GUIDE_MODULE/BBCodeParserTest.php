<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\GUIDE_MODULE;

use Nadybot\Modules\GUIDE_MODULE\{BBCodeNode, BBCodeParser};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(BBCodeParser::class)]
#[CoversClass(BBCodeNode::class)]
class BBCodeParserTest extends TestCase {
	/** @return iterable<string,array{string,string}> The BBCode and the tree, "name=param(children)" */
	public static function texts(): iterable {
		yield 'no tags' => ['just text', '"just text"'];
		yield 'nested tags' => ['[b]a [i]b[/i][/b] c', 'b("a " i("b")) " c"'];
		yield 'parameters' => ['[size=18]a[/size][waypoint x=1 y=2 pf=3]b[/waypoint]', 'size=18("a") waypoint=x=1 y=2 pf=3("b")'];
		yield 'upper case' => ['[B]a[/b]', 'b("a")'];
		yield 'tags without a closing tag' => ['a[br]b[anchor=top]', '"a" br() "b" anchor=top()'];
		yield 'overlapping styles' => ['[b]a[i]b[/b]c[/i]', 'b("a" i("b")) i("c")'];
		yield 'never closed' => ['[b]a', '"a"'];
		yield 'never opened' => ['a[/b]c', '"a" "c"'];
		yield 'not a tag' => ['press [H] or [Shift]', '"press [H] or [Shift]"'];
		yield 'unknown tag' => ['[foo]a[/foo]', 'foo("a")'];
		yield 'tag in a parameter' => ['[spoiler=[b]Title[/b]]a[/spoiler]', 'spoiler=[b]Title[/b]("a")'];
		yield 'localurl closed as url' => ['[localurl=x]a[/url]', 'localurl=x("a")'];
		yield 'table' => [
			'[ct=right]1[cttd=left]2[cttr]3[cttd]4[/ct]5',
			'ct=right(cttr(cttd=right("1") cttd=left("2")) cttr(cttd("3") cttd("4"))) "5"',
		];
		yield 'a style ends with its cell' => [
			'[ct][b]1[cttd]2[/b][/ct]3',
			'ct(cttr(cttd(b("1")) cttd("2"))) "3"',
		];
		yield 'a style around a table goes on' => ['[b][ct]1[/ct]2[/b]', 'b(ct(cttr(cttd("1"))) "2")'];
		yield 'table in a table' => [
			'[ct]1[ct]a[cttd]b[/ct][cttd]2[/ct]',
			'ct(cttr(cttd("1" ct(cttr(cttd("a") cttd("b")))) cttd("2")))',
		];
		yield 'separators outside of a table' => ['a[cttd]b[cttr]c', '"a" cttd() "b" cttr() "c"'];
		yield 'list of phpBB' => ['[list][*]a[*]b[/list:u]', 'list(*("a") *("b"))'];
	}

	#[Test]
	#[DataProvider('texts')]
	public function readsTheTree(string $bbcode, string $expected): void {
		$this->assertSame($expected, self::dump((new BBCodeParser())->parse($bbcode)));
	}

	#[Test]
	public function aNodeKnowsWhatIsInIt(): void {
		[$node] = (new BBCodeParser())->parse('[b]a[i]b[item]1[/item][/i][u]c[/u][/b]');
		$this->assertInstanceOf(BBCodeNode::class, $node);
		$this->assertSame('ab1c', $node->text());
		$this->assertTrue($node->contains('img', 'item'));
		$this->assertFalse($node->contains('img'));
		$this->assertCount(1, $node->tags('u'));
		$this->assertSame([], $node->tags('item'));
	}

	/** @param list<string|BBCodeNode> $nodes */
	private static function dump(array $nodes): string {
		return implode(' ', array_map(
			static fn (string|BBCodeNode $node): string => is_string($node)
				? "\"{$node}\""
				: $node->name . ($node->param === '' ? '' : "={$node->param}") . '(' . self::dump($node->children) . ')',
			$nodes
		));
	}
}
