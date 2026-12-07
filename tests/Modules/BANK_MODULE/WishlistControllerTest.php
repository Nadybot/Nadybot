<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\BANK_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\BANK_MODULE\{Wish, WishFulfilment, WishlistController};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(WishlistController::class)]
class WishlistControllerTest extends TestCase {
	/** @return iterable<string,array{int,list<int>,?string}> */
	public static function amounts(): iterable {
		yield 'single item' => [1, [], null];
		yield 'single item, fulfilled' => [1, [1], null];
		yield 'nothing given yet' => [3, [], '3 '];
		yield 'partly given' => [3, [1], '2 of 3 '];
		yield 'partly given twice' => [3, [1, 1], '1 of 3 '];
		yield 'all given' => [3, [3], '0 of 3 '];
		yield 'more given than wished' => [3, [5], '0 of 3 '];
	}

	/** @param list<int> $given */
	#[Test]
	#[DataProvider('amounts')]
	public function prefixesTheRemainingAmount(int $amount, array $given, ?string $expected): void {
		$wish = new Wish(created_by: 'Nady', item: 'Infuser', amount: $amount);
		foreach ($given as $num) {
			$wish->fulfilments->push(new WishFulfilment($wish->id, 'Nadya', $num));
		}
		$method = new ReflectionMethod(WishlistController::class, 'amountPrefix');
		$this->assertSame($expected, $method->invoke(null, $wish));
	}

	#[Test]
	public function describesAFulfilmentWithItsDate(): void {
		$wish = new Wish(created_by: 'Nady', item: 'Infuser', amount: 3);
		$fulfilment = new WishFulfilment($wish->id, 'Nadya', 2, 1_700_000_000);
		$method = new ReflectionMethod(WishlistController::class, 'fulfilmentText');
		$text = $method->invoke(null, $fulfilment);
		$this->assertInstanceOf(InlineContent::class, $text);
		$this->assertSame(
			'2 given by Nadya on <datetime value="2023-11-14T22:13:20Z"/>',
			$this->render($text),
		);
	}

	private function render(InlineContent $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(B::p($content)), $context));
	}
}
