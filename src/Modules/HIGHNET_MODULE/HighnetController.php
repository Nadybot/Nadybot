<?php

declare(strict_types=1);

namespace Nadybot\Modules\HIGHNET_MODULE;

use function Safe\json_decode;

use AO\Markup\{Build as B, Content};
use AO\Markup\Builder\{DdBuilder, LiBuilder, WindowBuilder};
use EventSauce\ObjectHydrator\UnableToHydrateObject;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Attributes\Parameter\StrChoice,
	Attributes\Parameter\WordStr,
	CmdContext,
	Collection,
	CommandManager,
	Config\BotConfig,
	DB,
	EventFeed,
	EventManager,
	Highway,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	Nadybot,
	Registry,
	Types\AccessLevel,
	Types\Dimension,
	Types\EventFeedHandler,
};
use Nadybot\Core\DBSchema\{Route, RouteHopColor, RouteHopFormat};
use Nadybot\Core\Events\EventFeed\{JoinPackageEvent, LeavePackageEvent, MessagePackageEvent, RoomInfoPackageEvent};
use Nadybot\Core\Modules\ALTS\{AltsController, NickController};
use Nadybot\Core\ParamClass\{PCharacter, PDuration, PUuid};
use Nadybot\Core\Routing\{Character, RoutableEvent, RoutableMessage, Source};
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;
use Revolt\EventLoop;
use Safe\Exceptions\JsonException;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\HandlesEventFeed('highnet'),
	NCA\DefineCommand(
		command: 'highnet',
		description: 'Show Highnet information',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'highnet reset',
		description: 'Reset the Highnet configuration',
		accessLevel: AccessLevel::Mod,
	),
	NCA\DefineCommand(
		command: HighnetController::FILTERS,
		description: 'Show current filters',
		accessLevel: AccessLevel::Member,
	),
	NCA\DefineCommand(
		command: HighnetController::PERM_FILTERS,
		description: 'Manage Highnet permanent filters',
		accessLevel: AccessLevel::Mod,
	),
	NCA\DefineCommand(
		command: HighnetController::TEMP_FILTERS,
		description: 'Manage Highnet temporary filters',
		accessLevel: AccessLevel::Guild,
	),
]
class HighnetController extends ModuleInstance implements EventFeedHandler {
	public const string FILTERS = 'highnet list filters';
	public const string PERM_FILTERS = 'highnet manage permanent filters';
	public const string TEMP_FILTERS = 'highnet manage temporary filters';

	public const array CHANNELS = [
		'PVM',
		'PVP',
		'Chat',
		'RP',
		'Lootrights',
	];

	/** Enable incoming and outgoing Highnet messages */
	#[NCA\Setting\Boolean]
	public bool $highnetEnabled = true;

	/** Number of messages to queue per sender when rate-limiting */
	#[NCA\Setting\Number]
	public int $highnetQueueSize = 100;

	/** Route outgoing Highnet messages internally as well */
	#[NCA\Setting\Boolean]
	public bool $highnetRouteInternally = true;

	/** The prefix to put in front of the channel name to send messages */
	#[NCA\Setting\Text(
		options: ['@', '#', '%', '=']
	)]
	public string $highnetPrefix = '@';

	/** @var list<string> */
	public array $channels = [];

	/** @var Collection<int,FilterEntry> */
	public Collection $filters;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private EventFeed $eventFeed;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private CommandManager $cmdManager;

	#[NCA\Inject]
	private AltsController $altsCtrl;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MessageHub $msgHub;

	#[NCA\Inject]
	private NickController $nickCtrl;

	/** @var array<string,HighnetChannel> */
	private array $handlers = [];

	private ?HighnetReceiver $receiverHandler=null;

	/** @var array<string,LeakyBucket> */
	private array $buckets = [];

	private bool $feedSupportsHighnet = false;

	private int $numClients = 0;

	#[NCA\Setup]
	public function setup(): void {
		$this->removeExpiredFilters();
		$this->reloadFilters();
	}

	/** Register Highnet channels */
	#[NCA\HandlesEvent]
	public function roomInfoHandler(RoomInfoPackageEvent $event): void {
		$package = $event->getPackage();
		if ($package->room !== 'highnet') {
			return;
		}
		if (
			is_array($package->extraInfo)
			&& isset($package->extraInfo['channels'])
			&& is_array($package->extraInfo['channels'])
		) {
			/**
			 * @psalm-suppress MixedPropertyTypeCoercion
			 *
			 * @mago-ignore analysis:mixed-property-type-coercion
			 */
			$this->channels = array_values($package->extraInfo['channels']);
		}
		$this->feedSupportsHighnet = true;
		if ($this->highnetEnabled) {
			$this->registerChannelHandlers();
		}
		$this->numClients = count($package->users);
	}

	/** Count Highnet clients */
	#[NCA\HandlesEvent]
	public function roomJoinHandler(JoinPackageEvent|LeavePackageEvent $event): void {
		$package = $event->getPackage();
		if ($package->room !== 'highnet') {
			return;
		}
		$this->numClients += ($package->type === $package::JOIN) ? 1 : -1;
	}

	#[NCA\SettingChangeHandler('highnet_enabled')]
	public function switchHighnetStatus(string $setting, string $old, string $new): void {
		if ($new === '1' && $this->feedSupportsHighnet) {
			$this->registerChannelHandlers();
		} else {
			$this->unregisterChannelHandlers();
		}
	}

	public function getPrettyChannelName(string $search): ?string {
		foreach ($this->channels as $channel) {
			if (strtolower($channel) === strtolower($search)) {
				return $channel;
			}
		}
		return null;
	}

	public function reloadFilters(): void {
		$this->filters = $this->db->table(FilterEntry::getTable())->asObj(FilterEntry::class);
	}

	public function removeExpiredFilters(): void {
		$this->db->table(FilterEntry::getTable())
			->whereNotNull('expires')
			->where('expires', '<=', time())
			->delete();
	}

	/** Remove expired filters */
	#[NCA\Timer(interval: '1m')]
	public function cleanExpiredFilters(): void {
		$this->removeExpiredFilters();
		$this->reloadFilters();
	}

	/** {@inheritDoc} */
	public function handleEventFeedMessage(string $room, array $data): void {
		// Nothing to do right now
	}

	/** Clean unused rate limits */
	#[NCA\Timer(interval: '10s')]
	public function clearUnusedBuckets(): void {
		$this->buckets = array_filter(
			$this->buckets,
			static function (LeakyBucket $bucket): bool {
				$emptySince = $bucket->getEmptySince();
				return isset($emptySince) && $emptySince + 10 < microtime(true);
			}
		);
	}

	/** Handle raw Highnet-messages */
	#[NCA\HandlesEvent]
	public function handleLLEventFeedMessage(MessagePackageEvent $event): void {
		if (!$this->highnetEnabled) {
			return;
		}
		$package = $event->getPackage();
		if ($package->room !== 'highnet') {
			return;
		}
		$senderUUID = $package->user;
		$body = $package->body;

		try {
			if (is_string($body)) {
				$body = json_decode($body, true);
			}
			Type\dict(Type\string(), Type\mixed())->assert($body);
			$message = Hydrator::hydrate(Message::class, $body);
			if (!$this->isWantedMessage($message)) {
				$this->logger->info('Highnet message was filtered away.');
				return;
			}
			$bucket = $this->buckets[$senderUUID] ?? null;
			if (!isset($bucket)) {
				$bucket = $this->buckets[$senderUUID] = new LeakyBucket(3, 2);
			}
			if ($bucket->getSize() > $this->highnetQueueSize) {
				$this->logger->info('Queue for {uuid} is over {bucket_size} - dropping message.', [
					'uuid' => $senderUUID,
					'bucket_size' => $this->highnetQueueSize,
				]);
				return;
			}
			$bucket->push($message);
			$nextMessage = $bucket->getNext();
			if (!isset($nextMessage)) {
				return;
			}
			$event = new HighnetEvent(message: $nextMessage);
			$this->eventManager->dispatch($event);
		} catch (UnableToHydrateObject | JsonException $e) {
			$this->logger->info('Invalid highnet-package received: {data}.', [
				'data' => $body,
				'exception' => $e,
			]);
		}
	}

	/** Handle Highnet messages */
	#[NCA\HandlesEvent]
	public function handleMessage(HighnetEvent $event): void {
		$message = $event->message;
		$handler = $this->handlers[strtolower($message->channel)]??null;
		if (!isset($handler)) {
			$this->logger->info('No handler for Highnet channel {channel} found.', [
				'channel' => $message->channel,
			]);
			return;
		}
		$rMsg = $this->nnMessageToRoutableMessage($message, B::append(
			$this->markup->importExternal($message->message),
			' [',
			$this->getInfoPopup($message)->link('details'),
			']',
		));
		$this->msgHub->handle($rMsg);
	}

	/** Show information about the Highnet connection */
	#[NCA\HandlesCommand('highnet')]
	public function highnetInfoCommand(
		CmdContext $context,
	): void {
		if ($this->highnetEnabled === false) {
			$context->reply(B::formatError('Highnet is disabled on this bot.'));
			return;
		}
		if (!$this->eventFeed->isConnected()) {
			$context->reply(B::formatError('Not connected to any feed at all.'));
			return;
		}
		if ($this->feedSupportsHighnet === false) {
			$context->reply(B::formatError('Not connected to a Highnet-capable feed.'));
			return;
		}
		$receivers = [];
		foreach ($this->channels as $channel) {
			$receivers[$channel] = $this->msgHub->getReceiversFor("highnet({$channel})");
		}
		$context->reply(self::renderInfo($this->numClients, $this->highnetPrefix, $receivers));
	}

	/**
	 * The reply of !highnet
	 *
	 * @param int                        $numClients The number of other clients
	 * @param string                     $prefix     The prefix in front of the name of a channel
	 * @param array<string,list<string>> $receivers  Where the messages of each channel are routed to
	 */
	public static function renderInfo(int $numClients, string $prefix, array $receivers): Content {
		$clients = B::strong(B::count($numClients, 'client'));
		$channels = B::dl();
		foreach ($receivers as $channel => $destinations) {
			$channels->addField(
				$channel,
				count($destinations)
					? B::text('On ', B::join($destinations, last: ' and '))
					: 'Not seen on this bot'
			);
		}
		$window = B::window('Instructions how to use Highnet')->add(
			B::section(
				'How to talk on Highnet',
				B::p('In order to talk to other bots on a Highnet channel, use'),
				B::indent(B::p(
					B::strong("{$prefix}<channel> <message>"),
					' - for example ',
					B::strong("{$prefix}chat Good morning, Rubi-Ka!"),
				)),
				B::p('You can also use abbreviations of channels, as long as they are unique:'),
				B::indent(B::p(
					"{$prefix}c, {$prefix}ch, or {$prefix}cha for {$prefix}chat, ".
					"but not {$prefix}p, since that could be {$prefix}pvp or {$prefix}pvm."
				)),
				B::p(
					"This, of course, only works if the channel you're talking to is routed to ".
					'Highnet. By default, the main channel (org-chat or private-chat) of the bot is '.
					"set up for relaying these messages, and silently discarding those that don't ".
					'match a channel.'
				),
			),
			B::section(
				'Who can read me?',
				B::p(
					'There ',
					($numClients === 1) ? 'is' : 'are',
					' currently ',
					$clients,
					' other than this bot connected to Highnet. '.
					'Each of these clients can read your messages - if they have proper routing '.
					'in place. How many people there are on each client is not exposed.'
				),
			),
			count($receivers)
				? B::section(
					'What can I read?',
					B::p('The following Highnet channels are seen on this bot:'),
					$channels,
				)
				: null,
			B::section(
				'A word about security',
				B::p(
					'Highnet uses an encrypted connection to the central server, but messages '.
					'sent through it can be accessed by anyone connected. It is a public service '.
					"available to all bots, regardless of their dimension. In fact, clients don't even ".
					'need to be on Anarchy Online, so it is theoretically possible to impersonate '.
					"someone else's account by sending fabricated information to the server. ".
					"Hence, it is crucial to exercise caution when permanently banning people's messages."
				),
				B::p(
					'This service operates without moderation, as temporary bans provide sufficient '.
					'authority for self-regulation. Both the server and this bot enforce rate limits '.
					'on messages per client. Therefore, attempting to overwhelm others with excessive '.
					'spamming will not be effective.'
				),
				B::p('Be excellent to each other!'),
			),
		);
		return B::p(
			'Connected to the following Highnet channels: ',
			count($receivers)
				? B::text(
					B::join(array_map(B::strong(...), array_keys($receivers)), last: ' and '),
					' with ',
					$clients,
					' attached',
				)
				: '<none>',
			' [',
			$window->link('instructions'),
			']',
		);
	}

	/** Reset the whole Highnet configuration and setup default routes and colors */
	#[NCA\HandlesCommand('highnet reset')]
	public function highnetInitCommand(
		CmdContext $context,
		#[Str('reset', 'init')] string $action
	): void {
		$colors = $this->msgHub::$colors;

		/** @var list<UuidInterface> */
		$colorIds = $colors->filter(static function (RouteHopColor $color): bool {
			return strncasecmp($color->hop, 'highnet', 7) === 0;
		})->pluck('id')->toList();

		/** @var list<UuidInterface> */
		$formatIds = Source::$format->filter(static function (RouteHopFormat $format): bool {
			return strncasecmp($format->hop, 'highnet', 7) === 0;
		})->pluck('id')->toList();

		$routes = $this->msgHub->getRoutes();
		$deleteIds = [];
		foreach ($routes as $route) {
			$source = $route->getSource();
			$dest = $route->getDest();
			$isHighnetRoute = (strncasecmp($source, 'highnet', 7) === 0)
				|| (strncasecmp($dest, 'highnet', 7) === 0);
			if (!$isHighnetRoute) {
				continue;
			}
			$deleteIds []= $route->getID();
			$this->msgHub->deleteRouteID($route->getID());
		}
		$routes = [];
		$hops = ['web', isset($this->config->orgId) ? 'aoorg' : "aopriv({$this->config->main->character})"];

		foreach ($hops as $hop) {
			$route = new Route(
				source: 'highnet(*)',
				two_way: false,
				destination: $hop,
			);
			$routes []= $route;

			$route = new Route(
				source: $hop,
				two_way: false,
				destination: 'highnet',
			);
			$routes []= $route;
		}

		$rhf = new RouteHopFormat(
			hop: 'highnet',
			render: true,
			format: '@%s',
		);

		$rhc = new RouteHopColor(
			hop: 'highnet',
			tag_color: '00EFFF',
			text_color: '00BFFF',
		);

		$msgRoutes = [];
		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(Route::getTable())
				->whereIn('id', $deleteIds)
				->delete();
			$this->db->table(RouteHopColor::getTable())
				->whereIn('id', $colorIds)
				->delete();
			$this->db->table(RouteHopFormat::getTable())
				->whereIn('id', $formatIds)
				->delete();
			$this->db->insert($rhc);
			$this->db->insert($rhf);
			foreach ($routes as $route) {
				$this->db->insert($route);
				$msgRoutes []= $this->msgHub->createMessageRoute($route);
			}
		} catch (Exception $e) {
			$this->db->rollback();
			$context->reply(B::formatError('{error}', error: $e->getMessage()));
			return;
		}
		$this->db->commit();
		foreach ($msgRoutes as $msgRoute) {
			$this->msgHub->addRoute($msgRoute);
		}
		$this->msgHub->loadTagColor();
		$this->msgHub->loadTagFormat();

		$context->reply(B::formatSuccess('Routing for Highnet initialized.'));
	}

	/** Show the currently active filters */
	#[NCA\HandlesCommand(self::FILTERS)]
	public function highnetListFilters(
		CmdContext $context,
		#[Str('filters', 'filter')] string $action
	): void {
		$this->cleanExpiredFilters();
		$this->reloadFilters();
		if ($this->filters->isEmpty()) {
			$context->reply('No Highnet filters are currently active.');
			return;
		}
		$list = B::ul();
		foreach ($this->filters as $filter) {
			$list->add($this->renderFilter($filter));
		}
		$context->reply(
			B::window('Highnet filters (' . $this->filters->count() . ')')
				->add(B::section('Currently active filters', $list))
				->asDocument()
		);
	}

	/** Permanently block Highnet-messages */
	#[NCA\HandlesCommand(self::PERM_FILTERS)]
	public function highnetAddPermanentUserFilters(
		CmdContext $context,
		#[Str('filter', 'filters')] string $action,
		#[Str('permanent')] string $permanent,
		#[StrChoice('bot', 'sender')] string $where,
		PCharacter $name,
		int $dimension,
	): void {
		$this->highnetAddUserFilter(
			context: $context,
			where: $where,
			name: $name,
			duration: null,
			dimension: $dimension,
		);
	}

	/** Temporarily block Highnet-messages */
	#[NCA\HandlesCommand(self::TEMP_FILTERS)]
	public function highnetAddTemporaryUserFilters(
		CmdContext $context,
		#[Str('filter', 'filters')] string $action,
		PDuration $duration,
		#[StrChoice('bot', 'sender')] string $where,
		PCharacter $name,
		int $dimension,
	): void {
		$this->highnetAddUserFilter(
			context: $context,
			where: $where,
			name: $name,
			duration: $duration,
			dimension: $dimension,
		);
	}

	/** Permanently block Highnet-messages */
	#[NCA\HandlesCommand(self::PERM_FILTERS)]
	public function highnetAddPermanentChannelFilters(
		CmdContext $context,
		#[Str('filter', 'filters')] string $action,
		#[Str('permanent')] string $permanent,
		#[Str('channel')] string $where,
		#[WordStr] string $channel,
		?int $dimension,
	): void {
		$this->highnetAddChannelFilter(
			context: $context,
			duration: null,
			channel: $channel,
			dimension: $dimension,
		);
	}

	/** Temporarily block Highnet-messages */
	#[NCA\HandlesCommand(self::TEMP_FILTERS)]
	public function highnetAddTemporaryChannelFilters(
		CmdContext $context,
		#[Str('filter', 'filters')] string $action,
		PDuration $duration,
		#[Str('channel')] string $where,
		#[WordStr] string $channel,
		?int $dimension,
	): void {
		$this->highnetAddChannelFilter(
			context: $context,
			duration: $duration,
			channel: $channel,
			dimension: $dimension,
		);
	}

	/** Permanently block Highnet-messages */
	#[NCA\HandlesCommand(self::PERM_FILTERS)]
	public function highnetAddPermanentDimensionFilter(
		CmdContext $context,
		#[Str('filter', 'filters')] string $action,
		#[Str('permanent')] string $permanent,
		#[Str('dimension')] string $where,
		int $dimension,
	): void {
		$this->highnetAddDimensionFilter($context, null, $dimension);
	}

	/** Temporarily block Highnet-messages */
	#[NCA\HandlesCommand(self::TEMP_FILTERS)]
	public function highnetAddTemporaryDimensionFilter(
		CmdContext $context,
		#[Str('filter', 'filters')] string $action,
		PDuration $duration,
		#[Str('dimension')] string $where,
		int $dimension,
	): void {
		$this->highnetAddDimensionFilter($context, $duration, $dimension);
	}

	/** Delete a Highnet filter */
	#[NCA\HandlesCommand(self::TEMP_FILTERS)]
	public function highnetDeleteFilter(
		CmdContext $context,
		#[Str('filter')] string $filter,
		#[Remove] string $action,
		PUuid $id
	): void {
		$id = $id();

		/** @var ?FilterEntry */
		$filter = $this->db
			->table(FilterEntry::getTable())
			->where('id', $id)
			->firstObj(FilterEntry::class);
		if (!isset($filter)) {
			$context->reply(B::formatError('Highnet filter <kbd>{id}</kbd> does not exist.', id: $id));
			return;
		}
		if (!isset($filter->expires)) {
			$hasPermPrivs = $this->cmdManager->couldRunCommand(
				$context,
				'highnet filter permanent dimension 5'
			);
			if (!$hasPermPrivs) {
				$context->reply(B::formatError("You don't have the required rights to delete permanent filters."));
				return;
			}
		}
		if ($this->db->table(FilterEntry::getTable())->delete($filter->id) === 0) {
			$context->reply(B::formatError('There was an unknown error deleting this filter.'));
			return;
		}
		$this->reloadFilters();
		$context->reply(B::formatSuccess(
			'Filter <strong>#{id}</strong> ({filter}) successfully deleted.',
			id: $filter->id->toString(),
			filter: $this->getFilterDescr($filter),
		));
	}

	public function dimensionToName(int $dimension): string {
		return Dimension::nameOf($dimension);
	}

	/** The window with the details of a message and the commands to block messages like it */
	public function getInfoPopup(Message $message): WindowBuilder {
		$withUid = static fn (string $name, ?int $uid): string => isset($uid) ? "{$name} (UID {$uid})" : $name;
		// Only the value itself is emphasised, not the commands behind it
		$value = static fn (string $value, string $filter): DdBuilder => B::dd(
			B::text(
				B::strong($value),
				' [',
				B::cmd("highnet filter 15m {$filter}", 'block 15min'),
				'] [',
				B::cmd("highnet filter permanent {$filter}", 'block'),
				']',
			),
			emphasised: false,
		);
		return B::window('Message details')->add(
			B::section(
				'Information about this message',
				B::dl()
					->addField('Sent', B::datetime($message->sent))
					->addField('Dimension', $value(
						"{$message->dimension} (" . $this->dimensionToName($message->dimension) . ')',
						"dimension {$message->dimension}",
					))
					->addField('Channel', $value(
						$this->getPrettyChannelName($message->channel) ?? $message->channel,
						"channel {$message->channel}",
					))
					->addField('Sender', $value(
						$withUid($message->sender_name, $message->sender_uid),
						"sender {$message->sender_name} {$message->dimension}",
					))
					->addField('Via Bot', $value(
						$withUid($message->bot_name, $message->bot_uid),
						"bot {$message->bot_name} {$message->dimension}",
					)),
			),
			B::footer(
				'Blocks on your bot have no impact on other bots.',
				B::br(),
				'Take a moment to consider before permanently blocking players or bots; '.
				'most problems resolve themselves within 15 minutes once tempers have cooled down.',
				B::br(),
				B::br(),
				'To list all currently active filters, use ',
				B::cmd('highnet filters'),
				'.',
				B::br(),
				'For information about Highnet, use ',
				B::cmd('highnet'),
				'.',
			),
		);
	}

	/** Get a string representation of the filter */
	public function getFilterDescr(FilterEntry $entry): string {
		$parts = [];
		if (isset($entry->bot_name)) {
			$part = "Bot={$entry->bot_name}";
			if (isset($entry->bot_uid)) {
				$part .= " (UID {$entry->bot_uid})";
			}
			$parts []= $part;
		} elseif (isset($entry->bot_uid)) {
			$parts []= "Bot=UID {$entry->bot_uid}";
		}
		if (isset($entry->sender_name)) {
			$part = "Character={$entry->sender_name}";
			if (isset($entry->sender_uid)) {
				$part .= " (UID {$entry->sender_uid})";
			}
			$parts []= $part;
		} elseif (isset($entry->sender_uid)) {
			$parts []= "Character=UID {$entry->sender_uid}";
		}
		if (isset($entry->dimension)) {
			$parts []= 'Dimension=' . $this->dimensionToName($entry->dimension).
				" ({$entry->dimension})";
		}
		if (isset($entry->channel)) {
			$displayChannel = $this->getPrettyChannelName($entry->channel) ?? $entry->channel;
			$parts []= "Channel={$displayChannel}";
		}
		return implode(' AND ', $parts);
	}

	/** A line of the list of filters */
	public function renderFilter(FilterEntry $entry): LiBuilder {
		$remaining = isset($entry->expires) ? $entry->expires - time() : 0;
		if ($remaining >= 60) {
			// The seconds do not matter for longer durations
			$remaining -= $remaining % 60;
		}
		return B::li(B::text(
			'[',
			B::cmd("highnet filter del {$entry->id}", 'del'),
			'] ',
			B::strong("#{$entry->id}"),
			' ',
			$this->getFilterDescr($entry),
			($remaining > 0) ? B::text(' - expires in ', B::duration($remaining)) : null,
		));
	}

	/**
	 * Route message $message that come in via routing event $event
	 * to the Highnet channel $channel
	 */
	public function handleIncoming(RoutableEvent $event, string $channel, string $message): bool {
		if (!$this->highnetEnabled) {
			$this->logger->info('Highnetr disabled - dropping message');
			return false;
		}
		if (!$this->eventFeed->isConnected()) {
			$this->logger->info('No event feed connected - dropping Highnet message');
			return false;
		}
		$sourceHop = $this->getSourceHop($event);
		if (!isset($sourceHop)) {
			$this->logger->info('No source-hop found in message to Highnet - dropping');
			return false;
		}
		if (!$this->msgHub->hasRouteFromTo("highnet({$channel})", $sourceHop)) {
			$this->logger->info('No route from {target} {source} - not routing to highnet', [
				'target' => "highnet({$channel})",
				'source' => $sourceHop,
			]);
			return false;
		}
		EventLoop::queue($this->continueHandleIncoming(...), $event, $channel, $message);
		return true;
	}

	private function continueHandleIncoming(RoutableEvent $event, string $channel, string $message): void {
		$botUid = $this->chatBot->char?->id;
		if (!isset($botUid)) {
			return;
		}
		$character = $event->getCharacter();
		if (isset($character) && !isset($character->id)) {
			$character = clone $character;
			$character->id = $this->chatBot->getUid($character->name);
		}
		$message = new Message(
			dimension: $character->dimension ?? $this->config->main->dimension,
			bot_uid: $botUid,
			bot_name: $this->config->main->character,
			sender_uid: $character?->id,
			sender_name: $character->name ?? $this->config->main->character,
			main: $character ? $this->altsCtrl->getMainOf($character->name) : null,
			nick: $character ? $this->nickCtrl->getNickname($character->name) : null,
			sent: time(),
			channel: $channel,
			message: $message,
		);
		try {
			$hwBody = Hydrator::serialize($message);
			Type\dict(Type\string(), Type\mixed())->assert($hwBody);
		} catch (Exception $e) {
			$this->logger->warning('Cannot serialize data for Highnet - dropping', [
				'message' => $message,
				'exception' => $e,
			]);
			return;
		}

		$packet = new Highway\Out\Message(room: 'highnet', body: $hwBody);
		$this->logger->debug('Sending message to Highnet: {data}', [
			'data' => $hwBody,
		]);
		$this->eventFeed->getHighwayConnection()?->send($packet);

		if (!$this->highnetRouteInternally) {
			$this->logger->info('Internal Highnet routing disabled.');
			return;
		}
		$missingReceivers = $this->getInternalRoutingReceivers($event, $channel);
		if (count($missingReceivers)) {
			$this->logger->info('Routing Highnet message internally to {targets}', [
				'targets' => $missingReceivers,
			]);
		}

		$rMsg = $this->nnMessageToRoutableMessage($message, $this->markup->importExternal($message->message));
		foreach ($missingReceivers as $missingReceiver) {
			$handler = $this->msgHub->getReceiver($missingReceiver);
			if (isset($handler)) {
				$handler->receive($rMsg, $missingReceiver);
			}
		}
	}

	/** Create a RoutableMessage with the text $content from a Highnet message */
	private function nnMessageToRoutableMessage(Message $message, Content $content): RoutableMessage {
		$rMsg = new RoutableMessage($content);
		$rMsg->setCharacter(new Character(
			name: $message->sender_name,
			id: $message->sender_uid,
			dimension: $message->dimension,
		));
		$rMsg->prependPath(new Source(
			type: 'highnet',
			name: strtolower($message->channel),
			label: $message->channel,
			dimension: $message->dimension,
		));
		return $rMsg;
	}

	private function getSourceHop(RoutableEvent $event): ?string {
		$senderHops = $event->getPath();
		if (!count($senderHops)) {
			return null;
		}
		$sourceHop = $senderHops[0]->type . '(' . $senderHops[0]->name . ')';
		$emitter = $this->msgHub->getEmitter($sourceHop);
		if (isset($emitter) && !str_contains($emitter->getChannelName(), '(')) {
			return $emitter->getChannelName();
		}
		return $sourceHop;
	}

	/**
	 * Get a list of routing destinations that would receive Highnet messages
	 * from $channel, but not messages from the origin of $event.
	 *
	 * @return list<string>
	 */
	private function getInternalRoutingReceivers(RoutableEvent $event, string $channel): array {
		$sourceHop = $this->getSourceHop($event);
		if (!isset($sourceHop)) {
			return [];
		}
		$relayedTo = array_merge(
			[$sourceHop],
			$this->msgHub->getReceiversFor($sourceHop)
		);
		$highnetReceivers = $this->msgHub->getReceiversFor("highnet({$channel})");
		return array_values(
			array_filter(
				$highnetReceivers,
				fn (string $receiver): bool =>
					count(
						array_filter(
							$relayedTo,
							fn (string $r1): bool => $this->routeDestsMatch($r1, $receiver),
						)
					) === 0
			)
		);
	}

	private function registerChannelHandlers(): void {
		$update = count($this->handlers);
		foreach ($this->channels as $channel) {
			if (isset($this->handlers[strtolower($channel)])) {
				continue;
			}
			$handler = new HighnetChannel(strtolower($channel));
			Registry::injectDependencies($handler);
			$this->msgHub
				->registerMessageEmitter($handler)
				->registerMessageReceiver($handler);
			$this->handlers[strtolower($channel)] = $handler;
			if ($update) {
				$this->logger->notice('New Highnet-channel {channel} registered.', [
					'channel' => $channel,
				]);
			}
		}
		if (!isset($this->receiverHandler)) {
			$handler = new HighnetReceiver();
			Registry::injectDependencies($handler);
			$this->msgHub->registerMessageReceiver($handler);
			$this->receiverHandler = $handler;
		}
		$lowerChannels = array_map('strtolower', $this->channels);
		$currentChannels = array_keys($this->handlers);
		foreach ($currentChannels as $channel) {
			if (!in_array($channel, $lowerChannels, true)) {
				unset($this->handlers[$channel]);
				$routes = $this->msgHub->getRoutes();
				foreach ($routes as $route) {
					if (
						$route->getSource() === "highnet({$channel})"
						|| $route->getDest() === "highnet({$channel})"
					) {
						$this->msgHub->deleteRouteID($route->getID());
						$this->db->table(Route::getTable())->delete($route->getID());
					}
				}
				$this->msgHub->unregisterMessageEmitter("highnet({$channel})");
				$this->msgHub->unregisterMessageReceiver("highnet({$channel})");
				$this->logger->notice('Highnet-channel {channel} removed.', [
					'channel' => $channel,
				]);
			}
		}
	}

	private function unregisterChannelHandlers(): void {
		foreach ($this->handlers as $channel => $handler) {
			$this->msgHub
				->unregisterMessageEmitter($handler->getChannelName())
				->unregisterMessageReceiver($handler->getChannelName());
		}
		if (isset($this->receiverHandler)) {
			$this->msgHub->unregisterMessageReceiver('highnet');
			$this->receiverHandler = null;
		}
	}

	private function highnetAddDimensionFilter(
		CmdContext $context,
		?PDuration $duration,
		int $dimension,
	): void {
		$entry = new FilterEntry(
			creator: $context->char->name,
			dimension: $dimension,
		);
		if (isset($duration)) {
			$secDuration = $duration->toSecs();
			if ($secDuration > 3_600 * 24) {
				$context->reply(B::formatError('You cannot issue a temporary block for over 24h.'));
				return;
			}
			$entry->expires = time() + $secDuration;
		}
		$this->db->insert($entry);
		$this->reloadFilters();
		$context->reply(B::formatSuccess('Filter {filter} added.', filter: $this->getFilterDescr($entry)));
	}

	private function isWantedMessage(Message $message): bool {
		return $this->filters->first(static function (FilterEntry $entry) use ($message): bool {
			return $entry->matches($message);
		}) === null;
	}

	private function highnetAddUserFilter(
		CmdContext $context,
		?PDuration $duration,
		string $where,
		PCharacter $name,
		int $dimension,
	): void {
		$entry = new FilterEntry(
			creator: $context->char->name,
			dimension: $dimension,
		);
		if (isset($duration)) {
			$secDuration = $duration->toSecs();
			if ($secDuration > 3_600 * 24) {
				$context->reply(B::formatError('You cannot issue a temporary block for over 24h.'));
				return;
			}
			$entry->expires = time() + $secDuration;
		}
		$uid = null;
		if ($dimension === $this->config->main->dimension) {
			$uid = $this->chatBot->getUid($name());
			if ($uid === null) {
				$context->reply(B::formatError('The character <kbd>{name}</kbd> does not exist.', name: $name()));
				return;
			}
		}
		if ($where === 'bot') {
			$entry->bot_name = $name();
			$entry->bot_uid = $uid;
		} else {
			$entry->sender_name = $name();
			$entry->sender_uid = $uid;
		}
		$this->db->insert($entry);
		$this->reloadFilters();
		$context->reply(B::formatSuccess('Filter {filter} added.', filter: $this->getFilterDescr($entry)));
	}

	private function highnetAddChannelFilter(
		CmdContext $context,
		?PDuration $duration,
		string $channel,
		?int $dimension,
	): void {
		$entry = new FilterEntry(
			creator: $context->char->name,
			dimension: $dimension,
		);
		if (isset($duration)) {
			$secDuration = $duration->toSecs();
			if ($secDuration > 3_600 * 24) {
				$context->reply(B::formatError('You cannot issue a temporary block for over 24h.'));
				return;
			}
			$entry->expires = time() + $secDuration;
		}
		if ($this->getPrettyChannelName($channel) === null) {
			$context->reply(B::formatError('The channel <kbd>{channel}</kbd> does not exist.', channel: $channel));
			return;
		}
		$entry->channel = strtolower($channel);
		$this->db->insert($entry);
		$this->reloadFilters();
		$context->reply(B::formatSuccess('Filter {filter} added.', filter: $this->getFilterDescr($entry)));
	}

	/** Check if 2 routing destinations are identical */
	private function routeDestsMatch(string $route1, string $route2): bool {
		if (!str_contains($route1, '(')) {
			$route1 .= '(*)';
		}
		if (!str_contains($route2, '(')) {
			$route2 .= '(*)';
		}
		return fnmatch($route1, $route2, \FNM_CASEFOLD)
			|| fnmatch($route2, $route1, \FNM_CASEFOLD);
	}
}
