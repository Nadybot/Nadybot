<?php declare(strict_types=1);

namespace Nadybot\Modules\NOTES_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\WindowBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter as Par,
	BuddylistManager,
	CmdContext,
	Collection,
	CommandAlias,
	CommandManager,
	DB,
	Events\JoinMyPrivEvent,
	Events\LogonEvent,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\PREFERENCES\Preferences,
	Nadybot,
	ParamClass\PUuid,
	Types\AccessLevel,
};
use Nadybot\Core\Modules\ALTS\AltNewMainEvent;
use Psr\Log\LoggerInterface;

/**
 * @author Tyrence (RK2)
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations('Migrations/Notes'),
	NCA\DefineCommand(
		command: 'notes',
		accessLevel: AccessLevel::Guild,
		description: 'Displays, adds, or removes a note from your list',
		alias: 'note'
	),
	NCA\DefineCommand(
		command: 'reminders',
		accessLevel: AccessLevel::Guild,
		description: 'Displays, adds, or removes a reminder from your list',
		alias: 'reminder'
	),
	NCA\DefineCommand(
		command: 'reminderformat',
		accessLevel: AccessLevel::Guild,
		description: 'Displays or changes the reminder format for oneself',
	),
]
class NotesController extends ModuleInstance {
	/** @var string */
	public const string FORMAT_GROUPED = 'grouped';

	/** @var string */
	public const string FORMAT_INDIVIDUAL = 'individual';

	/** @var string */
	public const string FORMAT_INDIVIDUAL2 = 'individual2';

	/** @var string */
	public const string DEFAULT_REMINDER_FORMAT = self::FORMAT_INDIVIDUAL;

	/** @var list<string> */
	public const array VALID_FORMATS = [
		self::FORMAT_GROUPED,
		self::FORMAT_INDIVIDUAL,
		self::FORMAT_INDIVIDUAL2,
	];

	/** How to display reminder-links in notes */
	#[NCA\Setting\Options(options: [
		'off' => 0,
		'compact' => 1,
		'verbose' => 2,
	])]
	public int $reminderFormat = 2;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private Preferences $preferences;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandAlias->register($this->moduleName, 'notes rem', 'reminders rem');
	}

	/** Show all your notes */
	#[NCA\HandlesCommand('notes')]
	#[NCA\Help\Group('notes')]
	public function notesListCommand(CmdContext $context): void {
		$altInfo = $this->altsController->getAltInfo($context->char->name);
		$main = $altInfo->getValidatedMain($context->char->name);

		$this->assignNotesToMain($main, $context->char->name);

		$notes = $this->readNotes($main, false);
		$count = count($notes);

		if ($count === 0) {
			$context->reply(B::text("No notes for {$context->char->name}."));
			return;
		}
		$context->reply(
			B::window("Notes for {$context->char->name} ({$count})")
				->add(...$this->renderNotes($notes, $context->char->name))
				->asDocument()
		);
	}

	/** Show all your notes with reminders */
	#[NCA\HandlesCommand('reminders')]
	#[NCA\Help\Group('notes')]
	public function remindersListCommand(CmdContext $context): void {
		$altInfo = $this->altsController->getAltInfo($context->char->name);
		$main = $altInfo->getValidatedMain($context->char->name);

		$this->assignNotesToMain($main, $context->char->name);

		$notes = $this->readNotes($main, true);
		$count = count($notes);

		if ($count === 0) {
			$context->reply(B::text("No reminders for {$context->char->name}."));
			return;
		}
		$context->reply(
			B::window("Reminders for {$context->char->name} ({$count})")
				->add(
					...$this->renderNotes($notes, $context->char->name),
				)
				->add(B::p(B::i(
					"Reminders are sent every time you logon or enter the bot's private channel. ",
					'To change the format in which the bot sends reminders, you can use the ',
					B::cmd('reminderformat'),
					' command.',
				)))
				->asDocument()
		);
	}

	/** Save a note into the database and return the id */
	public function saveNote(string $noteText, string $sender, int $reminder=0): int {
		$altInfo = $this->altsController->getAltInfo($sender);
		$main = $altInfo->getValidatedMain($sender);
		$note = new Note(
			added_by: $sender,
			owner: $main,
			note: StoredText::fromAoml($noteText),
			reminder: $reminder,
		);

		return $this->db->insert($note);
	}

	/** Add a new note to your list */
	#[NCA\HandlesCommand('notes')]
	#[NCA\Help\Group('notes')]
	public function notesAddCommand(
		CmdContext $context,
		#[Par\Str('add')] string $action,
		string $note
	): void {
		$this->saveNote($note, $context->char->name);
		$context->reply(B::success('Note added successfully.'));
	}

	/** Add a note and be reminded about it on logon */
	#[NCA\HandlesCommand('reminders')]
	#[NCA\Help\Group('notes')]
	public function reminderAddCommand(
		CmdContext $context,
		#[Par\StrChoice('add', 'addall', 'addself')] string $action,
		string $note
	): void {
		$reminder = Note::REMIND_ALL;
		if ($action === 'addself') {
			$reminder = Note::REMIND_SELF;
		}
		$this->saveNote($note, $context->char->name, $reminder);
		$context->reply(B::success('Reminder added successfully.'));
	}

	/** Remove a note from your list */
	#[NCA\HandlesCommand('notes')]
	#[NCA\Help\Group('notes')]
	public function notesRemoveCommand(
		CmdContext $context,
		#[Par\Remove] string $action,
		PUuid $id
	): void {
		$id = $id();
		$altInfo = $this->altsController->getAltInfo($context->char->name);
		$main = $altInfo->getValidatedMain($context->char->name);

		$numRows = $this->db->table(Note::getTable())
			->where('id', $id)
			->where('owner', $main)
			->delete();
		$context->reply(
			($numRows === 0)
				? B::error('Note could not be found or note does not belong to you.')
				: B::success('Note deleted successfully.')
		);
	}

	/** Change the reminder type of a note */
	#[NCA\HandlesCommand('reminders')]
	#[NCA\Help\Group('notes')]
	#[NCA\Help\Epilogue(
		'<section title="Reminder types"><dl>'.
		'<dt>self</dt><dd>Be reminded only on the character who created the note/reminder</dd>'.
		'<dt>all</dt><dd>Be reminded on all your alts</dd>'.
		"<dt>off</dt><dd>Don't be reminded</dd>".
		'</dl></section>'
	)]
	public function reminderSetCommand(
		CmdContext $context,
		#[Par\Str('set')] string $action,
		#[Par\StrChoice('all', 'self', 'off')] string $type,
		PUuid $id
	): void {
		$id = $id();
		$reminder = Note::REMIND_ALL;
		if ($type === 'self') {
			$reminder = Note::REMIND_SELF;
		} elseif ($type === 'off') {
			$reminder = Note::REMIND_NONE;
		}
		$altInfo = $this->altsController->getAltInfo($context->char->name);
		$main = $altInfo->getValidatedMain($context->char->name);
		$updated = $this->db->table(Note::getTable())
			->where('id', $id)
			->where('owner', $main)
			->update(['reminder' => $reminder]);
		if (!$updated) {
			$context->reply(B::formatError('No note or reminder <kbd>{id}</kbd> found for you.', id: $id));
			return;
		}
		$context->reply(B::success('Reminder changed successfully.'));
	}

	/** Sends a tell to players on logon showing their reminders */
	#[NCA\HandlesEvent]
	public function showRemindersOnLogonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->chatBot->isReady()
			|| $eventObj->wasOnline !== false
		) {
			return;
		}
		$this->showReminders($sender);
	}

	/** Show reminders when joining the private channel */
	#[NCA\HandlesEvent]
	public function showRemindersOnPrivJoinEvent(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;
		if ($this->buddylistManager->isOnline($sender)) {
			return;
		}
		$this->showReminders($sender);
	}

	public function getReminderFormat(string $sender): string {
		$altInfo = $this->altsController->getAltInfo($sender);
		$main = $altInfo->getValidatedMain($sender);
		$reminderFormat = $this->preferences->get($main, 'reminder_format');
		if ($reminderFormat === null || $reminderFormat === '') {
			$reminderFormat = static::DEFAULT_REMINDER_FORMAT;
		}
		return $reminderFormat;
	}

	/** Move reminder format to new main */
	#[NCA\HandlesEvent]
	public function moveReminderFormat(AltNewMainEvent $event): void {
		$reminderFormat = $this->preferences->get($event->alt, 'reminder_format');
		if ($reminderFormat === null || $reminderFormat === '') {
			return;
		}
		$this->preferences->delete($event->alt, 'reminder_format');
		$this->preferences->save($event->main, 'reminder_format', $reminderFormat);
		$this->logger->notice('Moved reminder format from {alt} to {main}.', [
			'alt' => $event->alt,
			'main' => $event->main,
		]);
	}

	/**
	 * Render the reminder message for $sender, reminding about the $notes
	 *
	 * @param string                   $format The format to render the messages with
	 * @param iterable<array-key,Note> $notes  The notes we are reminded about
	 *
	 * @return InlineContent The rendered message, one line per reminder
	 */
	public function getReminderMessage(string $format, iterable $notes): InlineContent {
		$notes = new Collection($notes);
		$lines = $notes->map(function (Note $note) use ($format): InlineContent {
			$text = B::strong(StoredText::display($this->markup, $note->note));
			if ($format === static::FORMAT_GROUPED) {
				return B::text("For {$note->added_by}: ", $text);
			}
			$addedBy = ($format === static::FORMAT_INDIVIDUAL2) ? B::yellow($note->added_by) : $note->added_by;
			return B::text(':: ', B::red('Reminder for ', $addedBy), ' :: ', $text);
		})->toList();
		if ($format === static::FORMAT_GROUPED) {
			array_unshift($lines, B::text(':: ', B::red(count($lines) > 1 ? 'Reminders' : 'Reminder'), ' ::'));
		}
		return B::join($lines, B::br());
	}

	/** Show the format of your reminder */
	#[NCA\HandlesCommand('reminderformat')]
	#[NCA\Help\Group('notes')]
	public function reminderformatShowCommand(CmdContext $context): void {
		$reminderFormat = $this->getReminderFormat($context->char->name);
		$context->reply(B::format(
			'Your reminder format is <strong>{choice}</strong> :: [{details}]',
			choice: $reminderFormat,
			details: $this->reminderFormatsWindow($context->char->name, $reminderFormat)->link('Details'),
		));
	}

	/** The available reminder formats, each with an example and a link to use it */
	public function reminderFormatsWindow(string $sender, string $active): WindowBuilder {
		$exampleNotes = [
			new Note(
				added_by: $sender,
				owner: $sender,
				note: 'Example text about something super important',
			),
			new Note(
				added_by: 'Nadyita',
				owner: 'Nadyita',
				note: "Don't forget to buy grenades!",
			),
		];
		$window = B::window('The available reminder formats')
			->add(
				B::p(
					"When you logon or enter the bot's private channel, the bot will ".
					'send you a tell with all your reminders.'
				),
				B::p('You can choose between one of the following formats what this tell should look like:'),
			);
		foreach (static::VALID_FORMATS as $format) {
			$window->add(
				B::pagebreak(),
				B::section(
					B::text(
						"{$format} [",
						B::cmd("reminderformat {$format}", 'use this'),
						']',
						($active === $format) ? B::text(' (', B::strong('active'), ')') : null,
					),
					B::p($this->getReminderMessage($format, $exampleNotes)),
				),
			);
		}
		return $window->add(B::p(B::i('Your reminder format preference is the same for all of your alts.')));
	}

	/** Change the format of your reminder */
	#[NCA\HandlesCommand('reminderformat')]
	#[NCA\Help\Group('notes')]
	public function reminderformatChangeCommand(CmdContext $context, string $format): void {
		$format = strtolower($format);
		$formats = static::VALID_FORMATS;
		if (!in_array($format, $formats, true)) {
			$context->reply(B::formatError(
				'Valid options are {formats}.',
				formats: B::join(array_map(B::strong(...), $formats), ', ', ' and '),
			));
			return;
		}
		$altInfo = $this->altsController->getAltInfo($context->char->name);
		$main = $altInfo->getValidatedMain($context->char->name);
		$this->preferences->save($main, 'reminder_format', $format);
		$context->reply(B::formatSuccess('Your reminder format has been set to <strong>{choice}</strong>.', choice: $format));
	}

	#[
		NCA\NewsTile(
			name: 'notes',
			description: "Shows you how many notes you have for this character\n".
				'as well with a link to show them',
			example: "<header2>Notes<end>\n".
				'<tab>You have <highlight>2 notes<end> [<u>show</u>]'
		)
	]
	public function notesNewsTile(string $sender): ?Content {
		$altInfo = $this->altsController->getAltInfo($sender);
		$main = $altInfo->getValidatedMain($sender);

		$this->assignNotesToMain($main, $sender);

		$notes = $this->readNotes($main, false);
		$count = count($notes);

		if ($count === 0) {
			return null;
		}
		return B::section('Notes', B::p(
			'You have ',
			B::strong(B::count($count, 'note')),
			' [',
			B::cmd('notes', 'show'),
			']',
		));
	}

	/**
	 * One note with a link to remove it and, depending on the format, links to set its reminder
	 *
	 * @param int $format 0: no reminder links, 1: compact, 2: verbose
	 */
	public function renderNote(Note $note, int $format): InlineContent {
		$text = StoredText::display($this->markup, $note->note);
		$remove = B::text('[', B::cmd("notes rem {$note->id}", 'remove'), ']');
		return match ($format) {
			1 => B::text($remove, ' ', $text, ' ', $this->renderReminderLinks($note, $format)),
			2 => B::text(B::strong($text), ' ', $remove, ' Reminders: ', $this->renderReminderLinks($note, $format)),
			default => B::text($remove, ' ', $text),
		};
	}

	/** Make sure all notes with owner $sender are assigned to the main */
	protected function assignNotesToMain(string $main, string $sender): void {
		if ($main === $sender) {
			return;
		}
		// convert all notes to be assigned to the main
		$this->db->table(Note::getTable())
			->where('owner', $sender)
			->update(['owner' => $main]);
	}

	/**
	 * Read all notes or reminders for player $main
	 *
	 * @return list<Note>
	 */
	protected function readNotes(string $main, bool $remindersOnly=false): array {
		return $this->db->table(Note::getTable())
			->where('owner', $main)
			->where('reminder', '>', $remindersOnly ? 0 : -1)
			->orderBy('added_by')
			->orderByDesc('dt')
			->asObjArr(Note::class);
	}

	/**
	 * Render notes as one section per author
	 *
	 * @param iterable<Note> $notes
	 *
	 * @return list<Content>
	 */
	protected function renderNotes(iterable $notes, string $sender): array {
		$format = $this->reminderFormat;
		if (!$this->commandManager->cmdExecutable('reminders', $sender)) {
			$format = 0;
		}

		/** @var array<string,list<Note>> */
		$byAuthor = [];
		foreach ($notes as $note) {
			$byAuthor[$note->added_by] ??= [];
			$byAuthor[$note->added_by] []= $note;
		}
		$blocks = [];
		foreach ($byAuthor as $author => $authorNotes) {
			$list = B::ul();
			foreach ($authorNotes as $note) {
				$list->addItem($this->renderNote($note, $format));
			}
			if (count($blocks) > 0) {
				$blocks []= B::pagebreak();
			}
			$blocks []= B::section($author, $list);
		}
		return $blocks;
	}

	protected function renderReminderLinks(Note $note, int $format): InlineContent {
		$labels = ($format === 1) ? ['O', 'S', 'A'] : ['off', 'self', 'all'];
		$links = [
			(($note->reminder & Note::REMIND_ALL) === 0)
				? B::cmd("reminders set all {$note->id}", $labels[Note::REMIND_ALL])
				: B::on($labels[Note::REMIND_ALL]),
			(($note->reminder & Note::REMIND_SELF) === 0)
				? B::cmd("reminders set self {$note->id}", $labels[Note::REMIND_SELF])
				: B::yellow($labels[Note::REMIND_SELF]),
			($note->reminder !== Note::REMIND_NONE)
				? B::cmd("reminders set off {$note->id}", $labels[Note::REMIND_NONE])
				: B::off($labels[Note::REMIND_NONE]),
		];
		if ($format === 1) {
			return B::text('(', B::join($links, '|'), ')');
		}
		return B::text('[', B::join($links, '] ['), ']');
	}

	/** Show all reminder for character $sender */
	protected function showReminders(string $sender): void {
		$altInfo = $this->altsController->getAltInfo($sender);
		$main = $altInfo->getValidatedMain($sender);
		$notes = $this->readNotes($main, true);
		$notes = array_filter(
			$notes,
			static function (Note $note) use ($sender): bool {
				return $note->reminder === Note::REMIND_ALL || $note->added_by === $sender;
			}
		);
		if (!count($notes)) {
			return;
		}
		$reminderFormat = $this->getReminderFormat($sender);
		$msg = $this->getReminderMessage($reminderFormat, $notes);
		$this->chatBot->sendMassTell($msg, $sender);
	}
}
