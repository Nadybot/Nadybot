<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Node\Align;
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	CommandAlias,
	Config\BotConfig,
	DB,
	EventManager,
	Markup,
	MessageHub,
	ModuleInstance,
	Nadybot,
	ParamClass\PCharacter,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\CommandReply,
};
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Modules\RAFFLE_MODULE\RaffleItem;
use Revolt\EventLoop;

/**
 * This class contains all functions necessary to deal with points in a raid
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Auctions'),
	NCA\DefineCommand(
		command: 'bid',
		alias: 'auction',
		accessLevel: AccessLevel::Member,
		description: 'Bid points for an auctioned item',
	),
	NCA\DefineCommand(
		command: AuctionController::CMD_BID_AUCTION,
		accessLevel: AccessLevel::RaidLeader1,
		description: 'Manage auctions',
	),
	NCA\DefineCommand(
		command: AuctionController::CMD_BID_REIMBURSE,
		accessLevel: AccessLevel::RaidLeader1,
		description: 'Give back points for an auction',
	),

	NCA\EmitsMessages('auction', 'start'),
	NCA\EmitsMessages('auction', 'end'),
	NCA\EmitsMessages('auction', 'cancel'),
	NCA\EmitsMessages('auction', 'bid'),
	NCA\EmitsMessages('auction', 'bid-too-low'),
	NCA\EmitsMessages('auction', 'reimburse'),
]
class AuctionController extends ModuleInstance {
	public const string CMD_BID_AUCTION = 'bid auction';
	public const string CMD_BID_REIMBURSE = 'bid reimburse';

	/** @var string */
	public const string ERR_NO_AUCTION = "There's currently nothing being auctioned.";

	/** Allow auctions only for people in the raid */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $auctionsOnlyForRaid = false;

	/** Show the name of the top bidder during the auction */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $auctionsShowMaxBidder = true;

	/** Show the names of the rival bidders */
	#[NCA\Setting\Boolean(accessLevel: AccessLevel::RaidAdmin2)]
	public bool $auctionsShowRivalBidders = false;

	/** Duration for auctions */
	#[NCA\Setting\Time]
	public int $auctionDuration = 50;

	/** Bidding grace period */
	#[NCA\Setting\Time]
	public int $auctionMinTimeAfterBid = 5;

	/** Refund tax in percent */
	#[NCA\Setting\Number]
	public int $auctionRefundTax = 10;

	/** Refund minimum tax in points */
	#[NCA\Setting\Number]
	public int $auctionRefundMinTax = 0;

	/** Refund maximum tax in points */
	#[NCA\Setting\Number]
	public int $auctionRefundMaxTax = 0;

	/** Refund maximum age of auction */
	#[NCA\Setting\Time]
	public int $auctionRefundMaxTime = 3_600; // 1h

	/** Layout of the auction announcement */
	#[NCA\Setting\Options(options: [
		'Simple' => 1,
		'Yellow border' => 2,
		'Yellow header' => 3,
		'Pink border' => 4,
		'Rainbow border' => 5,
	])]
	public int $auctionAnnouncementLayout = 2;

	/** Layout of the winner announcement */
	#[NCA\Setting\Options(options: [
		'Simple' => 1,
		'Yellow border' => 2,
		'Yellow header' => 3,
		'Pink border' => 4,
		'Rainbow border' => 5,
		'Gratulations' => 6,
	])]
	public int $auctionWinnerAnnouncement = 1;

	/** Message to show when no one bid on an item */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'Auction is over. No one placed any bids. Do not loot it.',
			'Auction is over. No one placed any bids. The item is <strong>FFA</strong>!',
			'Auction is over. No one placed any bids. {item} is <strong>FFA</strong>!',
		],
		exampleValues: [
			'item' => '<item id="267528" ql="300">Item</item>',
		],
	)]
	public string $unauctionedItemMessage = 'Auction is over. No one placed any bids. Do not loot it.';

	/**
	 * A list of suggested bids for the auction popup
	 *
	 * @var list<string>
	 */
	#[NCA\Setting\ArrayOfText]
	public array $bidPresets = [];

	public ?Auction $auction = null;
	protected ?string $auctionTimer = null;
	protected ?int $auctionEnds = null;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private RaidController $raidController;

	#[NCA\Inject]
	private RaidPointsController $raidPointsController;

	#[NCA\Inject]
	private RaidBlockController $raidBlockController;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandAlias->register($this->moduleName, 'bid history', 'bh');
	}

	/** Auction an item */
	#[NCA\HandlesCommand(self::CMD_BID_AUCTION)]
	public function bidStartCommand(
		CmdContext $context,
		#[Str('start')] string $action,
		string $item
	): void {
		if ($this->auctionsOnlyForRaid && !isset($this->raidController->raid)) {
			$context->reply(B::error(RaidController::ERR_NO_RAID));
			return;
		}
		if (isset($this->auction)) {
			$context->reply(B::error("There's already an auction running."));
			return;
		}
		$auction = new Auction(
			item: RaffleItem::fromString($item),
			auctioneer: $context->char->name,
			end: time() + $this->auctionDuration,
		);
		$this->startAuction($auction);
	}

	/** Cancel the running auction */
	#[NCA\HandlesCommand(self::CMD_BID_AUCTION)]
	#[NCA\Help\Group('auction')]
	public function bidCancelCommand(
		CmdContext $context,
		#[Str('cancel')] string $action
	): void {
		if (!isset($this->auction)) {
			$context->reply(B::error(static::ERR_NO_AUCTION));
			return;
		}
		if (isset($this->auctionTimer)) {
			EventLoop::cancel($this->auctionTimer);
			$this->auctionTimer = null;
		}
		$event = new AuctionCancelEvent(auction: $this->auction);
		$this->auction = null;
		$this->eventManager->dispatch($event);
	}

	/** End the running auction prematurely */
	#[NCA\HandlesCommand(self::CMD_BID_AUCTION)]
	public function bidEndCommand(
		CmdContext $context,
		#[Str('end')] string $action
	): void {
		if (!isset($this->auction)) {
			$context->reply(B::error(static::ERR_NO_AUCTION));
			return;
		}
		$this->endAuction($context->char->name);
	}

	/**
	 * Refund someone for an accidentally won auction
	 *
	 * This will refund &lt;winner&gt; for the last auction they have won.
	 * It will usually not give them back the full amount, but subtract
	 * a small "tax", as configured on the bot.
	 *
	 * You cannot refund further back than the last auction &lt;winner&gt; has won.
	 *
	 * If you want custom refunds or refunds further back than the last
	 * auction, take a look at the '<symbol>points add' and '<symbol>points rem' commands.
	 */
	#[NCA\HandlesCommand(self::CMD_BID_REIMBURSE)]
	public function bidReimburseCommand(
		CmdContext $context,
		#[Str('reimburse', 'payback', 'refund')] string $action,
		PCharacter $winner
	): void {
		$winner = $winner();

		$lastAuction = $this->db->table(DBAuction::getTable())
			->where('winner', $winner)
			->orderByDesc('id')
			->firstObj(DBAuction::class);
		if ($lastAuction === null) {
			$context->reply(B::formatError(
				"<strong>{winner}</strong> hasn't won any auction that they could be reimbursed for.",
				winner: $winner,
			));
			return;
		}
		$item = $this->auctionItem($lastAuction->item);
		$maxAge = $this->auctionRefundMaxTime;
		if (time() - $lastAuction->end > $maxAge) {
			$context->reply(B::formatError(
				'<strong>{item}</strong> was auctioned longer than {age} ago and can no longer be reimbursed.',
				item: $item,
				age: B::duration($maxAge),
			));
			return;
		}
		if ($lastAuction->reimbursed) {
			$context->reply(B::formatError(
				'<strong>{winner}</strong> was already reimbursed for {item}.',
				winner: $lastAuction->winner,
				item: $item,
			));
			return;
		}
		$minPenalty = $this->auctionRefundMinTax;
		$maxPenalty = $this->auctionRefundMaxTax;
		$penalty = $this->auctionRefundTax;
		$percentualPenalty = (int)ceil(($lastAuction->cost??0) * $penalty / 100);
		if ($maxPenalty > 0) {
			$giveBack = max(
				($lastAuction->cost??0) - min($maxPenalty, max($minPenalty, $percentualPenalty, 0)),
				0
			);
		} else {
			$giveBack = max(
				($lastAuction->cost??0) - max($minPenalty, $percentualPenalty, 0),
				0
			);
		}
		if ($minPenalty > 0 && isset($lastAuction->cost) && $lastAuction->cost <= $minPenalty) {
			$context->reply(B::formatError(
				'The minimum penalty for a refund is {min} points. So if the cost of {item} is {cost} points, '.
				'0 points would be given back.',
				min: $minPenalty,
				item: $item,
				cost: $lastAuction->cost,
			));
			return;
		}
		if ($giveBack === 0) {
			$context->reply(B::formatError(
				'{cost} minus the {penalty}% penalty would result in 0 points given back.',
				cost: B::count($lastAuction->cost ?? 0, 'point'),
				penalty: $penalty,
			));
			return;
		}
		if (!isset($lastAuction->winner)) {
			$context->reply(B::error("Somehow, the last auction I found didn't have a winner."));
			return;
		}
		$raid = $this->raidController->raid ?? null;
		$this->raidPointsController->modifyRaidPoints(
			$lastAuction->winner,
			$giveBack,
			true,
			'Refund for ' . $lastAuction->item,
			$context->char->name,
			$raid
		);
		$this->db->table(DBAuction::getTable())
			->where('id', $lastAuction->id)
			->update(['reimbursed' => true]);
		$penaltyText = match (true) {
			$minPenalty > $percentualPenalty => "{$minPenalty} points min penalty",
			$maxPenalty > 0 && $maxPenalty < $percentualPenalty => "{$maxPenalty} points max penalty",
			default => "{$penalty}% penalty",
		};
		$this->routeMessage('reimburse', B::format(
			'<strong>{winner}</strong> was reimbursed <strong>{points}</strong> {pointWord} ({cost} - {penalty}) for {item}.',
			winner: $lastAuction->winner,
			points: $giveBack,
			pointWord: ($giveBack > 1) ? 'points' : 'point',
			cost: $lastAuction->cost,
			penalty: $penaltyText,
			item: $item,
		));
	}

	/**
	 * Place a bid for the currently running auction
	 *
	 * This is your maximum offer which the bot will use to automatically bid
	 * against other players bidding on the same item.
	 * The bot will only use up as much of your maximum offer as necessary to
	 * win the auction.
	 *
	 * You can also use the same command to increase an already given maximum offer,
	 * but not to lower it.
	 */
	#[NCA\HandlesCommand('bid')]
	public function bidCommand(CmdContext $context, int $bid): void {
		if (!$context->isDM()) {
			$context->reply(B::formatError('The <strong>{command}</strong> command only works in tells.', command: B::text(B::symbol(), 'bid')));
			return;
		}
		if (!isset($this->auction)) {
			$context->reply(B::error(static::ERR_NO_AUCTION));
			return;
		}
		if ($this->raidBlockController->isBlocked($context->char->name, RaidBlockController::AUCTION_BIDS)) {
			$context->reply(B::formatError(
				'You are currently blocked from {activity}.',
				activity: $this->raidBlockController->blockToString(RaidBlockController::AUCTION_BIDS),
			));
			return;
		}
		if (
			$this->auctionsOnlyForRaid
			&& (
				!isset($this->raidController->raid->raiders[$context->char->name])
				|| isset($this->raidController->raid->raiders[$context->char->name]->left)
			)
		) {
			$context->reply(B::error('This auction is for the members of the current raid only.'));
			return;
		}
		$myPoints = $this->raidPointsController->getRaidPoints($context->char->name);
		if ($myPoints === null) {
			$context->reply(B::error("You haven't earned any raid points yet."));
			return;
		}
		if ($myPoints < $bid) {
			$context->reply(B::formatError('You only have <strong>{points}</strong> raid points.', points: $myPoints));
			return;
		}
		$this->bid($context->char->name, $bid, $context);
	}

	/** See a list of the last 40 auctions */
	#[NCA\HandlesCommand('bid')]
	public function bidHistoryCommand(
		CmdContext $context,
		#[Str('history')] string $action
	): void {
		$items = $this->db->table(DBAuction::getTable())
			->orderByDesc('id')
			->limit(40)
			->asObj(DBAuction::class);
		if ($items->isEmpty()) {
			$context->reply(B::text('No auctions have ever been started on this bot.'));
			return;
		}
		$context->reply(
			B::window('Last auctions (' . count($items) . ')')
				->add($this->auctionTable($items))
				->asDocument()
		);
	}

	/** Search the bid history for an item */
	#[NCA\HandlesCommand('bid')]
	public function bidHistorySearchCommand(
		CmdContext $context,
		#[Str('history')] string $action,
		string $search
	): void {
		$shortcuts = [
			'boc'  => ['%Burden of Competence%'],
			'acdc' => ['%Alien Combat Directive Controller%', '%acdc%', '%Invasion Plan%'],
			'belt' => ['%Inertial Adjustment Processing Unit%'],
			'apf belt' => ['%Inertial Adjustment Processing Unit%'],
			'vlrd' => ['%Visible Light Remodulation Device%', '%vlrd%'],
			'eru' => ['%Energy Redistribution Unit%'],
			'nac' => ['%Notum Amplification Coil%'],
			'ape' => ['%Action Probability Estimator%'],
		];
		$quickSearch = $shortcuts[strtolower($search)] ?? [];
		$query = $this->db->table(DBAuction::getTable());
		// @mago-expect analysis:unreachable-else-clause
		if (count($quickSearch) > 0) {
			foreach ($quickSearch as $searchTerm) {
				$query->orWhereIlike('item', $searchTerm);
			}
		} else {
			$this->db->addWhereFromParams(
				$query,
				Safe::pregSplit('/\s+/', $search),
				'item'
			);
		}

		$items = (clone $query)
			->orderByDesc('end')
			->limit(40)
			->asObj(DBAuction::class);
		if ($items->isEmpty()) {
			$context->reply(B::formatError('Nothing matched <kbd>{search}</kbd>.', search: $search));
			return;
		}

		$mostExpensiveItem = (clone $query)
			->orderByDesc('cost')
			->limit(1)
			->asObj(DBAuction::class)->firstOrFail();
		$avgCost = (int)(clone $query)->avg('cost');
		$queryLastTen = (clone $query)->orderByDesc('id')->limit(10);
		$avgCostLastTen = (int)$this->db->fromSub($queryLastTen, 'last_auctions')
			->avg('cost');
		$context->reply(
			B::window("Auction history results for {$search}")->add(
				B::section('Most expensive result', B::p(B::format(
					'On {date}, <strong>{winner}</strong> paid <strong>{cost}</strong> raid points for {item}',
					date: B::date($mostExpensiveItem->end),
					winner: $mostExpensiveItem->winner,
					cost: number_format($mostExpensiveItem->cost ?? 0),
					item: $this->auctionItem($mostExpensiveItem->item),
				))),
				B::section(
					'Average cost',
					B::dl()
						->addField('Total', B::strong(number_format($avgCost, 1)))
						->addField('Last 10', B::strong(number_format($avgCostLastTen, 1))),
				),
				$this->auctionTable($items),
			)->asDocument()
		);
	}

	/** @param iterable<array-key,DBAuction> $items */
	public function auctionTable(iterable $items): Content {
		$table = B::table()->addHeaderRow('Time', B::th('Cost', align: Align::Right), 'Winner');
		foreach ($items as $item) {
			$table->addRow(
				B::datetime($item->end),
				B::td((isset($item->cost) && $item->cost > 0) ? $item->cost : '-', align: Align::Right),
				B::text(B::strong($item->winner ?? 'nobody'), ' won ', $this->auctionItem($item->item)),
			);
		}
		return $table;
	}

	/** An auctioned item as it is stored: BBML, usually with item links */
	public function auctionItem(string $item): InlineContent {
		$item = Safe::pregReplace('|"(itemref://\d+/\d+/\d+)"|', '$1', $item);
		return $this->markup->inlineBbml($item) ?? B::text(strip_tags($item));
	}

	/**
	 * Have $sender place a bid of $offer in the current auction
	 *
	 * @param string       $sender Name of the character placing the bid
	 * @param int          $offer  Height of the bid
	 * @param CommandReply $sendto Where to send messages about success/failure
	 */
	public function bid(string $sender, int $offer, CommandReply $sendto): void {
		if (!isset($this->auction)) {
			$sendto->reply(B::error(self::ERR_NO_AUCTION));
			return;
		}
		if ($offer <= $this->auction->bid) {
			$sendto->reply(B::formatError('You have to bid more than the current offer of {bid}.', bid: $this->auction->bid));
			return;
		}
		if ($sender === $this->auction->top_bidder) {
			if ($this->auction->max_bid >= $offer) {
				$sendto->reply(B::error('You cannot reduce your maximum offer.'));
				return;
			}
			$this->auction->max_bid = $offer;
			$sendto->reply(B::formatSuccess('Raised your maximum offer to <strong>{offer}</strong>.', offer: $offer));
			return;
		}

		if ($offer === $this->auction->max_bid) {
			// If both bid the same, the oldest offer has priority
			$this->auction->bid = $offer;
			if ($this->auctionsShowRivalBidders) {
				$this->routeMessage('bid-too-low', B::text("{$sender}'s bid was not high enough."));
			}
		} elseif ($offer < $this->auction->max_bid) {
			// If the new bidder bid less, than old bidder bids one more than them
			$this->auction->bid = $offer+1;
			if ($this->auctionsShowRivalBidders) {
				$this->routeMessage('bid-too-low', B::text("{$sender}'s bid was not high enough."));
			}
		} else {
			if (!$this->auctionsShowMaxBidder && isset($this->auction->top_bidder)) {
				$this->chatBot->sendMassTell(
					B::text('You are no longer the top bidder.'),
					$this->auction->top_bidder
				);
			}
			// If the new bidder bid more, then the new bid is the old max +1
			$this->auction->bid = $this->auction->max_bid+1;
			$this->auction->max_bid = $offer;
			$this->auction->top_bidder = $sender;
			$sendto->reply(B::success('You are now the top bidder.'));
		}

		$minTime = $this->auctionMinTimeAfterBid;
		// When something changes, make sure people have at least
		// $minTime seconds to place new bids
		$this->auctionEnds ??= $this->auction->end;
		if (isset($this->auctionTimer)) {
			if ($this->auctionEnds - time() < $minTime) {
				EventLoop::cancel($this->auctionTimer);
				$this->auctionTimer = EventLoop::delay($minTime, function (string $callbackId): void {
					$this->endAuction();
				});
				$this->auctionEnds = time() + $minTime;
			}
			$this->auction->end = $this->auctionEnds;
		}

		$event = new AuctionBidEvent(auction: $this->auction);
		$this->eventManager->dispatch($event);
	}

	/** Start an auction for an item */
	public function startAuction(Auction $auction): bool {
		if ($this->auction) {
			return false;
		}
		$this->auction = $auction;
		$this->auctionTimer = EventLoop::delay(
			$auction->end - time(),
			function (string $callbackId): void {
				$this->endAuction();
			}
		);
		$this->auctionEnds = $auction->end;
		$event = new AuctionStartEvent(auction: $auction);
		$this->eventManager->dispatch($event);
		return true;
	}

	/** End an auction, either forced ($sender set) or by time */
	public function endAuction(?string $sender=null): void {
		if (!$this->auction) {
			return;
		}
		if (isset($this->auctionTimer)) {
			EventLoop::cancel($this->auctionTimer);
			$this->auctionTimer = null;
		}
		$auction = $this->auction;
		$this->auction = null;
		$event = new AuctionEndEvent(auction: $auction, sender: $sender);
		$this->recordAuctionInDB($auction);
		if ($auction->bid > 0 && isset($auction->top_bidder)) {
			$this->raidPointsController->modifyRaidPoints(
				$auction->top_bidder,
				$auction->bid * -1,
				true,
				$auction->item->toString(),
				$sender ?? $this->config->main->character,
				$this->raidController->raid ?? null
			);
		}
		$this->eventManager->dispatch($event);
	}

	public function biddingInfo(): Content {
		$info = B::document(
			B::section(
				'Placing a bid',
				B::p('To place a bid, use'),
				B::indent(B::p(B::strong('/tell ', B::myname(), ' bid <points>'))),
				B::p(B::i('(Replace <points> with the number of points you would like to bid)')),
				B::p("The auction ends after {$this->auctionDuration}s, or {$this->auctionMinTimeAfterBid}s after the last bid was placed."),
			),
			B::section(
				'How it works',
				B::p(
					'Bidding works like ebay: You bid the maximum number of points you would like to spend on an item.',
					B::br(),
					'The actual number of points spent will be that of the second highest bidder plus one,',
					B::br(),
					'so you will only actually bid as many points as needed - not more.',
				),
			),
			B::section(
				'Note',
				B::p(
					'When 2 people are bidding the same amount for an item, the first person placing the bid will get the item.',
					B::br(),
					'Slowly increasing your bid might cost you points!',
				),
			),
		);
		if (count($this->bidPresets) > 0) {
			$links = array_map(
				static fn (string $amount): InlineContent => B::text('[', B::cmd("bid {$amount}", $amount), ']'),
				$this->bidPresets,
			);
			$info = B::document($info, B::p('Bid points: ', B::join($links, ' ')));
		}
		return $info;
	}

	/** The link to the popup that explains how to bid */
	public function biddingInfoLink(): InlineContent {
		return B::window('Howto bid')->add($this->biddingInfo())->link('click for info');
	}

	/**
	 * The lines above and below an auction announcement, if any
	 *
	 * @return array{0:?InlineContent,1:?InlineContent}
	 */
	public function getAnnouncementBorders(): array {
		$shortDash = str_repeat('-', 25);
		$longDash = str_repeat('-', 65);
		return match ($this->auctionAnnouncementLayout) {
			5 => [self::rainbow($longDash, 5), self::rainbow($longDash, 5)],
			4 => [B::color('#FF1493', $longDash), B::color('#FF1493', $longDash)],
			3 => [B::yellow("{$shortDash}[ AUCTION ]{$shortDash}"), null],
			2 => [B::yellow($longDash), B::yellow($longDash)],
			default => [null, null],
		};
	}

	public function getAuctionAnnouncement(Auction $auction): InlineContent {
		[$top, $bottom] = $this->getAnnouncementBorders();
		return self::framed($top, B::format(
			'<strong>{auctioneer}</strong> started an auction for <strong>{item}</strong>!{br}'.
			'You have <strong>{seconds} seconds</strong> to place bids :: {info}',
			auctioneer: $auction->auctioneer,
			item: $auction->item->display(),
			br: B::br(),
			seconds: $auction->end - time(),
			info: $this->biddingInfoLink(),
		), $bottom);
	}

	/** Announce a new auction */
	#[NCA\HandlesEvent]
	public function announceAuction(AuctionStartEvent $event): void {
		$this->routeMessage('start', $this->getAuctionAnnouncement($event->auction));
	}

	/** Announce the winner of an auction */
	#[NCA\HandlesEvent]
	public function announceAuctionWinner(AuctionEndEvent $event): void {
		if ($event->auction->top_bidder === null) {
			$item = $event->auction->item->item;
			$msg = $this->markup->renderTemplate(
				$this->unauctionedItemMessage,
				TemplateFormat::AoXml,
				// The item is BBML, usually an item link
				['item' => $this->markup->inlineBbml($item) ?? B::text(strip_tags($item))]
			);
			$this->routeMessage('end', $msg);
			return;
		}
		$this->routeMessage('end', $this->getAuctionWinnerLayout(
			$this->auctionWinnerAnnouncement,
			B::format(
				'<strong>{winner}</strong> won <strong>{item}</strong> for <strong>{bid}</strong> {points}.',
				winner: $event->auction->top_bidder,
				item: $event->auction->item->display(),
				bid: $event->auction->bid,
				points: ($event->auction->bid > 1) ? 'points' : 'point',
			),
		));
	}

	public function getAuctionWinnerLayout(int $type, InlineContent $winner): InlineContent {
		$longDash = str_repeat('-', 65);
		return match ($type) {
			6 => B::text(B::br(), self::rainbow('CONGRATULATIONS!'), '  ', $winner),
			5 => self::framed(self::rainbow($longDash, 5), $winner, self::rainbow($longDash, 5)),
			4 => self::framed(B::color('#FF1493', $longDash), $winner, B::color('#FF1493', $longDash)),
			3 => self::framed(B::yellow(str_repeat('-', 25) . '[ AUCTION ]' . str_repeat('-', 25)), $winner, null),
			2 => self::framed(B::yellow($longDash), $winner, B::yellow($longDash)),
			default => $winner,
		};
	}

	/** Announce the cancellation of an auction */
	#[NCA\HandlesEvent]
	public function announceAuctionCancellation(AuctionCancelEvent $event): void {
		$this->routeMessage('cancel', B::text('The auction was cancelled.'));
	}

	public function getRunningAuctionInfo(Auction $auction): InlineContent {
		return B::format(
			'{leader} <strong>{bid}</strong> {points}. Auction ends in <strong>{seconds} seconds</strong> :: {info}',
			leader: $this->auctionsShowMaxBidder
				? B::format('<strong>{bidder}</strong> leads with', bidder: $auction->top_bidder)
				: 'The highest offer is currently',
			bid: $auction->bid,
			points: ($auction->bid > 1) ? 'points' : 'point',
			seconds: $auction->end - time(),
			info: $this->biddingInfoLink(),
		);
	}

	/** Announce a new bid */
	#[NCA\HandlesEvent]
	public function announceAuctionBid(AuctionBidEvent $event): void {
		$this->routeMessage('bid', $this->getRunningAuctionInfo($event->auction));
	}

	protected function routeMessage(string $type, Content $message): void {
		$rMessage = $this->markup->routableMessage($message);
		$rMessage->prependPath(new Source('auction', $type));
		$this->messageHub->handle($rMessage);
	}

	/** Record a finished auction into the database so that it can be searched later on */
	protected function recordAuctionInDB(Auction $auction): bool {
		return $this->db->insert(new DBAuction(
			item: $auction->item->toString(),
			auctioneer: $auction->auctioneer,
			cost: $auction->bid,
			winner: $auction->top_bidder,
			end: $auction->end,
			reimbursed: false,
		)) > 0;
	}

	protected static function rainbow(string $text, int $length=1): InlineContent {
		if ($length < 1) {
			throw new InvalidArgumentException('Argument$length to ' . __FUNCTION__ . '() cannot be less than 1');
		}
		$colors = [
			'FF0000',
			'FFa500',
			'FFFF00',
			'00BB00',
			'6666FF',
			'EE82EE',
		];
		$parts = [];
		foreach (str_split($text, $length) as $i => $chunk) {
			$parts []= B::color('#' . $colors[$i % count($colors)], $chunk);
		}
		return B::text(...$parts);
	}

	/**
	 * A message between two lines, starting on a line of its own
	 *
	 * The first line of a message shares its line with the sender, so a
	 * wide line is never the first one.
	 */
	private static function framed(?InlineContent $top, InlineContent $message, ?InlineContent $bottom): InlineContent {
		return B::text(
			B::br(),
			isset($top) ? B::text($top, B::br()) : null,
			$message,
			isset($bottom) ? B::text(B::br(), $bottom) : null,
		);
	}
}
