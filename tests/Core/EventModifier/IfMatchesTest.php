<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\EventModifier;

use Nadybot\Core\EventModifier\IfMatches;
use Nadybot\Core\Routing\RoutableEvent;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(IfMatches::class)]
class IfMatchesTest extends TestCase {
	/** @return iterable<string,array{IfMatches,string,bool}> */
	public static function filters(): iterable {
		yield 'text ignores the case' => [new IfMatches(['alice']), 'Hi Alice', true];
		yield 'text with the case' => [new IfMatches(['alice'], caseSensitive: true), 'Hi Alice', false];
		yield 'regexp ignores the case' => [new IfMatches(['al.ce'], isRegexp: true), 'Hi Alice', true];
		yield 'regexp with the case' => [new IfMatches(['al.ce'], caseSensitive: true, isRegexp: true), 'Hi Alice', false];
		yield 'regexp with the right case' => [new IfMatches(['Al.ce'], caseSensitive: true, isRegexp: true), 'Hi Alice', true];
		yield 'any of the texts' => [new IfMatches(['bob', 'alice']), 'Hi Alice', true];
		yield 'inverse drops matches' => [new IfMatches(['alice'], inverse: true), 'Hi Alice', false];
		yield 'inverse keeps the rest' => [new IfMatches(['bob'], inverse: true), 'Hi Alice', true];
	}

	#[Test]
	#[DataProvider('filters')]
	public function itRoutesOnlyMatchingMessages(IfMatches $filter, string $message, bool $routed): void {
		$event = new RoutableEvent(RoutableEvent::TYPE_MESSAGE, data: $message);
		$this->assertSame($routed ? $event : null, $filter->modify($event));
	}
}
