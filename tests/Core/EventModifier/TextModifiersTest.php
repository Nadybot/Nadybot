<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\EventModifier;

use AO\Markup\{Build as B, Content, Document};
use Nadybot\Core\EventModifier\{ChangeMessage, IfHasPrefix, IfMatches};
use Nadybot\Core\Markup;
use Nadybot\Core\Routing\Events\Base;
use Nadybot\Core\Routing\{FilteredMessage, RoutableEvent, RoutableMessage};
use Nadybot\Core\Types\EventModifier;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(ChangeMessage::class)]
#[CoversClass(IfHasPrefix::class)]
#[CoversClass(FilteredMessage::class)]
class TextModifiersTest extends TestCase {
	use CreatesMarkup;

	private Markup $markup;

	/** @return iterable<string,array{EventModifier,string|Content,?string}> */
	public static function modifiers(): iterable {
		$name = B::text('Hi ', B::strong('Alice'), ' & Bob');
		yield 'replace text' => [new ChangeMessage(search: 'Alice', replace: 'Eve'), $name, 'Hi <strong>Eve</strong> &amp; Bob'];
		yield 'replace tags' => [
			new ChangeMessage(search: '<strong>(.+?)</strong>', replace: '<clan>$1</clan>', isRegExp: true),
			$name,
			'Hi <clan>Alice</clan> &amp; Bob',
		];
		yield 'broken replacement' => [new ChangeMessage(search: '<strong>', replace: ''), $name, 'Hi <strong>Alice</strong> &amp; Bob'];
		yield 'add prefix' => [new ChangeMessage(addPrefix: '<red>[x]</red> '), $name, '<red>[x]</red> Hi <strong>Alice</strong> &amp; Bob'];
		yield 'prefix without space' => [new ChangeMessage(addPrefix: '[x]'), 'Hi', '[x]Hi'];
		yield 'broken prefix' => [new ChangeMessage(addPrefix: '<red>[x] '), 'Hi', 'Hi'];
		yield 'prefix is removed' => [new IfHasPrefix('-'), B::text('- Hi ', B::strong('Alice')), 'Hi <strong>Alice</strong>'];
		yield 'prefix is kept' => [new IfHasPrefix('-', trim: false), '-Hi', '-Hi'];
		yield 'no prefix' => [new IfHasPrefix('-'), 'Hi', null];
		yield 'inverse prefix' => [new IfHasPrefix('-', inverse: true), '-Hi', null];
		yield 'inverse without prefix' => [new IfHasPrefix('-', inverse: true), 'Hi', 'Hi'];
		yield 'text of a widget' => [new IfMatches(['1 hr 5 mins']), B::text('In ', B::duration(3_900)), 'In 1 hr 5 mins'];
	}

	#[Test]
	#[DataProvider('modifiers')]
	public function messagesAreAoXml(EventModifier $modifier, string|Content $message, ?string $expected): void {
		$this->inject($modifier);
		$event = $this->markup->routableMessage($message);
		$before = $this->markup->filterText($message);
		$result = $modifier->modify($event);
		if (!isset($expected)) {
			$this->assertNull($result);
			return;
		}
		$this->assertInstanceOf(RoutableMessage::class, $result);
		$this->assertSame($expected, $this->markup->filterText($result->getMarkup()));
		$this->assertSame($before, $this->markup->filterText($event->getMarkup()), 'The original event is unchanged');
	}

	#[Test]
	public function windowsSurviveAChange(): void {
		$modifier = $this->inject(new ChangeMessage(addPrefix: '[x] ', search: 'more', replace: 'less'));
		$event = $this->markup->routableMessage(
			B::document('See ', B::window('Title')->add('some more text')->link('more'))
		);
		$result = $modifier->modify($event);
		$this->assertInstanceOf(RoutableMessage::class, $result);
		$document = $result->getMarkup();
		$this->assertInstanceOf(Document::class, $document);
		$this->assertCount(1, $document->windows);
		$text = $this->markup->filterText($document);
		$this->assertStringStartsWith('[x] See <popup window="window1">less</popup>', $text);
		$this->assertStringContainsString('some less text', $text);
	}

	#[Test]
	public function theMessagesOfEventsStayBbml(): void {
		$event = new RoutableEvent('user', data: new Base('online', message: '-<highlight>Alice<end> is <on>online<end>'));
		$result = $this->inject(new IfHasPrefix('-'))->modify($event);
		$result = $this->inject(new ChangeMessage(search: '<on>online</on>', replace: '<off>away</off>'))->modify($result);
		$this->assertInstanceOf(Base::class, $result?->data);
		$this->assertSame('<highlight>Alice<end> is <off>away<end>', $result->data->message);

		$result = $this->inject(new IfHasPrefix('+'))->modify($event);
		$this->assertInstanceOf(Base::class, $result?->data);
		$this->assertNull($result->data->message);
	}

	protected function setUp(): void {
		$this->markup = $this->createMarkup();
	}

	/**
	 * @template T of EventModifier
	 *
	 * @param T $modifier
	 *
	 * @return T
	 */
	private function inject(EventModifier $modifier): EventModifier {
		$this->setProperties($modifier, ['markup' => $this->markup]);
		if ($modifier instanceof ChangeMessage) {
			$this->setProperties($modifier, ['logger' => new NullLogger()]);
		}
		return $modifier;
	}
}
