<?php declare(strict_types=1);

namespace Nadybot\Modules\BANK_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\LiBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Quantity,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	BuddylistManager,
	CmdContext,
	Collection,
	CommandManager,
	DB,
	Events\ConnectEvent,
	Events\LogonEvent,
	Exceptions\UserException,
	Markup,
	ModuleInstance,
	Nadybot,
	QueryBuilder,
	Safe,
	Types\AccessLevel,
};
use Nadybot\Core\Modules\ALTS\AltsController;
use Nadybot\Core\ParamClass\{PCharacter, PDuration, PUuid};
use Ramsey\Uuid\UuidInterface;
use Throwable;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'wish',
		accessLevel: AccessLevel::Guild,
		description: 'Manage your wishlist',
	),
	NCA\DefineCommand(
		command: 'wishes',
		accessLevel: AccessLevel::Guild,
		description: 'Look at a global wishlist',
	),
	NCA\DefineCommand(
		command: 'wish deny',
		accessLevel: AccessLevel::All,
		description: "Deny someone's wish",
	),
]
class WishlistController extends ModuleInstance {
	#[NCA\Setting\TimeOrOff]
	/** Enforced default and maximum duration for every wish */
	public int $maxWishLifetime = 0;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private Markup $markup;

	/** Put characters someone wished from to the buddylist */
	#[NCA\HandlesEvent]
	public function addPeopleOnWishlistToBuddylist(ConnectEvent $event): void {
		$fromChars = $this->getActiveFroms();
		foreach ($fromChars as $name) {
			$this->buddylistManager->addName($name, 'wishlist');
		}
	}

	/** Inform people that someone wishes an item from them */
	#[NCA\HandlesEvent]
	public function sendWishlistOnLogon(LogonEvent $event): void {
		if (!$this->chatBot->isReady()
			|| $event->wasOnline !== false
		) {
			return;
		}
		$wishlistGrouped = $this->getOthersNeeds($event->sender);
		if ($wishlistGrouped->isEmpty()) {
			return;
		}

		$render = $this->renderCheckWishlist($wishlistGrouped, $event->sender);
		$msg = B::window("People are wishing items from you ({$render->numItems})")
			->add(...$render->sections)
			->asDocument();
		$this->chatBot->sendMassTell($msg, $event->sender);
	}

	/** Show what everyone has on their wishlist */
	#[NCA\HandlesCommand('wishes')]
	public function showWishesCommand(CmdContext $context): void {
		$wishlist = $this->db->table(Wish::getTable())
			->orderBy('created_on')
			->where('fulfilled', false)
			->whereNull('from')
			->where(static function (QueryBuilder $subQuery): void {
				$subQuery->whereNull('expires_on')
					->orWhere('expires_on', '>=', time());
			})
			->asObj(Wish::class);

		$wishlistGrouped = $this->addFulfilments($wishlist)
			->groupByString(function (Wish $wish): string {
				return $this->altsController->getMainOf($wish->created_by);
			});
		if ($wishlistGrouped->isEmpty()) {
			$context->reply(B::text('No one wishes for anything.'));
			return;
		}
		$charGroups = [];
		$numItems = 0;
		foreach ($wishlistGrouped as $char => $wishes) {
			/** @var Collection<string,Wish> */
			$emptyWishlist = new Collection();

			// Because we group by main, we need to reduce duplicated wishes to a
			// single one with a higher amount
			/** @var Collection<string,Wish> */
			$wishlist = $wishes->reduce(
				/**
				 * @param Collection<string,Wish> $items
				 *
				 * @return Collection<string,Wish>
				 */
				static function (Collection $items, Wish $wish): Collection {
					/** @var ?Wish */
					$exists = $items->get($wish->item, null);
					if (isset($exists)) {
						$exists->amount += $wish->amount;
						$exists->fulfilments = $exists->fulfilments->concat(
							$wish->fulfilments
						);
					} else {
						$items->put($wish->item, $wish);
					}
					return $items;
				},
				$emptyWishlist
			)->sortUsing(static function (Wish $wish): int {
				return $wish->created_on;
			});
			$list = B::ul();
			foreach ($wishlist as $wish) {
				/** @var Wish $wish */
				$numItems++;
				$list->addItem(B::text(self::amountPrefix($wish), B::strong($this->wishItem($wish->item))));
			}
			$charGroups []= B::section($char, $list);
		}
		$context->reply(
			B::window("The global wishlist ({$numItems})")
				->add(...$charGroups)
				->asDocument()
		);
	}

	/** Show your wishlist, optionally also old fulfilled ones */
	#[NCA\HandlesCommand('wish')]
	public function showWishlistCommand(
		CmdContext $context,
		#[Str('all')] ?string $all,
	): void {
		$mainChar = $this->altsController->getMainOf($context->char->name);
		$alts = $this->altsController->getAltsOf($mainChar);
		$senderQuery = $this->db->table(Wish::getTable())
			->where('created_by', $context->char->name)
			->orderBy('created_on');
		$altsQuery = $this->db->table(Wish::getTable())
			->whereIn('created_by', array_diff([$mainChar, ...$alts], [$context->char->name]))
			->orderBy('created_by')
			->orderBy('created_on');
		if (!isset($all)) {
			$senderQuery = $senderQuery->where('fulfilled', false)
				->where(static function (QueryBuilder $subQuery): void {
					$subQuery->whereNull('expires_on')
						->orWhere('expires_on', '>=', time());
				});
			$altsQuery = $altsQuery->where('fulfilled', false)
				->where(static function (QueryBuilder $subQuery): void {
					$subQuery->whereNull('expires_on')
						->orWhere('expires_on', '>=', time());
				});
		}
		$sendersWishlist = $senderQuery->asObj(Wish::class);
		$altsWishlist = $altsQuery->asObj(Wish::class);
		$wishlist = $sendersWishlist->concat($altsWishlist);

		$wishlistGrouped = $this->addFulfilments($wishlist)->groupByString('created_by');
		if ($wishlistGrouped->isEmpty()) {
			$context->reply(B::text('Your wishlist is empty.'));
			return;
		}
		$charGroups = [];
		$numItems = 0;
		foreach ($wishlistGrouped as $char => $charsWishlist) {
			$list = B::ul();
			$charsWishlist = $charsWishlist->sortUsing(static function (Wish $wish): int {
				if ($wish->fulfilled) {
					return \PHP_INT_MAX;
				}
				return $wish->created_on;
			});
			foreach ($charsWishlist as $wish) {
				/** @var Wish $wish */
				$numItems++;
				$done = $wish->fulfilled || $wish->isExpired();
				$item = $this->wishItem($wish->item);
				$line = B::text(
					self::amountPrefix($wish),
					$done ? $item : B::strong($item),
					($done && !$wish->fulfilled) ? B::text(' (', B::i('expired'), ')') : null,
					isset($wish->from) ? " (from {$wish->from})" : null,
					' [',
					B::cmd("wish rem {$wish->id}", 'del'),
					']',
				);
				$fulfilments = [];
				foreach ($wish->fulfilments as $fulfilment) {
					$fulfilments []= B::grey(
						self::fulfilmentText($fulfilment),
						' [',
						B::cmd("wish rem fulfilment {$fulfilment->id}", 'del'),
						']',
					);
				}
				$list->add(self::wishItemWithFulfilments($done ? B::grey($line) : $line, $fulfilments));
			}
			$charGroups []= B::section($char, $list);
		}
		$context->reply(
			B::window("Your wishlist ({$numItems})")
				->add(...$charGroups)
				->asDocument()
		);
	}

	/**
	 * Get a list of items other people need that they requested from one
	 * of the given chars
	 *
	 * @return Collection<string,Collection<int,Wish>>
	 */
	public function getOthersNeeds(string ...$chars): Collection {
		$wishlist = $this->db->table(Wish::getTable())
			->whereIn('from', $chars)
			->where('fulfilled', false)
			->where(static function (QueryBuilder $subQuery): void {
				$subQuery->whereNull('expires_on')
					->orWhere('expires_on', '>=', time());
			})
			->orderBy('created_by')
			->orderBy('created_on')
			->asObj(Wish::class);

		/** @var Collection<string,Collection<int,Wish>> */
		$result = $this->addFulfilments($wishlist)
			->groupByString('created_by');
		return $result;
	}

	/** Show someone else's wishlist */
	#[NCA\HandlesCommand('wish')]
	public function showOtherWishlistCommand(
		CmdContext $context,
		#[Str('show', 'view')] string $action,
		PCharacter $char,
	): void {
		$uid = $this->chatBot->getUid($char());
		if (!isset($uid)) {
			$context->reply(B::formatError('The character <kbd>{char}</kbd> does not exist.', char: $char()));
			return;
		}
		$alts = [$char()];
		if ($this->commandManager->couldRunCommand($context, "alts {$char}")) {
			$main = $this->altsController->getMainOf($char());
			$alts = [$main, ...$this->altsController->getAltsOf($main)];
		}
		$wishlist = $this->db->table(Wish::getTable())
			->whereIn('created_by', $alts)
			->where('fulfilled', false)
			->where(static function (QueryBuilder $subQuery): void {
				$subQuery->whereNull('expires_on')
					->orWhere('expires_on', '>=', time());
			})
			->asObj(Wish::class);

		$wishlistGrouped = $this->addFulfilments($wishlist)
			->map(static function (Wish $w): Wish {
				$w->amount = $w->getRemaining();
				$w->fulfilments = new Collection();
				return $w;
			})
			->filter(static fn (Wish $w): bool => $w->amount > 0)
			->groupByString('created_by');
		$wishlistGrouped = $wishlistGrouped->sortUsing(
			/** @param Collection<int,Wish> $wishes */
			static function (Collection $wishes, string $name) use ($char): string {
				if ($char() === $name) {
					return " {$name}";
				}
				return $name;
			}
		);
		if ($wishlistGrouped->isEmpty()) {
			$context->reply(B::text("{$char}'s wishlist is empty."));
			return;
		}

		/**
		 * @psalm-suppress InvalidArgument
		 */
		$render = $this->renderCheckWishlist($wishlistGrouped, $context->char->name);
		$context->reply(
			B::window("{$char}'s wishlists ({$render->numItems})")
				->add(...$render->sections)
				->asDocument()
		);
	}

	/** Search through other people's wishlist */
	#[NCA\HandlesCommand('wish')]
	#[NCA\Help\Example('wish search infuser', 'to check who still needs infusers')]
	public function searchWishlistCommand(
		CmdContext $context,
		#[Str('search')] string $action,
		string $what,
	): void {
		$what = strip_tags($what);
		$query = $this->db->table(Wish::getTable());

		$tokens = Safe::pregSplit("/\s+/", $what);
		$this->db->addWhereFromParams($query, $tokens, 'item');
		$items = $query->asObj(Wish::class);
		$wishlistGrouped = $this->addFulfilments($items)
			->map(static function (Wish $w): Wish {
				$w->amount = $w->getRemaining();
				$w->fulfilments = new Collection();
				return $w;
			})
			->filter(static fn (Wish $w): bool => $w->amount > 0 && !$w->isExpired())
			->groupByString('created_by');
		if ($wishlistGrouped->isEmpty()) {
			$context->reply(B::format('No one is wishing for <kbd>{what}</kbd>.', what: $what));
			return;
		}

		/**
		 * @psalm-suppress InvalidArgument
		 */
		$render = $this->renderCheckWishlist($wishlistGrouped, $context->char->name);
		$context->reply(
			B::window("Others' wishlists with '{$what}' ({$render->numItems})")
				->add(...$render->sections)
				->asDocument()
		);
	}

	/** Check if anyone requested any items from you */
	#[NCA\HandlesCommand('wish')]
	public function checkOthersWishlistCommand(
		CmdContext $context,
		#[Str('check')] string $action,
	): void {
		$mainChar = $this->altsController->getMainOf($context->char->name);
		$alts = $this->altsController->getAltsOf($mainChar);
		$allChars = [$mainChar, ...$alts];
		$wishlistGrouped = $this->getOthersNeeds(...$allChars);
		if ($wishlistGrouped->isEmpty()) {
			$context->reply(B::text('No one is wishing anything from you.'));
			return;
		}
		$render = $this->renderCheckWishlist($wishlistGrouped, ...$allChars);
		$context->reply(
			B::window("Others' wishlists ({$render->numItems})")
				->add(...$render->sections)
				->asDocument()
		);
	}

	/**
	 * Add fulfilments to wishes
	 *
	 * @param Collection<int,Wish> $wishes
	 *
	 * @return Collection<int,Wish>
	 */
	public function addFulfilments(Collection $wishes): Collection {
		$enriched = clone $wishes;

		/**
		 * @var Collection<array-key,UuidInterface>
		 *
		 * @phpstan-ignore-next-line
		 */
		$ids = $wishes->pluck('id');
		$this->db->table(WishFulfilment::getTable())
			->whereIn('wish_id', $ids->toArray())
			->orderBy('fulfilled_on')
			->asObj(WishFulfilment::class)
			->each(static function (WishFulfilment $f) use ($enriched): void {
				/** @var Wish */
				$wish = $enriched->firstWhere('id', $f->wish_id);
				$wish->fulfilments->push($f);
			});
		return $enriched;
	}

	/** Add an item to your wishlist */
	#[NCA\HandlesCommand('wish')]
	#[NCA\Help\Example("wish from Nady 10x <a href='itemref://274552/274552/250'>Dust Brigade Notum Infuser</a>")]
	#[NCA\Help\Example('wish from Nadya APF belt')]
	public function addFromSomeoneToWishlistCommand(
		CmdContext $context,
		#[Str('from')] string $action,
		PCharacter $character,
		#[Quantity] ?int $amount,
		string $item,
	): void {
		$uid = $this->chatBot->getUid($character());
		if ($uid === null) {
			$context->reply(B::formatError('The character <kbd>{char}</kbd> does not exist.', char: $character()));
			return;
		}
		$fromChars = $this->getActiveFroms();
		$entry = new Wish(
			created_by: $context->char->name,
			from: $character(),
			item: $item,
			amount: $amount ?? 1,
		);
		$this->db->insert($entry);
		$context->reply(B::formatSuccess('Item added to your wishlist as {id}.', id: (string)$entry->id));
		if (!in_array($entry->from, $fromChars, true)) {
			$this->buddylistManager->addName($character(), 'wishlist');
		}
	}

	/** Add an item to your wishlist */
	#[NCA\HandlesCommand('wish')]
	#[NCA\Help\Example('wish add S35')]
	#[NCA\Help\Example("wish add 3x <a href='itemref://292567/292567/250'>Advanced Dust Brigade Notum Infuser</a>")]
	public function addToWishlistCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		?PDuration $expires,
		#[Quantity] ?int $amount,
		string $item,
	): void {
		$expireDuration = isset($expires) ? $expires->toSecs() : null;
		if (($this->maxWishLifetime > 0) && (!isset($expireDuration) || $this->maxWishLifetime < $expireDuration)) {
			$expireDuration = $this->maxWishLifetime;
		}
		$entry = new Wish(
			created_by: $context->char->name,
			item: $item,
			amount: $amount ?? 1,
			expires_on: isset($expireDuration) ? time() + $expireDuration : null,
		);
		$this->db->insert($entry);
		$context->reply(B::formatSuccess('Item added to your wishlist as {id}.', id: (string)$entry->id));
	}

	/** Delete all your, and optionally all your alts', wishlists */
	#[NCA\HandlesCommand('wish')]
	public function wipeAllWishlistCommand(
		CmdContext $context,
		#[Str('wipe')] string $action,
		#[Str('all')] ?string $all,
	): void {
		$numDeleted = $this->clearWishlist(
			$context->char->name,
			isset($all),
			true
		);
		$context->reply(B::formatSuccess(
			'Removed <strong>{wishes}</strong> from your wishlist.',
			wishes: B::count($numDeleted, 'wish', 'wishes'),
		));
	}

	/** Delete your, and optionally all your alts', fulfilled wishes */
	#[NCA\HandlesCommand('wish')]
	public function clearAllWishlistCommand(
		CmdContext $context,
		#[Str('clear')] string $action,
		#[Str('all')] ?string $all,
	): void {
		$numDeleted = $this->clearWishlist(
			$context->char->name,
			isset($all),
			false
		);
		$context->reply(B::formatSuccess(
			'Removed <strong>{num} fulfilled {wishes}</strong> from your wishlist.',
			num: $numDeleted,
			wishes: $numDeleted === 1 ? 'wish' : 'wishes',
		));
	}

	/** Remove an item from your or one of your alt's wishlist */
	#[NCA\HandlesCommand('wish')]
	public function removeFromWishlistCommand(
		CmdContext $context,
		#[Remove] string $action,
		PUuid $id,
	): void {
		$id = $id();
		$mainChar = $this->altsController->getMainOf($context->char->name);
		$alts = $this->altsController->getAltsOf($mainChar);

		$entry = $this->db->table(Wish::getTable())
			->whereIn('created_by', [$mainChar, ...$alts])
			->where('id', $id)
			->firstObj(Wish::class);
		if (!isset($entry)) {
			$context->reply(B::formatError('No item <kbd>{id}</kbd> on your wishlist.', id: $id));
			return;
		}
		$oldFrom = $this->getActiveFroms();
		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(WishFulfilment::getTable())
				->where('wish_id', $id)
				->delete();
			$this->db->table(Wish::getTable())->delete($id);
		} catch (Throwable) {
			$this->db->rollback();
			$context->reply(B::error('An unknown error occurred while removing the item from your wishlist.'));
			return;
		}
		$this->db->commit();
		$context->reply(B::formatSuccess(
			'Removed <strong>{amount}x {item}</strong> from your wishlist.',
			amount: $entry->amount,
			item: $this->wishItem($entry->item),
		));
		$newFrom = $this->getActiveFroms();
		$toDelete = array_diff($oldFrom, $newFrom);
		foreach ($toDelete as $char) {
			$this->buddylistManager->remove($char, 'wishlist');
		}
	}

	/** Remove a fulfilment that you did or from any of your alts' wishlist */
	#[NCA\HandlesCommand('wish')]
	public function removeFulfilmentCommand(
		CmdContext $context,
		#[Remove] string $action,
		#[Str('fulfilment', 'fulfillment', 'fullfilment', 'fullfillment')] string $subAction,
		PUuid $fulfilmentId,
	): void {
		$fulfilmentId = $fulfilmentId();
		$mainChar = $this->altsController->getMainOf($context->char->name);
		$alts = $this->altsController->getAltsOf($mainChar);
		$allChars = [$mainChar, ...$alts];

		$fullfillment = $this->db->table(WishFulfilment::getTable())
			->where('id', $fulfilmentId)
			->firstObj(WishFulfilment::class);
		if (!isset($fullfillment)) {
			$context->reply(B::formatError('There is no fulfilment <kbd>{id}</kbd>.', id: $fulfilmentId));
			return;
		}

		$entry = $this->db->table(Wish::getTable())
			->where('id', $fullfillment->wish_id)
			->firstObj(Wish::class);
		if (!isset($entry)) {
			$this->db->table(WishFulfilment::getTable())->delete($fulfilmentId);
			$context->reply(B::formatError('There is no fulfilment <kbd>{id}</kbd>.', id: $fulfilmentId));
			return;
		}
		$canAccess = in_array($fullfillment->fulfilled_by, $allChars, true)
			|| in_array($entry->created_by, $allChars, true);
		if (!$canAccess) {
			$context->reply(B::error("You don't have the right to remove this fulfilment."));
			return;
		}
		$newNumFulfilled = (int)$this->db->table(WishFulfilment::getTable())
			->where('wish_id', $fullfillment->wish_id)
			->where('id', '!=', $fulfilmentId)
			->sum('amount');
		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(WishFulfilment::getTable())->delete($fulfilmentId);
			if ($newNumFulfilled < $entry->amount) {
				$this->db->table(Wish::getTable())
					->where('id', $fullfillment->wish_id)
					->update(['fulfilled' => false]);
			}
		} catch (Throwable) {
			$this->db->rollback();
			$context->reply(B::error('An unknown error occurred when removing the fulfilment'));
			return;
		}
		$this->db->commit();
		$context->reply(B::formatSuccess(
			"Removed the fulfilment of <strong>{amount}x {item}</strong> from {name}'s wishlist.",
			amount: $fullfillment->amount,
			item: $this->wishItem($entry->item),
			name: $entry->created_by,
		));
		if (isset($entry->from)) {
			$this->buddylistManager->addName($entry->from, 'wishlist');
		}
	}

	/** Mark your or someone else's wish fulfilled */
	#[NCA\HandlesCommand('wish')]
	public function fulfillWishlistCommand(
		CmdContext $context,
		#[Str('fulfil', 'fulfill', 'fullfil', 'fullfill')] string $action,
		#[Quantity] ?int $amount,
		PUuid $id,
	): void {
		$id = $id();
		$mainChar = $this->altsController->getMainOf($context->char->name);
		$alts = $this->altsController->getAltsOf($mainChar);

		$entry = $this->db->table(Wish::getTable())
			->whereIn('created_by', [$mainChar, ...$alts])
			->where('id', $id)
			->firstObj(Wish::class)
			??
			$this->db->table(Wish::getTable())
			->whereIn('from', [$mainChar, ...$alts])
			->where('id', $id)
			->firstObj(Wish::class);
		if (!isset($entry)) {
			$context->reply(B::formatError('No item <kbd>{id}</kbd> on your wishlist or wished from you.', id: $id));
			return;
		}
		$fulfilments = $this->db->table(WishFulfilment::getTable())
			->where('wish_id', $entry->id)
			->asObj(WishFulfilment::class);

		/** @var int */
		$numFulfilled = $fulfilments->sum(static fn (WishFulfilment $f): int => $f->amount);
		if ($numFulfilled >= $entry->amount) {
			$context->reply(B::error('This wish has already been fulfilled.'));
			return;
		}
		$fulfilment = new WishFulfilment(
			amount: $amount ?? ($entry->amount - $numFulfilled),
			fulfilled_by: $context->char->name,
			wish_id: $entry->id,
		);
		$oldFrom = $this->getActiveFroms();
		$this->db->awaitBeginTransaction();
		try {
			$this->db->insert($fulfilment);
			if ($numFulfilled + $fulfilment->amount >= $entry->amount) {
				$this->db->table(Wish::getTable())
					->where('id', $entry->id)
					->update(['fulfilled' => true]);
			}
		} catch (Throwable) {
			$this->db->rollback();
			$context->reply(B::error('An unknown error occurred when marking the wish fulfilled'));
			return;
		}
		$this->db->commit();
		$context->reply(B::formatSuccess(
			"Marked <strong>{amount}x {item}</strong> as fulfilled on {name}'s wishlist.",
			amount: $fulfilment->amount,
			item: $this->wishItem($entry->item),
			name: $entry->created_by,
		));
		$newFrom = $this->getActiveFroms();
		$toDelete = array_diff($oldFrom, $newFrom);
		foreach ($toDelete as $char) {
			$this->buddylistManager->remove($char, 'wishlist');
		}
	}

	/** Deny someone's wish */
	#[NCA\HandlesCommand('wish deny')]
	public function denyWishCommand(
		CmdContext $context,
		#[Str('deny')] string $action,
		PUuid $id,
	): void {
		$id = $id();
		$mainChar = $this->altsController->getMainOf($context->char->name);
		$alts = $this->altsController->getAltsOf($mainChar);

		$entry = $this->db->table(Wish::getTable())
			->whereIn('from', [$mainChar, ...$alts])
			->where('id', $id)
			->firstObj(Wish::class);
		if (!isset($entry)) {
			$context->reply(B::formatError('No item <kbd>{id}</kbd> wished from you.', id: $id));
			return;
		}
		$oldFrom = $this->getActiveFroms();
		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(WishFulfilment::getTable())
				->where('wish_id', $id)
				->delete();
			$this->db->table(Wish::getTable())->delete($id);
		} catch (Throwable) {
			$this->db->rollback();
			$context->reply(B::error('An unknown error occurred when denying the wish.'));
			return;
		}
		$this->db->commit();
		$context->reply(B::formatSuccess(
			"Denied <strong>{amount}x {item}</strong> from {name}'s wishlist.",
			amount: $entry->amount,
			item: $this->wishItem($entry->item),
			name: $entry->created_by,
		));
		$newFrom = $this->getActiveFroms();
		$toDelete = array_diff($oldFrom, $newFrom);
		foreach ($toDelete as $char) {
			$this->buddylistManager->remove($char, 'wishlist');
		}
	}

	/**
	 * Delete the wishes of a character
	 *
	 * @param string $char          Name whose wishlist to clear
	 * @param bool   $includeAlts   Also clear $char's alts' wishlist?
	 * @param bool   $includeActive Also delete unfulfilled wishes?
	 *
	 * @return int number of deleted wishes
	 *
	 * @throws UserException if there's an error
	 */
	private function clearWishlist(
		string $char,
		bool $includeAlts=false,
		bool $includeActive=false,
	): int {
		$names = [$char];
		if ($includeAlts) {
			$mainChar = $this->altsController->getMainOf($char);
			$alts = $this->altsController->getAltsOf($mainChar);
			$names = [$mainChar, ...$alts];
		}
		$query = $this->db->table(Wish::getTable())
			->whereIn('created_by', $names);
		if (!$includeActive) {
			$query = $query->where('fulfilled', true)
				->orWhere(static function (QueryBuilder $subQuery): void {
					$subQuery->whereNotNull('expires_on')
						->where('expires_on', '<', time());
				});
		}

		$ids = $query->pluckStrings('id')->toList();
		if (count($ids) === 0) {
			if ($includeActive) {
				throw new UserException('Your wishlist is empty.');
			}
			throw new UserException('Your have no fulfilled wishes on your wishlist.');
		}
		$oldFrom = $this->getActiveFroms();
		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(WishFulfilment::getTable())
				->whereIn('wish_id', $ids)
				->delete();
			$numDeleted = $this->db->table(Wish::getTable())
				->whereIn('id', $ids)
				->delete();
		} catch (Throwable $e) {
			$this->db->rollback();
			throw new UserException('An unknown error occurred when cleaning up your wishlist.', 0, $e);
		}
		$this->db->commit();
		$newFrom = $this->getActiveFroms();
		$toDelete = array_diff($oldFrom, $newFrom);
		foreach ($toDelete as $charName) {
			$this->buddylistManager->remove($charName, 'wishlist');
		}
		return $numDeleted;
	}

	/**
	 * The item of a wish as it was typed: plain text or pasted item links
	 *
	 * Quotes around the itemrefs were removed by older versions, so they
	 * are optional.
	 */
	private function wishItem(string $item): InlineContent {
		$item = Safe::pregReplace('|"(itemref://\d+/\d+/\d+)"|', '$1', $item);
		return $this->markup->inlineBbml($item) ?? B::text(strip_tags($item));
	}

	/** "2 of 3 " or "3 " before the item of a wish for more than one */
	private static function amountPrefix(Wish $wish): ?string {
		if ($wish->amount <= 1) {
			return null;
		}
		$remaining = $wish->getRemaining();
		if ($remaining !== $wish->amount) {
			return "{$remaining} of {$wish->amount} ";
		}
		return "{$remaining} ";
	}

	/** "1 given by Nady on <date>" */
	private static function fulfilmentText(WishFulfilment $fulfilment): InlineContent {
		return B::text(
			"{$fulfilment->amount} given by {$fulfilment->fulfilled_by} on ",
			B::datetime($fulfilment->fulfilled_on),
		);
	}

	/**
	 * One wish as a list item, with its fulfilments as a list inside it
	 *
	 * @param list<InlineContent> $fulfilments
	 */
	private static function wishItemWithFulfilments(InlineContent $line, array $fulfilments): LiBuilder {
		$li = B::li(B::p($line));
		if (count($fulfilments)) {
			$list = B::ul();
			foreach ($fulfilments as $fulfilment) {
				$list->addItem($fulfilment);
			}
			$li->add($list);
		}
		return $li;
	}

	/** @param Collection<string,Collection<int,Wish>> $wishlistGrouped */
	private function renderCheckWishlist(Collection $wishlistGrouped, string ...$allChars): RenderedWishlist {
		$numItems = 0;
		$sections = [];
		foreach ($wishlistGrouped as $char => $wishlist) {
			$list = B::ul();
			foreach ($wishlist as $wish) {
				$numItems++;
				$line = [
					self::amountPrefix($wish),
					B::strong($this->wishItem($wish->item)),
				];
				if (isset($wish->expires_on)) {
					$expiresIn = $wish->expires_on - time();
					// Whole minutes, like the old display without seconds
					if ($expiresIn >= 60) {
						$expiresIn -= $expiresIn % 60;
					}
					$line []= B::text(' (', B::i('expires in ', B::duration($expiresIn)), ')');
				}
				if (isset($wish->from) && in_array($wish->from, $allChars, true)) {
					$line []= B::text(' [', B::cmd("wish fulfil 1x {$wish->id}", 'give 1'), ']');
					if ($wish->getRemaining() > 1) {
						$line []= B::text(' [', B::cmd("wish fulfil {$wish->id}", 'give all'), ']');
					}
					$line []= B::text(' [', B::cmd("wish deny {$wish->id}", 'deny'), ']');
				}
				$fulfilments = [];
				foreach ($wish->fulfilments as $fulfilment) {
					$fulfilments []= B::grey(
						self::fulfilmentText($fulfilment),
						in_array($fulfilment->fulfilled_by, $allChars, true)
							? B::text(' [', B::cmd("wish rem fulfilment {$fulfilment->id}", 'del'), ']')
							: null,
					);
				}
				$list->add(self::wishItemWithFulfilments(B::text(...$line), $fulfilments));
			}
			$sections []= B::section($char, $list);
		}

		return new RenderedWishlist(sections: $sections, numItems: $numItems);
	}

	/** @return list<string> */
	private function getActiveFroms(): array {
		/** @var array<string,true> */
		$start = [];

		/** @var array<string,true> */
		$fromChars = $this->db->table(Wish::getTable())
			->whereNotNull('from')
			->where('fulfilled', false)
			->where(static function (QueryBuilder $subQuery): void {
				$subQuery->whereNull('expires_on')
					->orWhere('expires_on', '>', time());
			})
			->asObj(Wish::class)
			->reduce(self::keyByFrom(...), $start);

		/** @var list<string> */
		$keys = array_keys($fromChars);
		return $keys;
	}

	/**
	 * @param array<string,true> $result
	 *
	 * @return array<string,true>
	 */
	private static function keyByFrom(array $result, Wish $w): array {
		if (isset($w->from)) {
			$result[$w->from] = true;
		}
		return $result;
	}
}
