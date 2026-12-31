<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use Nadybot\Core\Markup\PopupRemover;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(PopupRemover::class)]
class PopupRemoverTest extends TestCase {
	use CreatesMarkup;

	/** @return iterable<string,array{string,string,string}> The message, without popups, and without their links */
	public static function messages(): iterable {
		$popup = '<popup window="w">more</popup>';
		yield 'no popup' => ['Hi <strong>Alice</strong>', 'Hi <strong>Alice</strong>', 'Hi <strong>Alice</strong>'];
		yield 'at the end' => ["See {$popup}", 'See more', 'See'];
		yield 'in brackets' => ["Raid started [{$popup}] now", 'Raid started [more] now', 'Raid started now'];
		yield 'in the middle' => ["Done. {$popup}, bye", 'Done. more, bye', 'Done., bye'];
		yield 'two popups' => ["A [{$popup}] [{$popup}]", 'A [more] [more]', 'A'];
		yield 'in a style' => ["Hi <strong>Bob {$popup}</strong>!", 'Hi <strong>Bob more</strong>!', 'Hi <strong>Bob</strong>!'];
		yield 'formatted link' => ['See <popup window="w"><clan>it</clan></popup>', 'See <clan>it</clan>', 'See'];
		yield 'nothing else' => [$popup, 'more', ''];
	}

	#[Test]
	#[DataProvider('messages')]
	public function popupsAreRemoved(string $message, string $withText, string $withoutText): void {
		$markup = $this->createMarkup();
		$document = $markup->parse($message . '<window id="w" title="Title">Content</window>');
		foreach ([[false, $withText], [true, $withoutText]] as [$removeLinks, $expected]) {
			$result = (new PopupRemover($removeLinks))->transform($document, $markup->context());
			$this->assertSame($expected, $markup->filterText($result));
			$this->assertCount(0, $result->windows);
		}
	}
}
