<?php declare(strict_types=1);

namespace Nadybot\Modules\NOTES_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	EventManager,
	Exceptions\InsufficientAccessException,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Modules\ALTS\AltsController,
	ParamClass\PUuid,
	Types\AccessLevel,
};
use Ramsey\Uuid\Uuid;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/OrgNotes'),
	NCA\DefineCommand(
		command: 'orgnotes',
		accessLevel: AccessLevel::Guild,
		description: 'Displays, adds, or removes a note from your list',
		alias: 'orgnote'
	),
]
class OrgNotesController extends ModuleInstance {
	/** Rank required to delete other people's org notes */
	#[NCA\Setting\Rank]
	public AccessLevel $orgnoteDeleteOtherRank = AccessLevel::Mod;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private Markup $markup;

	/**
	 * Get all org notes
	 *
	 * @return Collection<int,OrgNote>
	 */
	public function getOrgNotes(): Collection {
		return $this->db->table(OrgNote::getTable())
			->asObj(OrgNote::class);
	}

	/** Get a single org note */
	public function getOrgNote(\Stringable|string $id): ?OrgNote {
		return $this->db->table(OrgNote::getTable())
			->where('id', (string)$id)
			->firstObj(OrgNote::class);
	}

	public function createOrgNote(string $creator, InlineContent $text, bool $forceSync=false): OrgNote {
		$note = new OrgNote(
			added_by: $creator,
			note: StoredText::fromContent($text),
		);
		$this->db->insert($note);

		$event = SyncOrgNoteEvent::fromOrgNote($note);
		$event->forceSync = $forceSync;
		$this->eventManager->dispatch($event);
		return $note;
	}

	/** Delete an org note form the DB and return success status */
	public function removeOrgNote(OrgNote $note, bool $forceSync=false): bool {
		$success = $this->db->table(OrgNote::getTable())->delete($note->id) > 0;
		if (!$success) {
			return false;
		}
		$event = new SyncOrgNoteDeleteEvent(
			uuid: $note->id->toString(),
			forceSync: $forceSync,
		);
		$this->eventManager->dispatch($event);
		return true;
	}

	/**
	 * Delete the given org note with the rights of $actor
	 *
	 * @throws InsufficientAccessException if no right to delete note
	 */
	public function removeOrgNoteId(\Stringable|string $noteId, string $actor, bool $forceSync=false): bool {
		$note = $this->getOrgNote($noteId);
		if (!isset($note)) {
			return false;
		}
		if (!$this->canDeleteOrgNote($note, $actor)) {
			throw new InsufficientAccessException(
				"Only {$this->orgnoteDeleteOtherRank->displayName()} or higher can delete other ".
				"members' notes."
			);
		}
		return $this->removeOrgNote($note, $forceSync);
	}

	/** List all organization-wide notes */
	#[NCA\HandlesCommand('orgnotes')]
	public function cmdShowOrgNotes(CmdContext $context): void {
		$notes = $this->getOrgNotes();
		if ($notes->isEmpty()) {
			$context->reply(B::text('Org notes (0)'));
			return;
		}
		$list = B::ul();
		foreach ($notes as $note) {
			$list->addItem($this->renderOrgNote($note, $this->canDeleteOrgNote($note, $context->char->name)));
		}
		$context->reply(
			B::window('Org notes (' . $notes->count() . ')')
				->add(B::section('Notes in your org/alliance', $list))
				->asDocument()
		);
	}

	/** One org note: the text, who added it when, and a link to remove it if allowed */
	public function renderOrgNote(OrgNote $note, bool $canDelete): InlineContent {
		return B::text(
			B::strong(StoredText::display($this->markup, $note->note)),
			" (by {$note->added_by} on ",
			B::datetime($note->added_on),
			')',
			$canDelete ? B::text(' [', B::cmd("orgnote rem {$note->id}", 'remove'), ']') : null,
		);
	}

	/** Create a new, organization-wide notes */
	#[NCA\HandlesCommand('orgnotes')]
	public function cmdAddOrgNote(
		CmdContext $context,
		#[NCA\Parameter\Str('add', 'new', 'create')] string $action,
		InlineContent $text
	): void {
		$note = $this->createOrgNote($context->char->name, $text, $context->forceSync);
		$context->reply(B::formatSuccess('Note <strong>{id}</strong> created.', id: $note->id->toString()));
	}

	/** Remove an organization-wide note */
	#[NCA\HandlesCommand('orgnotes')]
	public function cmdRemOrgNote(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action,
		PUuid $id
	): void {
		$id = $id();
		try {
			$removed = $this->removeOrgNoteId($id, $context->char->name, $context->forceSync);
		} catch (InsufficientAccessException $e) {
			$context->reply(B::error($e->getMessage()));
			return;
		}
		if ($removed) {
			$context->reply(B::formatSuccess('Org note <kbd>{id}</kbd> deleted.', id: $id));
			return;
		}
		$context->reply(B::formatError('No org note <kbd>{id}</kbd> found.', id: $id));
	}

	/** Sync externally created org notes */
	#[NCA\HandlesEvent]
	public function processOrgNoteSyncEvent(SyncOrgNoteEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$note = $event->toOrgNote();
		$id = $this->db->table(OrgNote::getTable())
			->where('uuid', $event->uuid)
			->pluckStrings('id')
			->first();
		if (isset($id)) {
			$note->id = Uuid::fromString($id);
			$this->db->update($note);
		} else {
			$this->db->insert($note);
		}
	}

	/** Sync externally deleted org notes */
	#[NCA\HandlesEvent]
	public function processNewsDeleteSyncEvent(SyncOrgNoteDeleteEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$this->db->table(OrgNote::getTable())
			->where('uuid', $event->uuid)
			->delete();
	}

	/** Check if $actor has sufficient rights to delete $note */
	protected function canDeleteOrgNote(OrgNote $note, string $actor): bool {
		$isAdmin = $this->accessManager->checkSingleAccess(
			$actor,
			$this->orgnoteDeleteOtherRank,
		);
		if ($isAdmin) {
			return true;
		}
		$actorMain = $this->altsController->getMainOf($actor);
		$noteMain = $this->altsController->getMainOf($note->added_by);
		return $actorMain === $noteMain;
	}
}
