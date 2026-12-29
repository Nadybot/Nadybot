<?php declare(strict_types=1);

namespace Nadybot\Modules\NEWS_MODULE;

use Amp\Http\HttpStatus;
use Amp\Http\Server\{Request, Response};
use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\WindowBuilder;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Http,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	CmdContext,
	Collection,
	DB,
	EventManager,
	Events\JoinMyPrivEvent,
	Events\LogonEvent,
	Hydrator,
	Markup,
	ModuleInstance,
	Modules\ALTS\AltsController,
	MyOrg,
	Nadybot,
	ParamClass\PUuid,
	Safe,
	Types\AccessLevel,
	Util,
};
use Nadybot\Modules\WEBSERVER_MODULE\{ApiResponse, WebserverController};
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Commands this class contains:
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'news',
		accessLevel: AccessLevel::Member,
		description: 'Shows news',
	),
	NCA\DefineCommand(
		command: NewsController::CMD_NEWS_MANAGE,
		accessLevel: AccessLevel::Mod,
		description: 'Adds, removes, pins or unpins a news entry',
	),
]
class NewsController extends ModuleInstance {
	public const string CMD_NEWS_MANAGE = 'news add/change/delete';

	/** Maximum number of news items shown */
	#[NCA\Setting\Number(options: [5, 10, 15, 20])]
	public int $numNewsShown = 10;

	/** Layout of the news announcement */
	#[NCA\Setting\Options(options: [
		'Last date' => 1,
		'Latest news' => 2,
	])]
	public int $newsAnnouncementLayout = 1;

	/** Confirmed news count for all alts */
	#[NCA\Setting\Boolean]
	public bool $newsConfirmedForAllAlts = true;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Logger]
	private LoggerInterface $logger;

	/** @return Collection<int,INews> */
	public function getNewsItems(string $player): Collection {
		if ($this->newsConfirmedForAllAlts) {
			$player = $this->altsController->getMainOf($player);
		}
		$query = $this->db->table(News::getTable(), 'n')
			->where('deleted', 0)
			->orderByDesc('sticky')
			->orderByDesc('time')
			->limit($this->numNewsShown)
			->select('n.*')
			->selectSub(
				$this->db->table(NewsConfirmed::getTable(), 'c')
					->whereColumn('c.id', 'n.id')
					->where('c.player', $player)
					->selectRaw('COUNT(*) > 0'),
				'confirmed'
			);
		return $query->asObj(INews::class);
	}

	public function getNews(string $player, bool $onlyUnread=true): ?Document {
		$news = $this->getNewsItems($player);
		if ($onlyUnread) {
			$news = $news->where('confirmed', false);
		}
		if ($news->count() === 0) {
			return null;
		}

		/** @var INews */
		$latestNews = $news->firstOrFail();
		$sticky = null;

		/** @var list<Content> */
		$items = [];
		foreach ($news as $item) {
			/** @var INews $item */
			if ($item->time > $latestNews->time) {
				$latestNews = $item;
			}
			if (isset($sticky) && $sticky !== $item->sticky) {
				$items []= B::hr();
			}
			$items []= $this->renderNewsItem($item);
			$sticky = $item->sticky;
		}

		$latest = $this->db->table(News::getTable())
			->where('deleted', 0)
			->orderByDesc('time')
			->firstObj(News::class);
		if (!isset($latest)) {
			return null;
		}
		$layout = $this->newsAnnouncementLayout;
		if ($layout === 1) {
			$window = $this->newsWindow('News [Last updated at ' . Util::date($latest->time) . ']', $items);
			return $window->asDocument();
		}
		if ($layout === 2) {
			$window = $this->newsWindow('News', $items);
			return B::document(
				B::format(
					'<yellow>NEWS:</yellow> <strong>{news}</strong><br/>By {name} ({date})',
					news: $this->newsText($latestNews->news),
					name: $latestNews->name,
					date: B::datetime($latestNews->time),
				),
				' ',
				$window->link('more'),
			);
		}
		return null;
	}

	/** Sends news to org members logging in */
	#[NCA\HandlesEvent]
	public function logonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;

		if (!$this->chatBot->isReady()
			|| !$this->myOrg->isMember($sender)
			|| $eventObj->wasOnline !== false
			|| !$this->hasRecentNews($sender)
		) {
			return;
		}
		$news = $this->getNews($sender, true);
		if (isset($news)) {
			$this->chatBot->sendMassTell($news, $sender);
		}
	}

	/** Sends news to players joining private channel */
	#[NCA\HandlesEvent]
	public function privateChannelJoinEvent(JoinMyPrivEvent $eventObj): void {
		if (!$this->hasRecentNews($eventObj->sender)) {
			return;
		}
		$news = $this->getNews($eventObj->sender, true);
		if (isset($news)) {
			$this->chatBot->sendMassTell($news, $eventObj->sender);
		}
	}

	/** Check if there are recent news for player $player */
	public function hasRecentNews(string $player): bool {
		$thirtyDays = time() - (86_400 * 30);
		$news = $this->getNewsItems($player);

		/**
		 * @psalm-suppress InvalidArgument
		 * @psalm-suppress UnusedPsalmSuppress
		 */
		return $news->where('confirmed', false)->contains('time', '>', $thirtyDays);
	}

	/** Show the latest news entries */
	#[NCA\HandlesCommand('news')]
	public function newsCommand(CmdContext $context): void {
		$msg = $this->getNews($context->char->name, false);

		$context->reply($msg ?? B::text('No News recorded yet.'));
	}

	/** Confirm having read a news entry */
	#[NCA\HandlesCommand('news')]
	public function newsconfirmCommand(
		CmdContext $context,
		#[Str('confirm')] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getNewsItem($id);
		if ($row === null) {
			$context->reply(B::formatError('No news entry found with the ID <strong>{id}</strong>.', id: $id));
			return;
		}
		$sender = $context->char->name;
		if ($this->newsConfirmedForAllAlts) {
			$sender = $this->altsController->getMainOf($context->char->name);
		}

		if ($this->db->table(NewsConfirmed::getTable())
			->where('id', $row->id)
			->where('player', $sender)
			->exists()
		) {
			$context->reply(B::formatError("You've already confirmed these news."));
			return;
		}
		$this->db->insert(new NewsConfirmed(
			id: $row->id,
			player: $sender,
			time: time(),
		));
		$context->reply(B::formatSuccess("News confirmed, it won't be shown to you again."));
	}

	/** Add a news entry */
	#[NCA\HandlesCommand(self::CMD_NEWS_MANAGE)]
	public function newsAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		string $news
	): void {
		$entry = new News(
			time: time(),
			name: $context->char->name,
			news: $news,
			sticky: false,
			deleted: false,
		);
		$this->db->insert($entry);
		$msg = B::formatSuccess('News has been added successfully.');
		$event = new SyncNewsEvent(
			time: $entry->time,
			name: $entry->name,
			news: $entry->news,
			uuid: $entry->id->toString(),
			sticky: $entry->sticky,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($event);

		$context->reply($msg);
	}

	/** Remove a news entry by ID */
	#[NCA\HandlesCommand(self::CMD_NEWS_MANAGE)]
	public function newsRemCommand(
		CmdContext $context,
		#[Remove] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getNewsItem($id);
		if ($row === null) {
			$msg = B::formatError('No news entry found with the ID <strong>{id}</strong>.', id: $id);
		} else {
			$this->db->table(News::getTable())
				->where('id', $id)
				->update(['deleted' => 1]);
			$msg = B::formatSuccess('News entry <strong>{id}</strong> was deleted successfully.', id: $id);
			$event = new SyncNewsDeleteEvent(
				uuid: $row->id->toString(),
				forceSync: $context->forceSync,
			);
			$this->eventManager->dispatch($event);
		}

		$context->reply($msg);
	}

	/** Pin a news entry to the top */
	#[NCA\HandlesCommand(self::CMD_NEWS_MANAGE)]
	public function newsPinCommand(
		CmdContext $context,
		#[Str('pin')] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getNewsItem($id);

		if (!isset($row)) {
			$msg = B::formatError('No news entry found with the ID <strong>{id}</strong>.', id: $id);
		} elseif ($row->sticky) {
			$msg = B::formatError('News ID <strong>{id}</strong> is already pinned.', id: $id);
		} else {
			$this->db->table(News::getTable())
				->where('id', $id)
				->update(['sticky' => 1]);
			$msg = B::formatSuccess('News ID <strong>{id}</strong> successfully pinned.', id: $id);
			$event = new SyncNewsEvent(
				time: $row->time,
				name: $row->name,
				news: $row->news,
				uuid: $row->id->toString(),
				sticky: true,
				forceSync: $context->forceSync,
			);
			$this->eventManager->dispatch($event);
		}
		$context->reply($msg);
	}

	/** Unpin a news entry from the top */
	#[NCA\HandlesCommand(self::CMD_NEWS_MANAGE)]
	public function newsUnpinCommand(
		CmdContext $context,
		#[Str('unpin')] string $action,
		PUuid $id
	): void {
		$id = $id();
		$row = $this->getNewsItem($id);

		if (!isset($row)) {
			$msg = B::formatError('No news entry found with the ID <strong>{id}</strong>.', id: $id);
		} elseif (!$row->sticky) {
			$msg = B::formatError('News ID <strong>{id}</strong> is not pinned.', id: $id);
		} else {
			$this->db->table(News::getTable())
				->where('id', $id)
				->update(['sticky' => 0]);
			$msg = B::formatSuccess('News ID <strong>{id}</strong> successfully unpinned.', id: $id);
			$event = new SyncNewsEvent(
				time: $row->time,
				name: $row->name,
				news: $row->news,
				uuid: $row->id->toString(),
				sticky: false,
				forceSync: $context->forceSync,
			);
			$this->eventManager->dispatch($event);
		}
		$context->reply($msg);
	}

	public function getNewsItem(\Stringable|string $id): ?News {
		return $this->db->table(News::getTable())
			->where('deleted', 0)
			->where('id', (string)$id)
			->firstObj(News::class);
	}

	/** Get a list of all news */
	#[
		Http\Api('/news'),
		Http\GET,
		Http\AccessLevelFrom('news'),
		Http\ApiResult(code: 200, class: 'News[]', desc: 'A list of news items')
	]
	public function apiNewsEndpoint(Request $request): Response {
		$result = $this->db->table(News::getTable())
			->where('deleted', 0)
			->asObjArr(News::class);
		return ApiResponse::create($result);
	}

	/**
	 * Get a single news item by id
	 *
	 * @param string $id The UUID of the news item
	 */
	#[
		Http\Api('/news/%s'),
		Http\GET,
		Http\AccessLevelFrom('news'),
		Http\ApiResult(code: 200, class: 'News', desc: 'The requested news item'),
		Http\ApiResult(code: 404, desc: 'Given news id not found')
	]
	public function apiNewsIdEndpoint(Request $request, string $id): Response {
		$result = $this->getNewsItem($id);
		if (!isset($result)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		return ApiResponse::create($result);
	}

	/** Create a new news item */
	#[
		Http\Api('/news'),
		Http\POST,
		Http\AccessLevelFrom(self::CMD_NEWS_MANAGE),
		Http\RequestBody(class: 'News', desc: 'The item to create', required: true),
		Http\ApiResult(code: 204, desc: 'The news item was created successfully')
	]
	public function apiNewsCreateEndpoint(Request $request): Response {
		$user = $request->getAttribute(WebserverController::USER) ?? '_';
		$body = $request->getAttribute(WebserverController::BODY);
		$this->logger->notice('Body: {body}', ['body' => $body]);
		try {
			if (!is_array($body)) {
				throw new Exception('Wrong content body');
			}

			/** @var array<string,mixed> $body */
			$default = [
				'time' => time(),
				'name' => $user,
				'sticky' => false,
				'deleted' => false,
				'uuid' => Uuid::uuid7()->toString(),
			];
			$data = Util::mergeArraysRecursive($default, $body);

			$news = Hydrator::literalHydrate(className: News::class, data: $data);
		} catch (Throwable) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}

		if ($this->db->insert($news) === 0) {
			return new Response(status: HttpStatus::INTERNAL_SERVER_ERROR);
		}
		$this->eventManager->dispatch(SyncNewsEvent::fromNews($news));
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/**
	 * Modify an existing news item
	 *
	 * @param string $id The UUID of the news item
	 */
	#[
		Http\Api('/news/%s'),
		Http\PATCH,
		Http\AccessLevelFrom(self::CMD_NEWS_MANAGE),
		Http\RequestBody(class: 'News', desc: 'The new data for the item', required: true),
		Http\ApiResult(code: 200, class: 'News', desc: 'The news item it is now')
	]
	public function apiNewsModifyEndpoint(Request $request, string $id): Response {
		$oldItem = $this->getNewsItem($id);
		if (!isset($oldItem)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}

		/** @var string */
		$user = $request->getAttribute(WebserverController::USER) ?? '_';
		$body = $request->getAttribute(WebserverController::BODY);
		try {
			if (!is_array($body)) {
				throw new Exception('Wrong content body');
			}

			/** @var array<string,mixed> */
			$oldData = Hydrator::literalSerialize(object: $oldItem);

			/** @var array<string,mixed> $body */
			$data = Util::mergeArraysRecursive($oldData, $body);
			$news = Hydrator::literalHydrate(className: News::class, data: $data);
		} catch (Throwable) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}
		$news->name = $user;
		if ($this->db->update($news) === 0) {
			return new Response(status: HttpStatus::INTERNAL_SERVER_ERROR);
		}
		$this->eventManager->dispatch(SyncNewsEvent::fromNews($news));
		return ApiResponse::create($this->getNewsItem($id));
	}

	#[
		NCA\NewsTile(
			name: 'news',
			description: 'Show excerpts of unread news',
			example: '<section>'.
				'<h2>News [<u>see more</u>]</h2>'.
				'<strong>2021-Oct-18</strong>: We have a new tower site...'.
				'</section>'
		)
	]
	public function newsTile(string $sender): ?Content {
		$thirtyDays = time() - (86_400 * 30);

		/** @var Collection<int,INews> */
		$unreadNews = $this->getNewsItems($sender)
			->where('confirmed', false)
			->where('time', '>', $thirtyDays);
		if ($unreadNews->isEmpty()) {
			return null;
		}
		$lines = [];
		foreach ($unreadNews as $news) {
			$firstLine = strip_tags(explode("\n", $news->news)[0]);
			$firstWords = array_slice(Safe::pregSplit("/\s+/", $firstLine), 0, 5);
			$lines []= B::text(
				B::strong(B::datetime($news->time)),
				': ',
				implode(' ', $firstWords),
				'...',
			);
		}
		return B::section(
			B::text('News [', B::cmd('news', 'see all'), ']'),
			B::p(B::join($lines, B::br())),
		);
	}

	/** Sync external news created or modified */
	#[NCA\HandlesEvent]
	public function processNewsSyncEvent(SyncNewsEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$this->db->table(News::getTable())
			->upsert($event->toData(), 'uuid', $event->toData());
	}

	/** Sync external news being deleted */
	#[NCA\HandlesEvent]
	public function processNewsDeleteSyncEvent(SyncNewsDeleteEvent $event): void {
		if (!$event->isLocal()) {
			$this->db->table(News::getTable())->where('uuid', $event->uuid)->update(['deleted' => 1]);
		}
	}

	/**
	 * A window with all the given news items
	 *
	 * @param list<Content> $items
	 */
	private function newsWindow(string $title, array $items): WindowBuilder {
		$window = B::window($title);
		foreach ($items as $item) {
			$window->add($item);
		}
		return $window;
	}

	/**
	 * The text of a news entry, which is BBML as it was typed or synced
	 *
	 * Pasted item links stay links; a text that does not fit on one line
	 * loses its markup.
	 */
	private function newsText(string $news): InlineContent {
		return $this->markup->inlineBbml($news) ?? B::text(strip_tags($news));
	}

	/** The pin icon (if pinned), the text, the by-line and the action links of one news item */
	private function renderNewsItem(INews $item): InlineContent {
		$line = [];
		if ($item->sticky) {
			$line []= B::img('tdb:GFX_GUI_PINBUTTON_PRESSED');
			$line []= ' ';
		}
		$news = $this->newsText($item->news);
		$line []= $item->confirmed ? B::grey($news) : B::strong($news);
		$line []= B::br();
		$line []= B::text('By ', $item->name, ' ', B::datetime($item->time));
		$line []= B::text(' [', B::cmd("news rem {$item->id}", 'remove'), ']');
		$pinAction = $item->sticky ? 'unpin' : 'pin';
		$line []= B::text(' [', B::cmd("news {$pinAction} {$item->id}", $pinAction), ']');
		if (!$item->confirmed) {
			$line []= B::text(' [', B::cmd("news confirm {$item->id}", 'confirm'), ']');
		}
		return B::text(...$line);
	}
}
