<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE;

use Amp\{CancelledException, TimeoutCancellation};
use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Node\Align;
use EventSauce\ObjectHydrator\UnableToHydrateObject;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Exceptions\UserException,
	Hydrator,
	ModuleInstance,
	ParamClass\PItem,
	Types\AOIcon,
	Types\AOItemSpec,
};
use Nadybot\Core\Types\{AccessLevel, ItemFlag};
use Safe\Exceptions\JsonException;
use Throwable;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'gmi',
		accessLevel: AccessLevel::Guest,
		description: 'Search GMI for an item',
	),
]
class GmiController extends ModuleInstance {
	public const string EU_GMI_API = 'https://gmi.eu.nadybot.org/v1.0';
	public const string US_GMI_API = 'https://gmi.us.nadybot.org/v1.0';

	/** How many orders of each kind to show */
	private const int MAX_ORDERS = 10;

	/** GMI API to use */
	#[NCA\Setting\Text(options: [self::EU_GMI_API, self::US_GMI_API])]
	public string $gmiApi = self::EU_GMI_API;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private ItemsController $itemsController;

	/**
	 * Contact the GMI API and return the parsed results
	 *
	 * @throws UserException on any  error
	 */
	public function getPricesFromGmi(AOItemSpec $item): GmiResult {
		try {
			$httpClient = $this->builder->build();

			$response = $httpClient->request(
				new Request(rtrim($this->gmiApi, '/') . "/aoid/{$item->getLowID()}"),
				new TimeoutCancellation(10),
			);
			if ($response->getStatus() === 404) {
				throw new UserException("{$item->getName()} is not tradeable on GMI.");
			}
			if ($response->getStatus() !== 200) {
				throw new UserException(
					'The GMI API is encountered a temporary error. '.
					'Please try again later.'
				);
			}
			$body = $response->getBody()->buffer(new TimeoutCancellation(10));

			$gmiResult = Hydrator::hydrateString(GmiResult::class, $body);
		} catch (UserException $e) {
			throw $e;
		} catch (JsonException $e) {
			throw new UserException('The GMI API returned invalid data.', 0, $e);
		} catch (UnableToHydrateObject $e) {
			throw new UserException('The GMI API returned invalid data.', 0, $e);
		} catch (CancelledException $e) {
			throw new UserException('The GMI API timed out', 0, $e);
		} catch (Throwable $e) {
			throw new UserException('Unknown error occurred contacting the GMI API.', 0, $e);
		}
		return $gmiResult;
	}

	/** Check prices on GMI for an item */
	#[NCA\HandlesCommand('gmi')]
	public function gmiIdCommand(CmdContext $context, int $itemId): void {
		$entry = $this->itemsController->findById($itemId);
		$this->gmiCommand($context, $entry);
	}

	/** Check prices on GMI for an item */
	#[NCA\HandlesCommand('gmi')]
	public function gmiItemCommand(CmdContext $context, PItem $item): void {
		$entry = $this->itemsController->findById($item->lowID);
		$this->gmiCommand($context, $entry, $item->ql);
	}

	/** Check prices on GMI for an item */
	#[NCA\HandlesCommand('gmi')]
	public function gmiSearchCommand(CmdContext $context, string $search): void {
		$matches = $this->itemsController->findItemsFromLocal($search, null);
		$perfectMatches = array_filter(
			$matches,
			static function (ItemSearchResult $item) use ($search): bool {
				return strcasecmp($item->name, $search) === 0;
			}
		);
		if (count($perfectMatches) === 1) {
			$matches = [array_shift($perfectMatches)];
		} else {
			/** @var array<int,bool> */
			$usedIds = [];
			$matches = array_values(
				array_filter(
					$matches,
					static function (ItemSearchResult $item) use (&$usedIds): bool {
						if ($item->flags->has(ItemFlag::NO_DROP)) {
							return false;
						}
						if (isset($usedIds[$item->lowid])) {
							return false;
						}
						$usedIds[$item->lowid] = true;
						return true;
					}
				)
			);
		}
		if (count($matches) === 1) {
			$entry = $this->itemsController->findById($matches[0]->lowid);
			$this->gmiCommand($context, $entry);
			return;
		}
		$lines = [];
		foreach ($matches as $item) {
			$useQL = (string)$item->ql;
			if ($item->highql !== $item->lowql) {
				$useQL .= "-{$item->highql}";
			}
			$lines []= B::text('[', B::cmd("gmi {$item->lowid}", 'GMI'), '] ', $item->itemLink(), " (QL {$useQL})");
		}
		if (count($lines) === 0) {
			$context->reply(B::format('No tradeable items found matching <kbd>{search}</kbd>.', search: $search));
			return;
		}
		$window = B::window('Items matching your search (' . count($lines) . ')')
			->add(B::section("Items matching {$search}")->add(B::p(B::join($lines, B::br()))));
		$context->reply($window->asDocument());
	}

	protected function gmiCommand(CmdContext $context, ?AODBEntry $item, ?int $ql=null): void {
		if (!isset($item)) {
			$context->reply(B::error('This item does not exist.'));
			return;
		}
		if ($item->flags->has(ItemFlag::NO_DROP)) {
			$context->reply(B::error('NODROP items cannot be traded via GMI.'));
			return;
		}

		$gmiResult = $this->getPricesFromGmi($item);
		$message = $this->renderGmiResult($gmiResult, $item, $ql);
		$context->reply($message);
	}

	protected function renderGmiResult(GmiResult $gmi, AOItemSpec&AOIcon $item, ?int $ql=null): Content {
		if (!count($gmi->buyOrders) && !count($gmi->sellOrders)) {
			return B::text('There are no orders on GMI.');
		}
		$numBuy = count($gmi->buyOrders);
		$numSell = count($gmi->sellOrders);
		$withQL = $item->getLowQL() !== $item->getHighQL();
		$window = B::window("GMI orders for {$item->getName()} ({$numBuy} buy, {$numSell} sell)")
			->add(
				B::p($item->itemLink($ql, $item->iconImage())),
				B::section(self::ordersTitle('Buy orders', $numBuy))->add(
					$this->renderOrders(array_slice($gmi->buyOrders, 0, self::MAX_ORDERS), 'Buyer', $withQL, $ql)
				),
				B::section(self::ordersTitle('Sell orders', $numSell))->add(
					$this->renderOrders(array_slice($gmi->sellOrders, 0, self::MAX_ORDERS), 'Seller', $withQL, $ql)
				),
			);
		return $window->asDocument();
	}

	private static function ordersTitle(string $title, int $count): string {
		return $count > self::MAX_ORDERS ? "{$title} (top " . self::MAX_ORDERS . ' only)' : $title;
	}

	/**
	 * A table of the orders, the QLs the searched QL is in green
	 *
	 * @param list<GmiBuyOrder>|list<GmiSellOrder> $orders
	 */
	private function renderOrders(array $orders, string $trader, bool $withQL, ?int $ql): Content {
		if (count($orders) === 0) {
			return B::p('- none -');
		}
		$table = B::table()->addHeaderRow(
			B::th('Count', align: Align::Right),
			$withQL ? B::th('QL', align: Align::Right) : null,
			B::th('Price', align: Align::Right),
			$trader,
			'Ends in',
		);
		foreach ($orders as $order) {
			$table->addRow(
				B::td("{$order->count}", align: Align::Right),
				$withQL ? B::td(self::orderQL($order, $ql), align: Align::Right) : null,
				B::td(B::strong(number_format($order->price)), align: Align::Right),
				$order instanceof GmiBuyOrder ? $order->buyer : $order->seller,
				B::duration($order->expiration),
			);
		}
		return $table;
	}

	private static function orderQL(GmiBuyOrder|GmiSellOrder $order, ?int $ql): string|InlineContent {
		if ($order instanceof GmiSellOrder) {
			return (string)$order->ql;
		}
		$range = ($order->minQl === $order->maxQl) ? "{$order->maxQl}" : "{$order->minQl}-{$order->maxQl}";
		if (isset($ql) && ($order->minQl <= $ql) && ($order->maxQl >= $ql)) {
			return B::green($range);
		}
		return $range;
	}
}
