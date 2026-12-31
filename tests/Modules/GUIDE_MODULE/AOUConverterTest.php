<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\GUIDE_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\GUIDE_MODULE\{AOUCell, AOUConverter, AOUFlow, AOUStyle};
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(AOUConverter::class)]
#[CoversClass(AOUFlow::class)]
#[CoversClass(AOUStyle::class)]
#[CoversClass(AOUCell::class)]
class AOUConverterTest extends TestCase {
	/** @return iterable<string,array{string,string}> */
	public static function texts(): iterable {
		yield 'styles' => [
			'[b]bold and [i]italic[/i][/b][br][u]under[/u] [size=9]small[/size]',
			"<strong>bold and </strong><strong><i>italic</i></strong>\n<u>under</u> small",
		];
		yield 'colours' => [
			'[color=Orange]a[/color][color=limegreen]b[/color][color=#ff0000]c[/color][color=nope]d[/color]',
			'<orange>a</orange><color value="#32CD32">b</color><color value="#FF0000">c</color>d',
		];
		yield 'the colour wins over bold' => ['[color=red][b]a[/b][/color]', '<strong><red>a</red></strong>'];
		yield 'entities' => ['Tom &amp; Jerry&#39;s &lt;3', "Tom &amp; Jerry's &lt;3"];
		yield 'paragraphs' => ["one\ntwo\n\n\n\nthree", "one\ntwo\n\nthree"];
		yield 'centered' => ["a\n[center]b[/center]\nc", "a\n\n<center>\n\tb\n</center>\n\nc"];
		yield 'centered with empty lines' => ["[center]a\n\n\n[/center]b", "<center>\n\ta\n</center>\n\nb"];

		yield 'waypoint' => [
			'[waypoint pf=4542 y=1842.8 x=952.0]TC[/waypoint]',
			'<waypoint x="952" y="1843" pf="4542">TC (952.0x1842.8)</waypoint>',
		];
		yield 'incomplete waypoint' => ['[waypoint x=1 pf=3]nowhere[/waypoint]', 'nowhere'];

		yield 'link to a guide by pid' => ['[localurl=index.php?id=14&amp;pid=616]Home[/localurl]', '<cmd label="Home">aou 616</cmd>'];
		yield 'link to a guide' => ['[url=https://www.ao-universe.com/guides/747]Home[/url]', '<cmd label="Home">aou 747</cmd>'];
		yield 'link to a guide by its name' => [
			'[url=https://www.ao-universe.com/guides/a/b-5/c]Home[/url]',
			'<url href="https://www.ao-universe.com/guides/a/b-5/c">Home</url>',
		];
		yield 'relative link' => ['[url=./a.php]b[/url]', '<url href="https://www.ao-universe.com/a.php">b</url>'];
		yield 'link without a label' => ['[url]https://example.com[/url]', '<url href="https://example.com">https://example.com</url>'];
		yield 'link that is not for the web' => ['[url=chatcmd:///tell x]b[/url]', 'b'];
		yield 'link to an anchor' => ['[goto=a]b[/goto][anchor=a]', 'b'];

		yield 'image' => [
			'[img]/user/a.png[/img] text',
			'<img src="https://www.ao-universe.com/user/a.png" alt="Image"/> text',
		];
		yield 'image in a link' => [
			'[url=https://example.com/big.png][img]/user/a.png[/img][/url]',
			'<url href="https://example.com/big.png"><img src="https://www.ao-universe.com/user/a.png" alt="Image"/></url>',
		];
		yield 'image without https' => [
			'[img]http://example.com/a.png[/img]',
			'[<url href="http://example.com/a.png">Image</url>]',
		];
		yield 'image without a source' => ['[img][/img]', '[Image]'];
		yield 'icon' => ['[img]https://u2.auno.org/res/aoicons/123.gif[/img]', '<icon id="123"/>'];

		yield 'known items' => [
			'[item]2342;1;x[/item][itemname]2342[/itemname][itemicon]2342[/itemicon]',
			'<item id="2342/2343" ql="10" icon="41157">Screwdriver</item>'.
				'<item id="2342/2343" ql="10" icon="41157" show="text">Screwdriver</item>'.
				'<item id="2342/2343" ql="10" icon="41157" show="icon">Screwdriver</item>',
		];
		yield 'known item without a link' => ['[item nolink]2342[/item]', "<icon id=\"41157\"/>\nScrewdriver"];
		yield 'unknown items' => [
			'[item]1;5;A&#039;s;B[/item], [itemname]1;5;A[/itemname], [itemicon]1;5;A[/itemicon], [item]1[/item]',
			'<icon id="5"/> A\'s;B, A, <icon id="5"/>, 1',
		];
		yield 'text right behind an item' => ['[item]1;5;A[/item]All pieces', "<icon id=\"5\"/>\nA\nAll pieces"];
		yield 'item on its own' => [
			'[b][item]2342[/item][/b]',
			"<icon id=\"41157\"/>\n<strong><item id=\"2342/2343\" ql=\"10\">Screwdriver</item></strong>",
		];
		yield 'item in a sentence' => [
			'Use the [item]1;5;A[/item] now',
			'Use the <icon id="5"/> A now',
		];
		yield 'several items in a line' => [
			"a\n[item]1;5;A[/item] [item]2;6;B[/item]\nb",
			"a\n\n<table>\n".
				"\t<tr><td align=\"center\"><icon id=\"5\"/></td><td align=\"center\"><icon id=\"6\"/></td></tr>\n".
				"\t<tr><td align=\"center\">A</td><td align=\"center\">B</td></tr>\n</table>\n\nb",
		];
		yield 'tradeskill with icons' => [
			'[ts_t][item]1;5;A[/item][ts_ts][item]2;6;B[/item][ts_ts2][item]3;7;C[/item][/ts_t]',
			"<table>\n".
				"\t<tr><td align=\"center\"><icon id=\"5\"/></td><td></td><td align=\"center\"><icon id=\"6\"/></td>".
				"<td></td><td align=\"center\"><icon id=\"7\"/></td></tr>\n".
				"\t<tr><td align=\"center\">A</td><td><strong>+</strong></td><td align=\"center\">B</td>".
				"<td><strong>=</strong></td><td align=\"center\">C</td></tr>\n</table>",
		];
		yield 'tradeskill in a cell' => [
			'[ct][item]1;5;A[/item][ts_ts][item]2;6;B[/item][cttd]b[/ct]',
			"<table spacing=\"1\">\n\t<tr><td><icon id=\"5\"/> A + <icon id=\"6\"/> B</td><td>b</td></tr>\n</table>",
		];
		yield 'tradeskill' => [
			'[ts_t][item]1[/item][ts_ts][item]2[/item][ts_ts2][item]3[/item][/ts_t]',
			'1 + 2 = 3',
		];

		yield 'list' => [
			"a\n[list][*]b\n[*][b]c[/b]\n[/list:u]\nd",
			"a\n\n<ul>\n\t<li>b</li>\n\t<li><strong>c</strong></li>\n</ul>\n\nd",
		];
		yield 'ordered list' => ['[list=o][*]a[*]b[/list]', "<ol>\n\t<li>a</li>\n\t<li>b</li>\n</ol>"];
		yield 'list without items' => ['[list]a[/list]', "<indent>\n\ta\n</indent>"];
		yield 'quote' => ['a[quote]b[/quote]', "a\n\n<quote>\n\tb\n</quote>"];
		yield 'spoiler' => ['[spoiler=[b]Way[/b]]a[/spoiler]', "<section title=\"Spoiler: Way\">\n\ta\n</section>"];
		yield 'spoiler without a title' => ['[spoiler]a[/spoiler]', "<section title=\"Spoiler\">\n\ta\n</section>"];
	}

	#[Test]
	#[DataProvider('texts')]
	public function convertsTheTags(string $bbcode, string $expected): void {
		$this->assertSame($expected, $this->convert($bbcode));
	}

	#[Test]
	public function largeLinesAreHeadings(): void {
		$this->assertSame(
			"intro\n\n<section title=\"A\">\n\ta\n\n\t<section title=\"A1\">\n\t\ta1\n\t</section>\n</section>\n\n".
				"<section title=\"B\">\n\tb\n</section>",
			$this->convert(
				"intro\n[size=18][color=orange][b]A[/b][/color][/size]\n\na\n[b][size=14]A1[/size][/b]\na1\n".
				"[center][size=18]B[/size][/center]\nb"
			),
		);
	}

	/** Otherwise the whole guide would be indented */
	#[Test]
	public function theTitleOfTheGuideHasNoSectionsInIt(): void {
		$this->assertSame(
			"<section title=\"Title\">\n\tx\n</section>\n\n<section title=\"A\">\n\ta\n</section>",
			$this->convert("[size=28]Title[/size]\nx\n[size=18]A[/size]\na"),
		);
	}

	#[Test]
	public function largeWordsInALineAreNoHeading(): void {
		$this->assertSame('a big word', $this->convert('a [size=18]big[/size] word'));
	}

	#[Test]
	public function tablesHaveHeadersAndAlignedColumns(): void {
		$this->assertSame(
			"<table spacing=\"1\">\n".
				"\t<tr><th colspan=\"2\">Armor</th></tr>\n".
				"\t<tr><th>Name</th><th align=\"right\">AC</th></tr>\n".
				"\t<tr><td>A</td><td>265</td></tr>\n".
				"\t<tr><td>B</td><td align=\"left\">none</td></tr>\n".
			'</table>',
			$this->convert(
				"[center][ct=0,2][b][color=orange]Armor[/color][/b]\n[cttr=0,5]\n[cttr][b]Name[/b][cttd][b]AC[/b]\n".
				"[cttr]A[cttd=middle,right,0,0,50]265\n[cttr]B[cttd]none\n[/ct][/center]"
			),
		);
	}

	#[Test]
	public function tablesWithoutHeadersKeepTheirAlignment(): void {
		$this->assertSame(
			"<table spacing=\"1\">\n\t<tr><td align=\"center\">a</td><td>b</td></tr>\n\t<tr><td>c</td><td></td></tr>\n</table>",
			str_replace('<td/>', '<td></td>', $this->convert('[ct=middle,center]a[cttd]b[cttr]c[cttd][/ct]')),
		);
	}

	/** A table that fits only without space between its columns is still a table */
	#[Test]
	public function wideTablesHaveNoSpacing(): void {
		// 2 columns and the gap between them: 6 characters with spacing, 2 without
		$table = fn (int $length): string => $this->convert('[ct]' . str_repeat('a', $length) . '[cttd]b[/ct]');

		$this->assertStringStartsWith('<table spacing="1">', $table(113));
		$this->assertStringStartsWith("<table>\n", $table(114));
		$this->assertStringStartsWith("<table>\n", $table(117));
		$this->assertStringNotContainsString('<table', $table(118));
	}

	/** The game shows only the label of a link, no matter how long its URL is */
	#[Test]
	public function theUrlsOfLinksDoNotMakeATableWide(): void {
		$image = '[img]/user/' . str_repeat('a', 100) . '.png[/img]';
		$this->assertStringStartsWith('<table spacing="1">', $this->convert("[ct]{$image}[cttd]{$image}[/ct]"));
	}

	/** Bold rows everywhere are content, not only headers */
	#[Test]
	public function theLastRowIsNeverAHeader(): void {
		$this->assertSame(
			"<table spacing=\"1\">\n\t<tr><td><strong>a</strong></td><td><strong>b</strong></td></tr>\n</table>",
			$this->convert('[ct][b]a[/b][cttd][b]b[/b][/ct]'),
		);
	}

	#[Test]
	public function tablesWithOneColumnAreOnlyLayout(): void {
		$this->assertSame(
			"before\n\n1 + 2 = 3\n<yellow>Requires a lot</yellow>\n\nafter",
			$this->convert(
				'before[ct=middle,center,0,8,650][ts_t][item]1[/item][ts_ts][item]2[/item][ts_ts2][item]3[/item][/ts_t]'.
				'[cttr][color=yellow]Requires a lot[/color][/ct]after'
			),
		);
	}

	/** A later header names the columns of the rows below it */
	#[Test]
	public function wideTablesAreShownRowByRow(): void {
		$long = trim(str_repeat('word ', 30));
		$this->assertSame(
			"<strong>Name: </strong>A\n<strong>Text: </strong>{$long}\n\n".
				"<strong>Mob: </strong>B\n<strong>Info: </strong>short",
			$this->convert(
				"[ct][b]Name[/b][cttd][b]Text:[/b][cttr]A[cttd]{$long}[cttr][b]Mob[/b][cttd][b]Info[/b][cttr]B[cttd]short[/ct]"
			),
		);
	}

	#[Test]
	public function convertsShortTextsToInlineContent(): void {
		$this->assertSame(
			"The <strong>author</strong>'s name",
			$this->render($this->converter()->convertInline('[size=18]The [b]author[/b]&#39;s name[/size]')),
		);
	}

	private function convert(string $bbcode): string {
		return $this->render(...$this->converter()->convert($bbcode));
	}

	private function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}

	/** A converter that only knows the item 2342 */
	private function converter(): AOUConverter {
		$item = new AODBEntry(
			lowid: 2_342,
			highid: 2_343,
			lowql: 1,
			highql: 10,
			name: 'Screwdriver',
			icon: 41_157,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Misc,
			froob_friendly: true,
			properties: 0,
		);
		return new AOUConverter(static fn (int $id): ?AODBEntry => $id === 2_342 ? $item : null);
	}
}
