<?php declare(strict_types=1);

namespace Nadybot\Modules\LOOT_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\WindowBuilder;
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	CommandAlias,
	CommandManager,
	DB,
	Markup,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PItem,
	Safe,
	Text,
	Types\AccessLevel,
	Util,
};
use Nadybot\Core\Attributes\Parameter\{NoSpace,NumberStr,Quantity,Remove,SpaceOptional,Str,StrChoice};
use Nadybot\Modules\{
	BASIC_CHAT_MODULE\ChatLeaderController,
	ITEMS_MODULE\AODBEntry,
	ITEMS_MODULE\ItemsController,
};

/**
 * @author Derroylo (RK2)
 * @author Marinerecon (RK2)
 * @author Tyrence (RK2)
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'loot',
		accessLevel: AccessLevel::Guest,
		description: 'Show the loot list',
		alias: 'list',
	),
	NCA\DefineCommand(
		command: LootController::CMD_LOOT_MANAGE,
		accessLevel: AccessLevel::RaidLeader,
		description: 'Modify the loot list',
	),
	NCA\DefineCommand(
		command: 'mloot',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Put multiple items on the loot list',
	),
	NCA\DefineCommand(
		command: 'reroll',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Reroll the residual loot list',
	),
	NCA\DefineCommand(
		command: 'flatroll',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Roll the loot list',
		alias: ['rollloot', 'result', 'win'],
	),
	NCA\DefineCommand(
		command: 'add',
		accessLevel: AccessLevel::Guest,
		description: 'Add yourself to a roll slot',
	),
	NCA\DefineCommand(
		command: 'rem',
		accessLevel: AccessLevel::Guest,
		description: 'Remove yourself from a roll slot',
	),
	NCA\DefineCommand(
		command: 'ffa',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Declare the remaining loot FFA',
	),
]
class LootController extends ModuleInstance {
	public const string CMD_LOOT_MANAGE = 'loot add/change/delete';

	/** Confirmation messages for adding to loot */
	#[NCA\Setting\Options(options: [
		'tells' => 1,
		'privatechat' => 2,
		'privatechat and tells' => 3,
	])]
	public int $addOnLoot = 2;

	/** Text to show on items where no one added */
	#[NCA\Setting\Text(options: [
		'-',
		'None',
		'No one added',
	])]
	public string $noOneAddedName = '-';

	/** Show pictures in loot-command */
	#[NCA\Setting\Boolean]
	public bool $showLootPics = true;

	/** Maximum number of entries for loot history and search */
	#[NCA\Setting\Number]
	public int $lootHistoryMaxEntries = 40;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private ChatLeaderController $chatLeaderController;

	#[NCA\Inject]
	private Markup $markup;

	/**
	 * The currently rolled items
	 *
	 * @var array<int,LootItem>
	 */
	private array $loot = [];

	/**
	 * The leftovers from the last loot roll
	 *
	 * @var array<int,LootItem>
	 */
	private array $residual = [];

	private int $roll = 1;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandAlias->register($this->moduleName, 'loot addmulti', 'multiloot');
		$this->roll = (int)$this->db->table(LootHistory::getTable())->max('roll') + 1;
	}

	/** Periodically announce running loot rolls */
	#[NCA\Timer(interval: '30sec')]
	public function announceLootList(): void {
		if (!count($this->loot)) {
			return;
		}
		$this->chatBot->sendPrivate(B::p(
			B::br(),
			B::yellow(str_repeat('-', 76)),
			B::br(),
			"There's loot being rolled: ",
			$this->lootListWindow()->link(),
			B::br(),
			"Make sure you've added yourself to a slot if you want something.",
			B::br(),
			B::yellow(str_repeat('-', 76)),
		));
	}

	/** Show a list of currently rolled loot */
	#[NCA\HandlesCommand('loot')]
	#[NCA\Help\Group('loot')]
	public function lootCommand(CmdContext $context): void {
		$msg = $this->getCurrentLootList();
		$context->reply($msg);
	}

	/** Get a list of the last loot rolls */
	#[NCA\HandlesCommand('loot')]
	#[NCA\Help\Group('loot')]
	public function lootHistoryCommand(
		CmdContext $context,
		#[Str('history')] string $action,
	): void {
		$items = $this->db->table(LootHistory::getTable())
			->orderByDesc('dt')
			->orderBy('pos')
			->limit($this->lootHistoryMaxEntries)
			->asObj(LootHistory::class);
		if ($items->isEmpty()) {
			$context->reply(B::text('There are not rolls recorded on this bot.'));
			return;
		}
		$compressedList = $this->compressLootHistory($items);

		/** @var Collection<int,Collection<int,LootHistory>> */
		$rolls = $compressedList->groupByInt('roll');

		$lines = $rolls->map(
			/** @param Collection<int,LootHistory> $items */
			static function (Collection $items, int $roll): InlineContent {
				$firstItem = $items->firstOrFail();
				$showLink = B::cmd(
					"loot history {$firstItem->roll}",
					$items->count() . ' ' . Text::pluralize('item', $items->count())
				);
				return B::text(
					B::datetime($firstItem->dt),
					' - ',
					$showLink,
					', rolled by ',
					$firstItem->rolled_by,
				);
			}
		);
		$window = B::window('Last loot rolls (' . $lines->count() . ')')
			->add(B::section('Last loot rolls', B::p(B::join($lines->toList(), B::br()))));
		$context->reply($window->asDocument());
	}

	/** View what was rolled/won in the given roll */
	#[NCA\HandlesCommand('loot')]
	#[NCA\Help\Group('loot')]
	#[NCA\Help\Example('loot show last')]
	#[NCA\Help\Example('loot history 17')]
	public function lootShowNumberCommand(
		CmdContext $context,
		#[StrChoice('show', 'history')] string $action,
		#[NumberStr] #[Str('last')] string $number,
	): void {
		if (strtolower($number) === 'last') {
			$number = $this->db->table(LootHistory::getTable())->max('roll');
			if ((int)$number < 1) {
				$context->reply(B::error('There is no last roll to display.'));
				return;
			}
		}
		$roll = (int)$number;

		$items = $this->db->table(LootHistory::getTable())
			->where('roll', $roll)
			->orderBy('pos')
			->asObj(LootHistory::class);
		if ($items->isEmpty()) {
			$context->reply(B::formatError('There is no loot roll #<strong>{roll}</strong>.', roll: (string)$number));
			return;
		}
		$compressedList = $this->compressLootHistory($items);
		$lines = $compressedList->map(function (LootHistory $item): Content {
			$title = B::text(
				"Slot #{$item->pos}: ",
				($item->amount > 1) ? "{$item->amount}x " : null,
				$this->inlineDisplay($item->display),
			);
			if (strlen($item->comment) && !str_contains($item->display, $item->comment)) {
				$title = B::text($title, " {$item->comment}");
			}
			return B::section($title, B::p($this->getWinners(...$item->winners)));
		});
		$first = $items->firstOrFail();
		$window = B::window('Loot roll #' . $roll . ' (' . $lines->count() . ' slots)')->add(
			B::p(
				'Loot #',
				$roll,
				' was rolled ',
				B::strong(B::datetime($first->dt)),
				' by ',
				B::strong($first->rolled_by),
				'.',
			),
			...$lines->toList(),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * Search for loot won by &lt;winner&gt;
	 * If 'last' is set, then only the last loot roll with matching items is shown
	 */
	#[NCA\HandlesCommand('loot')]
	#[NCA\Help\Group('loot')]
	public function lootSearchWinnerCommand(
		CmdContext $context,
		#[Str('search')] string $action,
		#[Str('last')] ?string $lastOnly,
		#[Str('winner=')] string $subAction,
		#[NoSpace] PCharacter $winner,
	): void {
		$items = $this->db->table(LootHistory::getTable())
			->where('winner', $winner())
			->orderByDesc('dt')
			->limit($this->lootHistoryMaxEntries)
			->asObj(LootHistory::class);
		if ($items->isEmpty()) {
			$context->reply(B::formatError('{winner} hasn\'t won any items yet.', winner: (string)$winner));
			return;
		}
		if (isset($lastOnly)) {
			$items = $items->where('roll', $items->firstOrFail()->roll);
		}
		$lines = $items->map(function (LootHistory $item): InlineContent {
			$rollLink = B::cmd("loot history {$item->roll}", Util::date($item->dt));
			$line = [$rollLink, ' - '];
			if ($item->amount > 1) {
				$line []= "1/{$item->amount} ";
			}
			$line []= $this->inlineDisplay($item->display);
			if (strlen($item->comment) && !str_contains($item->display, $item->comment)) {
				$line []= " {$item->comment}";
			}
			$line []= ' - rolled by ';
			$line []= $item->rolled_by;
			return B::text(...$line);
		});
		$context->reply(
			B::window('Last items won by ' . $winner())
				->add(B::section('Last items won by ' . $winner(), B::p(B::join($lines->toList(), B::br()))))
				->asDocument()
		);
	}

	/**
	 * Search for winners of loot matching &lt;search&gt;
	 * If 'last' is set, then only the last loot roll with matching items is shown
	 */
	#[NCA\HandlesCommand('loot')]
	#[NCA\Help\Group('loot')]
	public function lootSearchNameCommand(
		CmdContext $context,
		#[Str('search')] string $action,
		#[Str('last')] ?string $lastOnly,
		#[Str('item=')] string $subAction,
		#[NoSpace] string $search,
	): void {
		$search = trim($search);
		if (strlen($search) < 1) {
			$context->reply(B::error('You have to give a string to search for.'));
			return;
		}

		$items = $this->db->table(LootHistory::getTable())
			->whereIlike('display', "%{$search}%")
			->orderByDesc('dt')
			->orderBy('pos')
			->limit($this->lootHistoryMaxEntries)
			->asObj(LootHistory::class);
		if ($items->isEmpty()) {
			$context->reply(
				B::formatError('No items were rolled matching your search <kbd>{search}</kbd>.', search: $search)
			);
			return;
		}
		if (isset($lastOnly)) {
			$items = $items->where('roll', $items->firstOrFail()->roll);
		}

		$compressedList = $this->compressLootHistory($items);

		$lines = $compressedList->map(function (LootHistory $item): InlineContent {
			$rollLink = B::cmd("loot history {$item->roll}", Util::date($item->dt));
			$line = [$rollLink, ' - '];
			if ($item->amount > 1) {
				$line []= "{$item->amount}x ";
			}
			$line []= B::strong($this->inlineDisplay($item->display));
			if (strlen($item->comment) && !str_contains($item->display, $item->comment)) {
				$line []= " {$item->comment}";
			}
			$line []= ' - rolled by ';
			$line []= $item->rolled_by;
			$line []= B::br();
			$line []= $this->getWinners(...$item->winners);
			return B::text(...$line);
		});

		$list = B::ul();
		foreach ($lines as $line) {
			$list->addItem($line);
		}
		$context->reply(
			B::window("Last rolled items matching '{$search}'")
				->add(B::section("Last rolled items matching '{$search}'", $list))
				->asDocument()
		);
	}

	/** Clear the current loot list */
	#[NCA\HandlesCommand(self::CMD_LOOT_MANAGE)]
	#[NCA\Help\Group('loot')]
	public function lootClearCommand(CmdContext $context, #[Str('clear')] string $action): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->loot = [];
		$this->residual = [];
		$msg = B::format('Loot has been cleared by <strong>{who}</strong>.', who: $context->char->name);
		$this->chatBot->sendPrivate($msg);

		if ($context->isDM()) {
			$context->reply($msg);
		}
	}

	/** Add an item from a loot list to the loot roll */
	#[NCA\HandlesCommand(self::CMD_LOOT_MANAGE)]
	#[NCA\Help\Group('loot')]
	public function lootAddByIdCommand(CmdContext $context, #[Str('add')] string $action, int $id): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$loot = $this->getLootEntryID($id);

		if ($loot === null) {
			$context->reply(B::formatError('Could not find item with id <strong>{id}</strong> to add.', id: $id));
			return;
		}

		$key = $this->getLootItem($loot->name);
		if ($key !== null) {
			$item = $this->loot[$key];
			$item->multiloot += $loot->multiloot;
		} else {
			if (count($this->loot) > 0) {
				$key = count($this->loot) + 1;
			} else {
				$key = 1;
			}

			$this->loot[$key] = $item = new LootItem(
				name: $loot->name,
				icon: $loot->item?->icon,
				added_by: $context->char->name,
				display: $this->displayLink($loot->item, $loot->ql, $loot->name) ?? $loot->name,
				comment: $loot->comment,
				multiloot: $loot->multiloot,
			);
		}

		$this->chatBot->sendPrivate(B::format(
			'{who} added <strong>{name}</strong> (x{amount}). To add use {cmd}.',
			who: $context->char->name,
			name: $item->name,
			amount: $item->multiloot,
			cmd: B::text(B::symbol(), "add {$key}"),
		));
	}

	/** Auction off an item from a loot list */
	#[NCA\HandlesCommand(self::CMD_LOOT_MANAGE)]
	#[NCA\Help\Group('loot')]
	public function lootAuctionByIdCommand(CmdContext $context, #[Str('auction')] string $action, int $id): void {
		$loot = $this->getLootEntryID($id);

		if ($loot === null) {
			$context->reply(B::formatError('Could not find item with id <strong>{id}</strong> to add.', id: $id));
			return;
		}

		// The auction command parses the item out of the message, so it stays a BBML link
		$item = $loot->name;
		if (isset($loot->item)) {
			$item = $loot->item->getLink($loot->ql, $loot->name);
		}
		// We want this command to always use the same rights as the bid start
		$context->message = "bid start {$loot->multiloot}x {$item}";
		$this->commandManager->syncProcessCmd($context);
	}

	/** Raffle an item from a loot list */
	#[NCA\HandlesCommand(self::CMD_LOOT_MANAGE)]
	#[NCA\Help\Group('loot')]
	public function lootRaffleByIdCommand(
		CmdContext $context,
		#[Str('raffle')] string $action,
		int $id
	): void {
		$loot = $this->getLootEntryID($id);

		if ($loot === null) {
			$context->reply(B::formatError('Could not find item with id <strong>{id}</strong> to add.', id: $id));
			return;
		}

		// The raffle command parses the item out of the message, so it stays a BBML link
		$item = $loot->name;
		if (isset($loot->item)) {
			$item = $loot->item->getLink($loot->ql, $loot->name);
		}
		// We want this command to always use the same rights as the bid start
		$context->message = "raffle add {$loot->multiloot}x {$item}";
		$this->commandManager->syncProcessCmd($context);
	}

	/** Add an item to the loot roll by name or by pasting it */
	#[NCA\HandlesCommand(self::CMD_LOOT_MANAGE)]
	#[NCA\Help\Group('loot')]
	public function lootAddCommand(CmdContext $context, #[Str('add')] string $action, string $item): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->addLootItem($item, 1, $context->char->name);
	}

	/** Add multiple items to the loot roll */
	#[NCA\HandlesCommand(self::CMD_LOOT_MANAGE)]
	#[NCA\Help\Group('loot')]
	#[NCA\Help\Example('loot addmulti 3 Lockpick')]
	public function multilootCommand(
		CmdContext $context,
		#[Str('addmulti', 'multiadd')] string $action,
		#[Quantity] int $amount,
		string $items
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->addLootItem($items, $amount, $context->char->name);
	}

	/** Add one item to the loot roll */
	public function addLootItem(string $input, int $multiloot, string $sender, bool $suppressMessage=false): void {
		$itemQL = null;
		$itemHighID = null;
		$itemLowID = null;
		$itemName = null;
		// Check if the item is a link
		if (count($arr = Safe::pregMatch("|^<a href=['\"]itemref://(\\d+)/(\\d+)/(\\d+)[\"']>(.+)</a>(.*)$|i", $input))) {
			$itemQL = (int)$arr[3];
			$itemHighID = (int)$arr[1];
			$itemLowID = (int)$arr[2];
			$itemName = $arr[4];
		} elseif (count($arr = Safe::pregMatch("|^(.+)<a href=[\"']itemref://(\\d+)/(\\d+)/(\\d+)[\"']>(.+)</a>(.*)$|i", $input))) {
			$itemQL = (int)$arr[4];
			$itemHighID = (int)$arr[2];
			$itemLowID = (int)$arr[3];
			$itemName = $arr[5];
		} else {
			$itemName = $input;
		}

		$row = $this->db->table(AODBEntry::getTable())
			->whereIlike('name', $itemName)
			->firstObj(AODBEntry::class);
		if ($row !== null) {
			$itemName = $row->name;

			// Save the icon
			$looticon = $row->icon;

			// Save the aoid and ql if not set yet
			if (!isset($itemHighID)) {
				$itemLowID = $row->lowid;
				$itemHighID = $row->highid;
				$itemQL = $row->highql;
			}
		}

		// check if the item is already on the list
		$key = $this->getLootItem($itemName);
		if ($key !== null) {
			$item = $this->loot[$key];
			$item->multiloot += $multiloot;
		} else {
			// get a slot for the item
			if (count($this->loot) > 0) {
				$key = count($this->loot) + 1;
			} else {
				$key = 1;
			}

			/** @psalm-suppress MixedArgument */
			$this->loot[$key] = $item = new LootItem(
				name: $itemName,
				icon: $looticon??null,
				added_by: $sender,
				multiloot: $multiloot,
				display: isset($itemHighID)
					? $this->displayFromIds($itemLowID??$itemHighID, $itemHighID, $itemQL??1, $itemName)
					: $itemName,
			);
		}

		$msg = B::text(
			$sender,
			' added ',
			$this->inlineDisplay($item->display),
			' (x',
			$item->multiloot,
			') to Slot ',
			B::strong("#{$key}"),
			'. To add use ',
			B::text(B::symbol(), "add {$key}"),
			', or ',
			B::text(B::symbol(), 'rem'),
			' to remove yourself.',
		);
		if ($suppressMessage) {
			return;
		}
		$this->chatBot->sendPrivate($msg);
	}

	/** Remove a single item from the loot list */
	#[NCA\HandlesCommand(self::CMD_LOOT_MANAGE)]
	#[NCA\Help\Group('loot')]
	public function lootRemCommand(CmdContext $context, #[Remove] string $action, int $key): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		// validate item existence on loot list
		if ($key === 0 || $key > count($this->loot)) {
			$context->reply(B::formatError('There is no item at slot <strong>#{slot}</strong>.', slot: $key));
			return;
		}
		// if removing this item empties the list, clear the loot list properly
		if (count($this->loot) <= 1) {
			$this->loot = [];
			$this->chatBot->sendPrivate(B::format(
				'Item in slot <strong>#{slot}</strong> was the last item in the list. The list has been cleared.',
				slot: $key,
			));
			return;
		}
		// remove the item by shifting lower items up one slot and remove last slot
		$loop = $key;
		while ($loop < count($this->loot)) {
			$this->loot[$loop] = $this->loot[$loop+1];
			$loop++;
		}
		unset($this->loot[count($this->loot)]);
		$this->chatBot->sendPrivate(B::format(
			'Removing item in slot <strong>#{slot}</strong>.',
			slot: $key,
		));
	}

	/** Create a new loot roll with the leftovers from the last roll */
	#[NCA\HandlesCommand('reroll')]
	#[NCA\Help\Group('loot')]
	public function rerollCommand(CmdContext $context): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		// Check if a residual list exits
		if (!count($this->residual)) {
			$context->reply(B::formatError('There are no remaining items to re-add.'));
			return;
		}

		// Re-add remaining loot
		foreach ($this->residual as $key => $item) {
			$this->loot[$key] = $item;
			$this->loot[$key]->added_by = $context->char->name;
		}

		// Reset residual list
		$this->residual = [];
		// Show winner list
		$msg = B::format(
			'All remaining items have been re-added by <strong>{who}</strong>. Check {loot}.',
			who: $context->char->name,
			loot: B::text(B::symbol(), 'loot'),
		);
		$this->chatBot->sendPrivate($msg);
		if ($context->isDM()) {
			$context->reply($msg);
		}

		$msg = $this->getCurrentLootList();
		$context->reply($msg);
	}

	/** Announce the remaining loot to be free for all */
	#[NCA\HandlesCommand('ffa')]
	#[NCA\Help\Group('loot')]
	public function ffaCommand(CmdContext $context): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		// Check if a residual list exits
		if (!count($this->residual)) {
			$context->reply(B::formatError('There are no remaining items to mark ffa.'));
			return;
		}

		$window = B::window('These items are FFA');
		$numItems = 0;
		foreach ($this->residual as $key => $item) {
			if ($item->icon !== null && $this->showLootPics) {
				$window->add(B::p(B::img('rdb:' . $item->icon)));
			}
			$numItems += $item->multiloot;
			$title = B::text(
				"Slot #{$key}: ",
				($item->multiloot > 1) ? "{$item->multiloot}x " : null,
				$this->inlineDisplay($item->display),
			);
			if (strlen($item->comment) && !str_contains($item->display, $item->comment)) {
				$title = B::text($title, " ({$item->comment})");
			}
			$window->add(B::section($title));
		}

		// Reset residual list
		$this->residual = [];
		// Create FFA message
		$declared = ($numItems > 1)
			? ['All remaining items', ' were declared ']
			: ['The remaining item', ' was declared '];
		$doc = $window->asDocument(link: $declared[0]);
		$msg = B::append($doc, $declared[1], B::green('free for all'), ' by ', B::strong($context->char->name), '.');
		$this->chatBot->sendPrivate($msg);
		if ($context->isDM()) {
			$context->reply($msg);
		}
	}

	/** Determine the winner(s) of the current loot roll */
	#[NCA\HandlesCommand('flatroll')]
	#[NCA\Help\Group('loot')]
	public function flatrollCommand(CmdContext $context): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		// Check if a loot list exits
		if (!count($this->loot)) {
			$context->reply(B::formatError('There is nothing to roll atm.'));
			return;
		}

		srand(); // get a good seed

		$window = B::window('Winner List');
		// Roll the loot
		$resnum = 1;
		foreach ($this->loot as $key => $item) {
			$section = B::section($item->name);
			$numUsers = count($item->users);
			$lootHistory = new LootHistory(
				roll: $this->roll,
				dt: time(),
				pos: $key,
				amount: $item->multiloot,
				added_by: $item->added_by,
				icon: $item->icon,
				name: $item->name,
				display: $item->display,
				comment: $item->comment,
				rolled_by: $context->char->name,
			);
			if ($numUsers === 0) {
				$section->add(B::p('Winners: ', B::grey($this->noOneAddedName)));
				$this->residual[$resnum] = $item;
				$resnum++;
				$lootHistory->winner = null;
				$this->db->insert($lootHistory);
			} else {
				/** @psalm-var non-empty-array<string, bool> */
				$users = $item->users;
				if ($item->multiloot > 1) {
					$arrolNum = min($item->multiloot, $numUsers);
					// Get $arrolNum random values from $users
					$winners = (array)array_rand($users, $arrolNum);
					foreach ($winners as $winner) {
						$lootHistory->winner = $winner;
						$this->db->insert($lootHistory);
					}
					$item->users = [];
					$section->add(B::p(
						($numUsers === 1) ? 'Winner: ' : 'Winners: ',
						B::join(
							array_map(
								static fn (string $name): InlineContent => B::strong($name),
								$winners
							),
							', '
						)
					));

					if ($arrolNum < $item->multiloot) {
						$newmultiloot = $item->multiloot - $arrolNum;
						$this->residual[$resnum] = $item;
						$this->residual[$resnum]->multiloot = $newmultiloot;
						$resnum++;
					}
				} else {
					$winner = array_rand($users, 1);
					$lootHistory->winner = $winner;
					$this->db->insert($lootHistory);
					$section->add(B::p('Winner: ', B::green($winner)));
				}
			}
			$window->add($section);
		}

		// Reset loot
		$this->loot = [];
		$this->roll++;

		// Show winner list
		if (count($this->residual) > 0) {
			$window->add(B::p(
				B::cmd('reroll', 'Reroll remaining items'),
				B::br(),
				B::cmd('ffa', 'Announce remaining items FFA'),
			));
		}
		$msg = $window->asDocument();
		if (count($this->residual) > 0) {
			$msg = B::append(
				$msg,
				' (There are item(s) left to be rolled. To re-add, type ',
				B::symbol(),
				'reroll, or use ',
				B::symbol(),
				'ffa to make them free for all)',
			);
		}

		$this->chatBot->sendPrivate($msg);
		if ($context->isDM()) {
			$context->reply($msg);
		}
	}

	/** Add yourself to a loot roll */
	#[NCA\HandlesCommand('add')]
	#[NCA\Help\Group('loot')]
	public function addCommand(CmdContext $context, int $slot): void {
		$found = false;
		if (count($this->loot) === 0) {
			$this->chatBot->sendMassTell('No loot list available.', $context->char->name);
			return;
		}
		// Check if the slot exists
		if (!isset($this->loot[$slot])) {
			$msg = 'The slot you are trying to add in does not exist.';
			$this->chatBot->sendMassTell($msg, $context->char->name);
			return;
		}

		// Remove the player from other slots if set
		$found = false;
		foreach ($this->loot as $key => $item) {
			if ($this->loot[$key]->users[$context->char->name] === true) {
				unset($this->loot[$key]->users[$context->char->name]);
				$found = true;
			}
		}

		// Add the player to the chosen slot
		$this->loot[$slot]->users[$context->char->name] = true;

		if ($found === false) {
			$privMsg = B::format('{who} added to "<strong>{name}</strong>".', who: $context->char->name, name: $this->loot[$slot]->name);
			$tellMsg = B::formatSuccess('You added to "<strong>{name}</strong>".', name: $this->loot[$slot]->name);
		} else {
			$privMsg = B::format('{who} changed to "<strong>{name}</strong>".', who: $context->char->name, name: $this->loot[$slot]->name);
			$tellMsg = B::formatSuccess('You changed to "<strong>{name}</strong>".', name: $this->loot[$slot]->name);
		}

		if ($this->addOnLoot & 1) {
			$this->chatBot->sendMassTell($tellMsg, $context->char->name);
		}
		if ($this->addOnLoot & 2) {
			$this->chatBot->sendPrivate($privMsg);
		}
	}

	/** Remove yourself from all loot rolls */
	#[NCA\HandlesCommand('rem')]
	#[NCA\Help\Group('loot')]
	public function remCommand(CmdContext $context): void {
		if (count($this->loot) === 0) {
			$this->chatBot->sendTell(
				B::formatError('There is nothing to remove you from.'),
				$context->char->name
			);
			return;
		}
		foreach ($this->loot as $key => $item) {
			if ($this->loot[$key]->users[$context->char->name] === true) {
				unset($this->loot[$key]->users[$context->char->name]);
			}
		}

		$player = $this->playerManager->byName($context->char->name);
		if (!isset($player) || $player->gender === 'Neuter') {
			$privMsg = B::format('{who} removed themselves from all rolls.', who: $context->char->name);
		} elseif ($player->gender === 'Female') {
			$privMsg = B::format('{who} removed herself from all rolls.', who: $context->char->name);
		} else {
			$privMsg = B::format('{who} removed himself from all rolls.', who: $context->char->name);
		}
		$tellMsg = B::formatSuccess('You removed yourself from all rolls.');
		if ($this->addOnLoot & 1) {
			$this->chatBot->sendMassTell($tellMsg, $context->char->name);
		}
		if ($this->addOnLoot & 2) {
			$this->chatBot->sendPrivate($privMsg);
		}
	}

	/** Get the current loot list */
	public function getCurrentLootList(): Content {
		if (!count($this->loot)) {
			return B::text('No loot list exists yet.');
		}
		return $this->lootListWindow()->asDocument();
	}

	/** Add all items from a raid_loot to the loot list */
	public function addRaidToLootList(string $addedBy, string $raid, string $category): bool {
		// clear current loot list
		$this->loot = [];
		$count = 1;

		$data = $this->db->table(RaidLoot::getTable())
			->where(['raid' => $raid, 'category' => $category])
			->asObj(RaidLoot::class);

		if ($data->count() === 0) {
			return false;
		}

		/** @var Collection<string,Collection<int,AODBEntry>> */
		$itemsByBame =$this->itemsController->getByNames(...$data->pluckStrings('name')->toArray())
			->groupByString('name');
		$data->each(static function (RaidLoot $loot) use ($itemsByBame): void {
			$loot->item = $itemsByBame->get($loot->name)
				?->where('lowql', '<=', $loot->ql)
				?->where('highql', '>=', $loot->ql)
				?->first();
		});

		foreach ($data as $row) {
			$link = $this->displayLink($row->item, $row->ql);
			$display = $link ?? $row->name;
			if ($row->comment !== '') {
				// A link is stored as AoXML, a plain name as plain text
				$display .= ' (' . (isset($link) ? htmlspecialchars($row->comment, \ENT_QUOTES | \ENT_XML1) : $row->comment) . ')';
			}
			$this->loot[$count] = new LootItem(
				comment: $row->comment,
				icon: $row->item->icon ?? null,
				multiloot: $row->multiloot,
				name: $row->name,
				added_by: $addedBy,
				display: $display,
			);

			$count++;
		}

		return true;
	}

	/** Get the loot key for the item with the name $name */
	public function getLootItem(string $name): ?int {
		foreach ($this->loot as $key => $item) {
			if ($item->name === $name) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * Add one or more items to the loot roll by just pasting them, one after the other
	 * This can be used as loot command for AOIA
	 */
	#[NCA\HandlesCommand('mloot')]
	#[NCA\Help\Group('loot')]
	public function mlootCommand(CmdContext $context, #[SpaceOptional] PItem ...$items): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		foreach ($items as $item) {
			$this->addLootItem($item(), 1, $context->char->name, true);
		}
		$lootList = count($this->loot)
			? $this->lootListWindow()->link()
			: B::text('No loot list exists yet.');
		$this->chatBot->sendPrivate(B::document(
			B::text($context->char->name, ' added ', count($items), ' items to the '),
			$lootList,
			'.',
		));
	}

	protected function getLootEntryID(int $id): ?RaidLoot {
		$raidLoot = $this->db->table(RaidLoot::getTable())
			->where('id', $id)
			->firstObj(RaidLoot::class);
		if (!isset($raidLoot)) {
			return null;
		}
		if (isset($raidLoot->aoid)) {
			$raidLoot->item = $this->itemsController->findById($raidLoot->aoid);
		} else {
			$raidLoot->item = $this->itemsController->getByNames($raidLoot->name)
				->where('lowql', '<=', $raidLoot->ql)
				->where('highql', '>=', $raidLoot->ql)
				->first();
		}
		return $raidLoot;
	}

	/** The window with the current loot list, to be linked or replied to */
	private function lootListWindow(): WindowBuilder {
		$players = 0;
		foreach ($this->loot as $item) {
			$players += count($item->users);
		}
		$window = B::window('Loot List (Items: ' . count($this->loot) . ", Players: {$players})");
		$window->add(B::p('Use ', B::cmd('flatroll'), ' to roll.'));
		foreach ($this->loot as $key => $item) {
			$add = B::cmd("add {$key}", 'add');
			$rem = B::cmd('rem', 'remove');
			$addedPlayers = count($item->users);

			if ($item->icon !== null && $this->showLootPics) {
				$window->add(B::p(B::img('rdb:' . $item->icon)));
			}

			$title = B::text(
				'Slot #',
				$key,
				': ',
				($item->multiloot > 1) ? "{$item->multiloot}x " : null,
				$this->inlineDisplay($item->display),
			);
			if (strlen($item->comment) && !str_contains($item->display, $item->comment)) {
				$title = B::text($title, " ({$item->comment})");
			}
			$title = B::text($title, ' - [', $add, '] [', $rem, ']');
			$section = B::section($title);
			if ($addedPlayers > 0) {
				$section->add(B::p(
					'Players added (',
					B::strong((string)$addedPlayers),
					'): ',
					B::join(
						array_map(
							static fn (string $name): InlineContent => B::yellow($name),
							array_keys($item->users)
						),
						', '
					)
				));
			}
			$window->add($section);
		}

		return $window;
	}

	/** The winner(s) of a rolled slot */
	private function getWinners(string ...$winners): InlineContent {
		$prefix = (count($winners) === 1) ? 'Winner: ' : 'Winners: ';
		if (count($winners) === 0) {
			return B::text($prefix, '<No one added>');
		}
		return B::text($prefix, B::join(
			array_map(
				static fn (string $winner): InlineContent => B::green($winner),
				$winners
			),
			', '
		));
	}

	/**
	 * The stored display of a loot slot/history entry as inline content
	 *
	 * Display fields hold AoXML item links now, but were BBML item links
	 * before, and can be plain names, so the format is detected.
	 */
	private function inlineDisplay(string $display): InlineContent {
		if (str_starts_with($display, '<item')) {
			return $this->markup->inlineAoXml($display) ?? B::text(strip_tags($display));
		}
		if (str_starts_with($display, '<a ')) {
			return $this->markup->inlineBbml($display) ?? B::text(strip_tags($display));
		}
		return B::text($display);
	}

	/** The AoXML string of an item link for the display fields stored in the database */
	private function displayLink(?AODBEntry $item, ?int $ql=null, ?string $label=null): ?string {
		if (!isset($item)) {
			return null;
		}
		return $this->displayFromIds(
			$item->lowid,
			$item->highid,
			$ql ?? $item->lowql,
			$label ?? $item->getNameAtQL($ql ?? $item->lowql),
		);
	}

	/** The AoXML string of an item link by IDs for the display fields stored in the database */
	private function displayFromIds(int $lowID, int $highID, int $ql, string $name): string {
		return trim((new AoXmlSerializer())->export(
			B::document(B::item($lowID, $highID, $ql, $name)),
			$this->markup->context(),
		));
	}

	/**
	 * @param Collection<int,LootHistory> $items
	 *
	 * @return Collection<int,LootHistory>
	 */
	private function compressLootHistory(Collection $items): Collection {
		$lastRoll = 0;
		$lastPos = 0;

		/** @var Collection<int,LootHistory> */
		$compressedList = new Collection();
		foreach ($items as $item) {
			if ($lastRoll === $item->roll && $lastPos === $item->pos) {
				if (!isset($item->winner)) {
					continue;
				}

				$compressedList->lastOrFail()->winners []= $item->winner;
				continue;
			}
			if (isset($item->winner)) {
				$item->winners = [$item->winner];
			}
			$compressedList->push($item);
			$lastRoll = $item->roll;
			$lastPos = $item->pos;
		}
		return $compressedList;
	}
}
