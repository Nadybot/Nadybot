<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\EVENTS_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Markup;
use Nadybot\Modules\EVENTS_MODULE\{EventModel, EventsController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

#[CoversClass(EventsController::class)]
class EventsControllerTest extends TestCase {
	private const string ID = '01a254c4-9bd5-73ff-9a36-a81c17d66e4c';
	private const int NOW = 1_800_000_000;

	#[Test]
	public function showsTheNextUpcomingEventFirstAndTheLatestPastEventFirst(): void {
		$xml = self::render(self::events()->renderEvents([
			self::event('Later', self::NOW + 2_000),
			self::event('Next', self::NOW + 1_000),
			self::event('Recent', self::NOW - 1_000),
			self::event('Old', self::NOW - 2_000),
		], self::NOW));
		preg_match_all('/<section title="([^"]+)">/', $xml, $matches);
		$this->assertSame(['Upcoming Events', 'Next', 'Later', 'Past Events', 'Recent', 'Old'], $matches[1]);
	}

	#[Test]
	public function onlyUpcomingEventsCanBeJoined(): void {
		$upcoming = self::render(self::events()->renderEvents([self::event('Raid', null)], self::NOW));
		$this->assertStringContainsString('<cmd label="join">events join ' . self::ID . '</cmd>', $upcoming);
		$this->assertStringContainsString('&lt;Not yet set&gt;', $upcoming);

		$past = self::render(self::events()->renderEvents([self::event('Raid', self::NOW - 1)], self::NOW));
		$this->assertStringNotContainsString('events join', $past);
		$this->assertStringContainsString('<cmd label="0 signed up">events list ' . self::ID . '</cmd>', $past);
	}

	#[Test]
	public function showsStoredMarkupInNameAndDescription(): void {
		$event = self::event('Tom &amp; Jerry', null);
		$event->event_desc = 'Bring <item id="1/2" ql="3">Grenade</item>';
		$xml = self::render(self::events()->renderEvents([$event], self::NOW));
		$this->assertStringContainsString('<section title="Tom &amp; Jerry">', $xml);
		$this->assertStringContainsString('Bring <item id="1/2" ql="3">Grenade</item>', $xml);
	}

	#[Test]
	public function theTileShowsEventsWithoutADateAsSoon(): void {
		$xml = self::render(self::events()->renderTile([self::event('Party', null), self::event('Raid', self::NOW)]));
		$this->assertStringContainsString('<cmd label="see more">events</cmd>', $xml);
		$this->assertStringContainsString('soon: <strong>Party</strong>', $xml);
		$this->assertMatchesRegularExpression('~<datetime value="[^"]+"/>: <strong>Raid</strong>~', $xml);
	}

	private static function event(string $name, ?int $date): EventModel {
		return new EventModel(
			time_submitted: self::NOW,
			submitter_name: 'Nady',
			event_name: $name,
			event_date: $date,
			id: Uuid::fromString(self::ID),
		);
	}

	private static function events(): EventsController {
		$markup = new Markup();
		self::inject($markup, 'logger', new NullLogger());
		$events = new EventsController();
		self::inject($events, 'markup', $markup);
		return $events;
	}

	private static function inject(object $instance, string $name, object $value): void {
		(new \ReflectionProperty($instance::class, $name))->setValue($instance, $value);
	}

	private static function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
