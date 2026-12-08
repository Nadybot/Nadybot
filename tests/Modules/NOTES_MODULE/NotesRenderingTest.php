<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\NOTES_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Markup;
use Nadybot\Modules\NOTES_MODULE\{Link, LinksController, Note, NotesController, OrgNote, OrgNotesController};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

#[CoversClass(NotesController::class)]
#[CoversClass(LinksController::class)]
#[CoversClass(OrgNotesController::class)]
class NotesRenderingTest extends TestCase {
	private const string ID = '01a254c4-9bd5-73ff-9a36-a81c17d66e4c';

	/** @return iterable<string,array{int,int,string}> */
	public static function noteFormats(): iterable {
		$remove = '[<cmd label="remove">notes rem ' . self::ID . '</cmd>]';
		yield 'no reminder links' => [0, Note::REMIND_ALL, $remove . ' Buy <item id="1/2" ql="3">Grenade</item>'];
		yield 'compact' => [
			1,
			Note::REMIND_ALL,
			$remove . ' Buy <item id="1/2" ql="3">Grenade</item> (<on>A</on>|'.
				'<cmd label="S">reminders set self ' . self::ID . '</cmd>|'.
				'<cmd label="O">reminders set off ' . self::ID . '</cmd>)',
		];
		yield 'verbose' => [
			2,
			Note::REMIND_NONE,
			'<strong>Buy <item id="1/2" ql="3">Grenade</item></strong> ' . $remove . ' Reminders: '.
				'[<cmd label="all">reminders set all ' . self::ID . '</cmd>] '.
				'[<cmd label="self">reminders set self ' . self::ID . '</cmd>] [<off>off</off>]',
		];
	}

	#[Test]
	#[DataProvider('noteFormats')]
	public function showsANoteInTheChosenFormat(int $format, int $reminder, string $expected): void {
		$note = self::note('Buy <item id="1/2" ql="3">Grenade</item>', 'Nady', $reminder);
		$this->assertSame($expected, self::render($this->notes()->renderNote($note, $format)));
	}

	/** @return iterable<string,array{string,string}> */
	public static function reminderFormats(): iterable {
		yield 'grouped' => [
			NotesController::FORMAT_GROUPED,
			":: <red>Reminders</red> ::\nFor Nady: <strong>Buy grenades</strong>\nFor Tara: <strong>Tara &amp; Pande</strong>",
		];
		yield 'individual' => [
			NotesController::FORMAT_INDIVIDUAL,
			":: <red>Reminder for Nady</red> :: <strong>Buy grenades</strong>\n".
				':: <red>Reminder for Tara</red> :: <strong>Tara &amp; Pande</strong>',
		];
		yield 'individual2' => [
			NotesController::FORMAT_INDIVIDUAL2,
			":: <red>Reminder for <yellow>Nady</yellow></red> :: <strong>Buy grenades</strong>\n".
				':: <red>Reminder for <yellow>Tara</yellow></red> :: <strong>Tara &amp; Pande</strong>',
		];
	}

	#[Test]
	#[DataProvider('reminderFormats')]
	public function remindsInTheChosenFormat(string $format, string $expected): void {
		$message = $this->notes()->getReminderMessage(
			$format,
			[self::note('Buy grenades', 'Nady'), self::note('Tara &amp; Pande', 'Tara')],
		);
		$this->assertSame($expected, self::render($message));
	}

	#[Test]
	public function groupsASingleReminderUnderASingularTitle(): void {
		$message = $this->notes()->getReminderMessage(NotesController::FORMAT_GROUPED, [self::note('x', 'Nady')]);
		$this->assertStringStartsWith(':: <red>Reminder</red> ::', self::render($message));
	}

	#[Test]
	public function decodesTheEntitiesOfAUrl(): void {
		$this->assertSame('https://example.com/?a=1&b=2', LinksController::url('https://example.com/?a=1&amp;b=2'));
	}

	#[Test]
	public function showsALinkWithItsDescription(): void {
		$links = new LinksController();
		self::inject($links, 'markup', self::markup());
		$link = new Link(
			name: 'Nady',
			website: 'https://example.com/?a=1&b=2',
			comments: 'Tara &amp; Pande',
			id: Uuid::fromString(self::ID),
		);
		$this->assertSame(
			'[<url href="https://example.com/?a=1&amp;b=2">visit</url>] <strong>Tara &amp; Pande</strong> '.
				'(by Nady) [<cmd label="remove">links rem ' . self::ID . '</cmd>]',
			self::render($links->renderLink($link)),
		);
	}

	#[Test]
	public function showsTheRemoveLinkOfAnOrgNoteOnlyIfAllowed(): void {
		$orgNotes = new OrgNotesController();
		self::inject($orgNotes, 'markup', self::markup());
		$note = new OrgNote(added_by: 'Nady', note: 'HEUREKA', added_on: 1_796_716_800, id: Uuid::fromString(self::ID));
		$line = '<strong>HEUREKA</strong> (by Nady on <datetime value="2026-12-08T08:00:00Z"/>)';
		$this->assertSame($line, self::render($orgNotes->renderOrgNote($note, false)));
		$this->assertSame(
			$line . ' [<cmd label="remove">orgnote rem ' . self::ID . '</cmd>]',
			self::render($orgNotes->renderOrgNote($note, true)),
		);
	}

	private function notes(): NotesController {
		$notes = new NotesController();
		self::inject($notes, 'markup', self::markup());
		return $notes;
	}

	private static function note(string $text, string $author, int $reminder=Note::REMIND_NONE): Note {
		return new Note(owner: 'Nady', added_by: $author, note: $text, reminder: $reminder, id: Uuid::fromString(self::ID));
	}

	private static function markup(): Markup {
		$markup = new Markup();
		self::inject($markup, 'logger', new NullLogger());
		return $markup;
	}

	private static function inject(object $instance, string $name, object $value): void {
		(new \ReflectionProperty($instance::class, $name))->setValue($instance, $value);
	}

	private static function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
