<?php declare(strict_types=1);

namespace Nadybot\Modules\NOTES_MODULE;

use AO\Markup\{Build as B, InlineContent};
use InvalidArgumentException;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter as Par,
	CmdContext,
	Config\BotConfig,
	DB,
	ExportCharacter,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	ParamClass\PUuid,
	Types\AccessLevel,
	Types\ExporterInterface,
	Types\ImporterInterface,
};
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Links'),
	NCA\Exporter('links'),
	NCA\Importer('links', ExportLink::class),
	NCA\DefineCommand(
		command: 'links',
		accessLevel: AccessLevel::Guild,
		description: 'Displays, adds, or removes links from the org link list',
	),
]
class LinksController extends ModuleInstance implements ImporterInterface, ExporterInterface {
	/** Enable full urls in the link list output */
	#[NCA\Setting\Boolean]
	public bool $showfullurls = false;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private Markup $markup;

	/** A URL the game client sent, without its entities */
	public static function url(string $aoml): string {
		return html_entity_decode($aoml, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
	}

	/** Show all links */
	#[NCA\HandlesCommand('links')]
	public function linksListCommand(CmdContext $context): void {
		$links = $this->db->table(Link::getTable())
			->orderBy('name')
			->asObj(Link::class);
		if ($links->count() === 0) {
			$context->reply(B::text('No links found.'));
			return;
		}

		$list = B::ul();
		foreach ($links as $link) {
			$list->addItem($this->renderLink($link));
		}
		$context->reply(B::window('Links')->add(B::section('All my links', $list))->asDocument());
	}

	/** One link of the list: the URL, its description, who added it and a link to remove it */
	public function renderLink(Link $link): InlineContent {
		return B::text(
			$this->showfullurls
				? B::url($link->website, $link->website)
				: B::text('[', B::url($link->website, 'visit'), ']'),
			' ',
			B::strong(StoredText::display($this->markup, $link->comments)),
			" (by {$link->name}) [",
			B::cmd("links rem {$link->id}", 'remove'),
			']',
		);
	}

	/** Add a link to the list */
	#[NCA\HandlesCommand('links')]
	public function linksAddCommand(
		CmdContext $context,
		#[Par\Str('add')] string $action,
		#[Par\WordStr] string $url,
		string $comments
	): void {
		$website = self::url($url);
		if (filter_var($website, \FILTER_VALIDATE_URL) === false) {
			$context->reply(B::formatError('<kbd>{url}</kbd> is not a valid URL.', url: $website));
			return;
		}

		$this->db->insert(new Link(
			name: $context->char->name,
			website: $website,
			comments: StoredText::fromAoml($comments),
			dt: time(),
		));
		$context->reply(B::success('Link added successfully.'));
	}

	/** Remove a link from the list */
	#[NCA\HandlesCommand('links')]
	public function linksRemoveCommand(CmdContext $context, #[Par\Remove] string $action, PUuid $id): void {
		$id = $id();

		$obj = $this->db->table(Link::getTable())
			->where('id', $id)
			->firstObj(Link::class);
		if ($obj === null) {
			$context->reply(B::formatError('Link with ID <kbd>{id}</kbd> could not be found.', id: $id));
		} elseif ($obj->name === $context->char->name
			|| $this->accessManager->compareCharacterAccessLevels($context->char->name, $obj->name) > 0) {
			$this->db->table(Link::getTable())->delete($id);
			$context->reply(B::formatSuccess('Link with ID <kbd>{id}</kbd> deleted successfully.', id: $id));
		} else {
			$context->reply(B::formatError(
				'You do not have permission to delete links added by <strong>{name}</strong>.',
				name: $obj->name,
			));
		}
	}

	/** @return list<ExportLink> */
	public function export(DB $db, LoggerInterface $logger): array {
		return $db->table(Link::getTable())
			->asObj(Link::class)
			->map(static function (Link $link): ExportLink {
				return new ExportLink(
					createdBy: new ExportCharacter(name: $link->name),
					creationTime: $link->dt,
					url: $link->website,
					description: StoredText::toBbml($link->comments),
				);
			})->toList();
	}

	public function import(DB $db, LoggerInterface $logger, array $data, array $rankMap): void {
		$logger->notice('Importing {num_links} links', [
			'num_links' => count($data),
		]);
		$db->awaitBeginTransaction();
		try {
			$logger->notice('Deleting all links');
			$db->table(Link::getTable())->truncate();
			foreach ($data as $link) {
				if (!($link instanceof ExportLink)) {
					throw new InvalidArgumentException(__CLASS__ . ':' . __METHOD__ . '() called with wrong data');
				}
				$this->db->insert(new Link(
					name: $link->createdBy?->tryGetName() ?? $this->config->main->character,
					website: $link->url,
					comments: StoredText::fromBbml($link->description ?? ''),
					dt: $link->creationTime ?? null,
				));
			}
		} catch (Throwable $e) {
			$logger->error('{error}. Rolling back changes.', [
				'error' => rtrim($e->getMessage(), '.'),
				'exception' => $e,
			]);
			$db->rollback();
			return;
		}
		$db->commit();
		$logger->notice('All links imported');
	}
}
