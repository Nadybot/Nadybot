<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup\Widgets;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Metric\MonospaceMetric;
use AO\Markup\Node\{Color, Emoji, Fragment, Node, Style, StyleName, Text};
use AO\Markup\Widget\ExpansionContext;
use Nadybot\Core\Markup\Widgets\{Gradient, GradientStyle};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Gradient::class)]
#[CoversClass(GradientStyle::class)]
class GradientTest extends TestCase {
	#[Test]
	public function repeatsTheColoursOfTheRainbow(): void {
		$this->assertSame(
			[
				['#FF0000', 'CO'], ['#FFA500', 'NG'], ['#FFFF00', 'RA'], ['#00BB00', 'TU'],
				['#6666FF', 'LA'], ['#EE82EE', 'TI'], ['#FF0000', 'ON'], ['#FFA500', 'S!'],
			],
			self::colored(new Gradient(style: GradientStyle::Rainbow, chunk: 2), new Text('CONGRATULATIONS!')),
		);
	}

	#[Test]
	public function blendsFromOneColourToTheOther(): void {
		$this->assertSame(
			[['#000000', 'a'], ['#806040', 'b'], ['#FFC080', 'c']],
			self::colored(new Gradient(from: '#000000', to: '#FFC080'), new Text('abc')),
		);
	}

	#[Test]
	public function givesASingleChunkTheFirstColour(): void {
		$this->assertSame([['#102030', 'x']], self::colored(new Gradient(from: '#102030', to: '#FFFFFF'), new Text('x')));
	}

	#[Test]
	public function splitsCharactersNotBytes(): void {
		$this->assertSame(
			[['#FF0000', 'ä'], ['#FFA500', 'ö']],
			self::colored(new Gradient(style: GradientStyle::Rainbow), new Text('äö')),
		);
	}

	/** Elements in the gradient keep their own look and take no colour of it */
	#[Test]
	public function keepsElementsAsTheyAre(): void {
		$strong = new Style(StyleName::Strong, new Text('Nady'));
		$result = (new Gradient(style: GradientStyle::Rainbow))->colored(self::context(), new Text('a'), $strong, new Text('b'));
		$this->assertCount(3, $result->children);
		$this->assertSame($strong, $result->children[1]);
		$this->assertInstanceOf(Color::class, $result->children[2]);
		$this->assertSame('#FFA500', $result->children[2]->hex);
	}

	/** Only targets that show emojis show them, with the spaces that go with them */
	#[Test]
	public function putsTheEmojiOfTheStyleAroundTheText(): void {
		$result = self::fallback(new Gradient(style: GradientStyle::Rainbow), new Text('ab'));
		$this->assertCount(3, $result->children);
		[$before, $text, $after] = $result->children;
		$this->assertInstanceOf(Emoji::class, $before);
		$this->assertInstanceOf(Emoji::class, $after);
		$this->assertSame(["\u{1F308} ", ''], [$before->emoji, $before->alt]);
		$this->assertSame([" \u{1F308}", ''], [$after->emoji, $after->alt]);
		$this->assertInstanceOf(Fragment::class, $text);
		$this->assertCount(2, $text->children);
	}

	#[Test]
	public function hasNoEmojiWithoutAStyle(): void {
		$result = self::fallback(new Gradient(from: '#000000', to: '#FFFFFF'), new Text('ab'));
		$this->assertCount(2, $result->children);
		$this->assertContainsOnlyInstancesOf(Color::class, $result->children);
	}

	#[Test]
	public function leavesTheTextUncolouredWithoutColours(): void {
		$text = new Text('abc');
		$this->assertSame([$text], self::fallback(new Gradient(from: '#000000'), $text)->children);
		$this->assertSame([$text], self::fallback(new Gradient(from: 'red', to: '#FFFFFF'), $text)->children);
	}

	private static function fallback(Gradient $gradient, Node ...$children): Fragment {
		$result = $gradient->fallback(self::context(), ...$children);
		self::assertInstanceOf(Fragment::class, $result);
		return $result;
	}

	private static function context(): ExpansionContext {
		return new ExpansionContext(new RenderContext(new ArrayPlaceholderProvider([])), new MonospaceMetric());
	}

	/** @return list<array{string,string}> */
	private static function colored(Gradient $gradient, Node ...$children): array {
		$result = [];
		foreach ($gradient->colored(self::context(), ...$children)->children as $child) {
			self::assertInstanceOf(Color::class, $child);
			$text = $child->children[0] ?? null;
			self::assertInstanceOf(Text::class, $text);
			$result []= [$child->hex, $text->text];
		}
		return $result;
	}
}
