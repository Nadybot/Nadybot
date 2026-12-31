<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE;

use function Safe\{json_decode, json_encode};
use Amp\Http\HttpStatus;

use Amp\Http\Server\{Request, Response};
use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\{DdBuilder, SectionBuilder};
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Http,
	ClassSpec,
	CmdContext,
	Collection,
	CommandManager,
	Config\BotConfig,
	DB,
	EventManager,
	EventType,
	Events\ConnectEvent,
	Exceptions\UserException,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	Modules\PROFILE\ProfileCommandReply,
	ParamClass\PUuid,
	Registry,
	Safe,
	Types\AccessLevel,
	Types\AccessLevelProvider,
	Types\ParamType,
	Util,
};
use Nadybot\Core\Attributes\Parameter\{NonNumberStr, NonNumberWord, Regexp, Remove, Str, WordStr};
use Nadybot\Core\DBSchema\RouteModifier;
use Nadybot\Core\Markup\Widgets\Warning;
use Nadybot\Core\ParamClass\PCommandLine;
use Nadybot\Core\Routing\{BbmlFilters, Character, Source};
use Nadybot\Modules\{
	RELAY_MODULE\RelayProtocol\RelayProtocolInterface,
	RELAY_MODULE\Transport\TransportInterface,
	WEBSERVER_MODULE\ApiResponse,
	WEBSERVER_MODULE\StatsController,
};
use Nadybot\Modules\WEBSERVER_MODULE\WebserverController;
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\{Uuid, UuidInterface};
use ReflectionClass;

use ReflectionMethod;
use Safe\Exceptions\JsonException;

use Throwable;

/**
 * @author Tyrence
 * @author Nadyita
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'relay',
		accessLevel: AccessLevel::Mod,
		description: 'Setup and modify relays between bots',
	),
	NCA\DefineCommand(
		command: 'sync',
		accessLevel: AccessLevel::Member,
		description: 'Force syncing of next command if relay sync exists',
	),
]
class RelayController extends ModuleInstance implements AccessLevelProvider {
	private const string NONE = 'none';

	/** @var array<string,Relay> */
	public array $relays = [];

	/** Abbreviation to use for org name */
	#[NCA\Setting\Text(options: ['none'])]
	public string $relayGuildAbbreviation = self::NONE;

	/** How many messages to queue when relay is offline */
	#[NCA\Setting\Number(options: ['10', '20', '50'])]
	public int $relayQueueSize = 10;

	/** @var array<string,ClassSpec> */
	protected array $relayProtocols = [];

	/** @var array<string,ClassSpec> */
	protected array $transports = [];

	/** @var array<string,ClassSpec> */
	protected array $stackElements = [];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private QuickRelayController $quickRelayController;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private StatsController $statsController;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	/** Load relays from database */
	#[NCA\HandlesEvent]
	public function loadRelays(ConnectEvent $event): void {
		$relays = $this->getRelays();
		foreach ($relays as $relayConf) {
			try {
				$relay = $this->createRelayFromDB($relayConf);
				$this->addRelay($relay);
				$relay->init(function () use ($relay): void {
					$this->logger->notice('Relay {relay_name} initialized', [
						'relay_name' => $relay->getName(),
					]);
				});
			} catch (Exception $e) {
				$this->logger->error('{error}', [
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
			}
		}
	}

	#[NCA\Setup]
	public function setup(): void {
		$this->loadStackComponents();
		$relayStats = new OnlineRelayStats();
		Registry::injectDependencies($relayStats);
		$this->statsController->registerProvider($relayStats, 'online');
	}

	#[NCA\SettingChangeHandler('relay_queue_size')]
	public function adaptQueueSize(string $setting, string $old, string $new): void {
		if ($new < 0) {
			throw new Exception('The queue length cannot be negative.');
		}
		foreach ($this->relays as $relay) {
			$relay->setMessageQueueSize((int)$new);
		}
	}

	public function getSingleAccessLevel(string $sender): ?AccessLevel {
		foreach ($this->relays as $relayName => $relay) {
			if ($relay->treatOnlineAsGuest === false) {
				continue;
			}
			foreach ($relay->getOnlineList() as $where => $onlineStats) {
				foreach ($onlineStats as $charName => $player) {
					if (
						$sender === $charName
						|| $player->dimension === $this->config->main->dimension
						|| $player->online === true
					) {
						return AccessLevel::Guest;
					}
				}
			}
		}
		return null;
	}

	public function loadStackComponents(): void {
		/** @var array<string,array{class-string,class-string,\Closure}> */
		$types = [
			'RelayProtocol' => [
				NCA\RelayProtocol::class,
				RelayProtocolInterface::class,
				$this->registerRelayProtocol(...),
			],
			'Layer' => [
				NCA\RelayStackMember::class,
				RelayLayerInterface::class,
				$this->registerStackElement(...),
			],
			'Transport' => [
				NCA\RelayTransport::class,
				TransportInterface::class,
				$this->registerTransport(...),
			],
		];
		foreach ($types as $dir => $data) {
			foreach (get_declared_classes() as $class) {
				if (!is_a($class, $data[1], true)) {
					continue;
				}
				$spec = Util::getClassSpecFromClass($class, $data[0]);
				if (isset($spec)) {
					$data[2]($spec);
				}
			}
		}
	}

	public function registerRelayProtocol(ClassSpec $proto): bool {
		$this->relayProtocols[strtolower($proto->name)] = $proto;
		return true;
	}

	public function registerTransport(ClassSpec $proto): bool {
		$this->transports[strtolower($proto->name)] = $proto;
		return true;
	}

	public function registerStackElement(ClassSpec $proto): bool {
		$this->stackElements[strtolower($proto->name)] = $proto;
		return true;
	}

	public function getGuildAbbreviation(): string {
		$abbr = $this->relayGuildAbbreviation;
		if ($abbr !== self::NONE) {
			return $abbr;
		}
		return $this->config->general->orgName;
	}

	public function getTransportSpec(string $name): ?ClassSpec {
		$spec = $this->transports[strtolower($name)] ?? null;
		if (isset($spec)) {
			$spec = clone $spec;
		}
		return $spec;
	}

	public function getStackElementSpec(string $name): ?ClassSpec {
		$spec = $this->stackElements[strtolower($name)] ?? null;
		if (isset($spec)) {
			$spec = clone $spec;
		}
		return $spec;
	}

	/** Get a list of all available relay protocols */
	#[NCA\HandlesCommand('relay')]
	public function relayListProtocolsCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Regexp('protocols?', example: 'protocols')] string $subAction
	): void {
		$context->reply(RelayRenderer::components($this->relayProtocols, 'relay protocol', 'protocol')->asDocument());
	}

	/** Get detailed information about a specific relay protocol */
	#[NCA\HandlesCommand('relay')]
	public function relayListProtocolDetailCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Str('protocol')] string $subAction,
		string $protocol
	): void {
		$context->reply($this->renderComponent($this->relayProtocols, $protocol, 'relay protocol'));
	}

	/** Get a list of all available relay transports */
	#[NCA\HandlesCommand('relay')]
	public function relayListTransportsCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Regexp('transports?', example: 'transports')] string $subAction
	): void {
		$context->reply(RelayRenderer::components($this->transports, 'relay transport', 'transport')->asDocument());
	}

	/** Get detailed information about a specific relay transport */
	#[NCA\HandlesCommand('relay')]
	public function relayListTransportDetailCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Str('transport')] string $subAction,
		string $transport
	): void {
		$context->reply($this->renderComponent($this->transports, $transport, 'relay transport'));
	}

	/** Get a list of all available relay layers */
	#[NCA\HandlesCommand('relay')]
	public function relayListStacksCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Regexp('layers?', example: 'layers')] string $subAction
	): void {
		$context->reply(RelayRenderer::components($this->stackElements, 'relay layer', 'layer')->asDocument());
	}

	/** Get detailed information about a specific relay layer */
	#[NCA\HandlesCommand('relay')]
	public function relayListStackDetailCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Str('layer')] string $subAction,
		string $layer
	): void {
		$context->reply($this->renderComponent($this->stackElements, $layer, 'relay layer'));
	}

	/**
	 * Add a new relay, specifying in the order of transport, layers and protocol.
	 *
	 * A relay consists of (at the very least) a transport and a protocol.
	 * Use <cmd>quickrelay</cmd> to see examples of how to create a relay,
	 * or jump directly to the wiki.
	 */
	#[NCA\HandlesCommand('relay')]
	#[NCA\Help\Example(
		command: 'relay add test private-channel(channel="Privchannel") grcv2()'
	)]
	public function relayAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		#[WordStr] string $name,
		string $spec
	): void {
		if (strlen($name) > 100) {
			$context->reply(B::formatError('The name of the relay must be 100 characters max.'));
			return;
		}
		$relayConf = new RelayConfig(name: $name);
		$parser = new RelayLayerExpressionParser();
		$relayConf->layers = $parser->parse($relayConf, $spec);
		// Creating the relay takes the transport and the protocol out of the layers
		$sharesOnline = count(array_filter(
			$relayConf->layers,
			static fn (RelayLayer $layer): bool => in_array($layer->layer, ['tyrbot', 'nadynative'], true)
		)) > 0;
		try {
			$relay = $this->createRelay($relayConf);
		} catch (UserException $e) {
			throw $e;
		} catch (Exception $e) {
			$context->reply(B::formatError('{error}', error: $e->getMessage()));
			return;
		}
		$setupRouting = null;

		/**
		 * @mago-ignore analysis:redundant-logical-operation
		 *
		 * @phpstan-ignore-next-line
		 */
		if (!$this->messageHub->hasRouteFor($relay->getChannelName()) && !($context instanceof ProfileCommandReply)) {
			$window = B::window('setup your routing')->add($this->quickRelayController->getRouteInformation(
				$name,
				$sharesOnline,
			));
			$setupRouting = B::text(' Make sure to ', $window->link(), ', otherwise no messages will be exchanged.');
		}
		$configureEvents = null;
		if ($relay->protocolSupportsFeature(RelayProtocolInterface::F_EVENT_SYNC)) {
			$configureEvents = B::text(
				' This protocol supports relaying certain events. Use ',
				B::strong(B::symbol(), "relay config {$relayConf->name}"),
				' to configure which ones.',
			);
		}
		$context->reply(B::formatSuccess(
			'Relay <strong>{name}</strong> added.{setupRouting}{configureEvents}',
			name: $name,
			setupRouting: $setupRouting,
			configureEvents: $configureEvents,
		));
	}

	public function createRelay(RelayConfig $relayConf): Relay {
		if ($this->getRelayByName($relayConf->name)) {
			throw new UserException(B::format('The relay <strong>{name}</strong> already exists.', name: $relayConf->name));
		}
		$transactionActive = false;
		try {
			$this->db->beginTransaction();
		} catch (Exception $e) {
			$transactionActive = true;
		}
		try {
			$this->db->insert($relayConf);
			foreach ($relayConf->layers as $layer) {
				$this->db->insert($layer);
				foreach ($layer->arguments as $argument) {
					$this->db->insert($argument);
				}
			}
			foreach ($relayConf->events as $event) {
				$this->db->insert($event);
			}
		} catch (Throwable $e) {
			if ($transactionActive) {
				throw $e;
			}
			$this->db->rollback();
			throw new Exception('Error saving the relay: ' . $e->getMessage(), 0, $e);
		}
		try {
			$relay = $this->createRelayFromDB($relayConf);
		} catch (Exception $e) {
			if (!$transactionActive) {
				$this->db->rollback();
			}
			throw $e;
		}
		if (!$this->addRelay($relay)) {
			if (!$transactionActive) {
				$this->db->rollback();
			}
			throw new Exception('A relay with that name is already registered');
		}
		if (!$transactionActive) {
			$this->db->commit();
		}
		$relay->init(function () use ($relay): void {
			$this->logger->notice('Relay {relay_name} initialized', [
				'relay_name' => $relay->getName(),
			]);
		});
		return $relay;
	}

	public function deleteRelay(RelayConfig $relay): bool {
		/** @var list<UuidInterface> List of modifier-ids for the route */
		$layers = array_column($relay->layers, 'id');
		$transactionActive = false;
		try {
			$this->db->beginTransaction();
		} catch (Exception $e) {
			$transactionActive = true;
		}
		try {
			if (count($layers)) {
				$this->db->table(RelayLayerArgument::getTable())
					->whereIn('layer_id', $layers)
					->delete();
				$this->db->table(RelayLayer::getTable())
					->where('relay_id', $relay->id)
					->delete();
			}
			$this->db->table(RelayEvent::getTable())
				->where('relay_id', $relay->id)
				->delete();
			$this->db->table(RelayConfig::getTable())
				->delete($relay->id);
		} catch (Throwable $e) {
			if (!$transactionActive) {
				$this->db->rollback();
			}
			throw $e;
		}
		if (!$transactionActive) {
			$this->db->commit();
		}
		$liveRelay = $this->relays[$relay->name] ?? null;
		unset($this->relays[$relay->name]);
		if (!isset($liveRelay)) {
			return false;
		}
		$liveRelay->deinit(function (Relay $relay): void {
			$this->logger->notice('Relay {relay_name} destroyed', [
				'relay_name' => $relay->getName(),
			]);
			unset($relay);
		});
		return true;
	}

	/** Delete all relays and return how many were deleted */
	public function deleteAllRelays(): int {
		$relays = $this->getRelays();
		foreach ($relays as $relay) {
			$this->deleteRelay($relay);
		}
		$this->db->table(RelayLayerArgument::getTable())->truncate();
		$this->db->table(RelayLayer::getTable())->truncate();
		$this->db->table(RelayEvent::getTable())->truncate();
		$this->db->table(RelayConfig::getTable())->truncate();
		return count($relays);
	}

	/**
	 * Get a list of commands to create all current relays
	 *
	 * @return list<string>
	 */
	public function getRelayDump(): array {
		$relays = $this->getRelays();
		return array_map(static function (RelayConfig $relay): string {
			$msg = "!relay add {$relay->name}";
			foreach ($relay->layers as $layer) {
				$msg .= ' ' . $layer->toString();
			}
			if (count($relay->events) > 0) {
				$events = [];
				foreach ($relay->events as $event) {
					$events []= $event->toString();
				}
				$msg .= "\n!relay config {$relay->name} eventset ".
					implode(' ', $events);
			}
			return $msg;
		}, $relays);
	}

	/**
	 * Get the command that will create the relay
	 *
	 * You can use this to create the relay on another bot, or save it as backup
	 */
	#[NCA\HandlesCommand('relay')]
	public function relayDescribeIdCommand(
		CmdContext $context,
		#[Str('describe')] string $action,
		string $id
	): void {
		if (Uuid::isValid($id)) {
			$this->relayDescribeCommand($context, $id, null);
		} else {
			$this->relayDescribeCommand($context, null, $id);
		}
	}

	/**
	 * Get the command that will create the relay
	 *
	 * You can use this to create the relay on another bot, or save it as backup
	 */
	#[NCA\HandlesCommand('relay')]
	public function relayDescribeNameCommand(
		CmdContext $context,
		#[Str('describe')] string $action,
		#[NonNumberStr] string $name
	): void {
		$this->relayDescribeCommand($context, null, $name);
	}

	public function relayDescribeCommand(CmdContext $context, null|\Stringable|string $id, ?string $name): void {
		if (!$context->isDM()) {
			$context->reply(B::formatError(
				'Because the relay stack might contain passwords, '.
				'this command works only in tells.'
			));
			return;
		}
		$relay = isset($id)
			? $this->getRelay($id)
			: $this->getRelayByName($name??'');

		/** @var ?RelayConfig $relay */
		if (!isset($relay)) {
			$context->reply(B::formatError('Relay <kbd>{name}</kbd> not found.', name: (string)($id ?? $name ?? 'unknown')));
			return;
		}
		$context->reply(B::p(
			B::symbol(),
			implode(' ', [
				"relay add {$relay->name}",
				...array_map(static fn (RelayLayer $layer): string => $layer->toString(), $relay->layers),
			]),
		));
	}

	/** Get a list of all relays and their current status */
	#[NCA\HandlesCommand('relay')]
	public function relayListCommand(
		CmdContext $context,
		#[Str('list')] ?string $action
	): void {
		$relays = $this->getRelays();
		if (!count($relays)) {
			$context->reply('There are no relays defined.');
			return;
		}
		$window = B::window('Relays (' . count($relays) . ')');
		foreach ($relays as $relay) {
			$window->add($this->renderRelay($relay));
		}
		$window->add(B::footer(
			'For more information about how to color the individual tags and texts, see the ',
			B::url('https://github.com/Nadybot/Nadybot/wiki/Routing#colors', 'Nadybot WIKI'),
			'.',
		));
		$context->reply($window->asDocument());
	}

	/** Delete a relay */
	#[NCA\HandlesCommand('relay')]
	public function relayRemIdCommand(
		CmdContext $context,
		#[Remove] string $action,
		string $id
	): void {
		if (Uuid::isValid($id)) {
			$this->relayRemCommand($context, $id, null);
		} else {
			$this->relayRemCommand($context, null, $id);
		}
	}

	/** Delete a relay */
	#[NCA\HandlesCommand('relay')]
	public function relayRemNameCommand(
		CmdContext $context,
		#[Remove] string $action,
		#[NonNumberStr] string $name
	): void {
		$this->relayRemCommand($context, null, $name);
	}

	public function relayRemCommand(CmdContext $context, null|\Stringable|string $id, ?string $name): void {
		$relay = isset($id)
			? $this->getRelay($id)
			: $this->getRelayByName($name??'');
		if (!isset($relay)) {
			$context->reply(B::formatError('Relay <kbd>{name}</kbd> not found.', name: (string)($id ?? $name ?? 'unknown')));
			return;
		}
		try {
			$this->deleteRelay($relay);
		} catch (Exception $e) {
			$context->reply(B::formatError('{error}', error: $e->getMessage()));
			return;
		}
		$context->reply(B::formatSuccess(
			'Relay #{id} (<strong>{name}</strong>) deleted.',
			id: $relay->id->toString(),
			name: $relay->name,
		));
	}

	/** Delete all relays */
	#[NCA\HandlesCommand('relay')]
	public function relayRemAllCommand(CmdContext $context, #[Str('remall', 'delall')] string $action): void {
		$numDeleted = $this->deleteAllRelays();
		$context->reply(B::formatSuccess('{relays} deleted.', relays: B::text(B::strong($numDeleted), ($numDeleted === 1) ? ' relay' : ' relays')));
	}

	/** Set if players from other relay-bots are treated as guests by this bot */
	#[NCA\HandlesCommand('relay')]
	public function relayGuestmodeCommand(CmdContext $context, #[Str('guestmode')] string $action, PUuid $id, bool $on): void {
		$id = $id();
		$relay = $this->getRelay($id);
		if (!isset($relay)) {
			$context->reply(B::formatError('Relay <kbd>{name}</kbd> not found.', name: $id));
			return;
		}
		$oRelay = $this->relays[$relay->name]??null;
		if (!isset($oRelay) || !$oRelay->protocolSupportsFeature(RelayProtocolInterface::F_ONLINE_SYNC)) {
			$context->reply(B::formatError('This relay does not support sharing online lists.'));
			return;
		}
		$oRelay->treatOnlineAsGuest = $on;
		$this->saveRelayProperties($relay);
		$context->reply(B::formatSuccess(
			'Treating online players from relay <strong>{name}</strong> as guests is now {status}.',
			name: $oRelay->getName(),
			status: $on ? B::on('on') : B::off('off'),
		));
	}

	/** Configure a relay. Only supported for nadynative */
	#[NCA\HandlesCommand('relay')]
	public function relayConfigNameCommand(
		CmdContext $context,
		#[Str('config')] string $action,
		#[NonNumberWord] string $name
	): void {
		$this->relayConfigCommand($context, null, $name);
	}

	/** Configure a relay. Only supported for nadynative */
	#[NCA\HandlesCommand('relay')]
	public function relayConfigIdCommand(CmdContext $context, #[Str('config')] string $action, #[WordStr] string $id): void {
		if (Uuid::isValid($id)) {
			$this->relayConfigCommand($context, $id, null);
		} else {
			$this->relayConfigCommand($context, null, $id);
		}
	}

	public function relayConfigCommand(CmdContext $context, null|\Stringable|string $id, ?string $name): void {
		$relay = isset($id)
			? $this->getRelay($id)
			: $this->getRelayByName($name??'');
		if (!isset($relay)) {
			$context->reply(B::formatError('Relay <kbd>{name}</kbd> not found.', name: (string)($id ?? $name ?? 'unknown')));
			return;
		}
		$oRelay = $this->relays[$relay->name]??null;
		if (!isset($oRelay) || !$oRelay->protocolSupportsFeature(RelayProtocolInterface::F_EVENT_SYNC)) {
			$context->reply(B::formatError('This relay has nothing to configure.'));
			return;
		}
		$context->reply(RelayRenderer::eventConfig($relay, $this->getRegisteredSyncEvents())->asDocument());
	}

	/** Allow or forbid incoming or outgoing a syncable event for a relay */
	#[NCA\HandlesCommand('relay')]
	public function relayConfigEventmodCommand(
		CmdContext $context,
		#[Str('config')] string $action,
		#[WordStr] string $name,
		#[Str('eventmod')] string $subAction,
		#[WordStr] string $event,
		bool $enable,
		EventDirection $direction
	): void {
		$relay = $this->getRelayByName($name);
		if (!isset($relay)) {
			$context->reply(B::formatError('Relay <kbd>{name}</kbd> not found.', name: $name));
			return;
		}
		$oRelay = $this->relays[$relay->name]??null;
		if (!isset($oRelay) || !$oRelay->protocolSupportsFeature(RelayProtocolInterface::F_EVENT_SYNC)) {
			$context->reply(B::formatError(
				'The relay <strong>{name}</strong> uses a protocol which does not support syncing events.',
				name: $relay->name,
			));
			return;
		}
		$status = $enable ? B::on('enabled') : B::off('disabled');
		if ($this->changeRelayEventStatus($relay, $event, $direction, $enable)) {
			$context->reply(B::formatSuccess(
				'Successfully {status} {direction} events of type '.
				'<strong>{event}</strong> for relay <strong>{relay}</strong>.',
				status: $status,
				direction: $direction->value,
				event: $event,
				relay: $relay->name,
			));
			return;
		}
		$context->reply(B::format(
			'{direction} events of type <strong>{event}</strong> '.
			'were already {status} for relay <strong>{relay}</strong>.',
			direction: $direction->name,
			event: $event,
			status: $status,
			relay: $relay->name,
		));
	}

	/** Batch allow or forbid incoming or outgoing syncable events for a relay */
	#[NCA\HandlesCommand('relay')]
	public function relayConfigEventsetCommand(
		CmdContext $context,
		#[Str('config')] string $action,
		#[WordStr] string $name,
		#[Str('eventset')] string $subAction,
		#[Regexp("[a-z()_-]+\s+(?:IO|O|I)", example: '<param>event I|O|IO</param>')] ?string ...$events
	): void {
		$relay = $this->getRelayByName($name);
		if (!isset($relay)) {
			$context->reply(B::formatError('Relay <kbd>{name}</kbd> not found.', name: $name));
			return;
		}
		$oRelay = $this->relays[$relay->name]??null;
		if (!isset($oRelay) || !$oRelay->protocolSupportsFeature(RelayProtocolInterface::F_EVENT_SYNC)) {
			$context->reply(B::formatError(
				'The relay <strong>{name}</strong> uses a protocol which does not support syncing events.',
				name: $relay->name,
			));
			return;
		}
		$eventConfigs = [];
		foreach ($events as $eventConfig) {
			[$eventName, $dir] = Safe::pregSplit("/\s+/", $eventConfig??'');
			$eventConfigs[$eventName] = $dir;
		}
		$this->db->table(RelayEvent::getTable())
			->where('relay_id', $relay->id)
			->delete();
		$relay->events = [];
		foreach ($eventConfigs as $eventName => $dir) {
			$event = new RelayEvent(
				relay_id: $relay->id,
				event: (string)$eventName, // @phpstan-ignore-line
				incoming: stripos($dir, 'I') !== false,
				outgoing: stripos($dir, 'O') !== false,
			);
			$this->db->insert($event);
			$relay->addEvent($event);
		}
		$this->relays[$relay->name]->setEvents($relay->events);
		$context->reply(B::formatSuccess('Relay events set for <strong>{name}</strong>.', name: $relay->name));
	}

	/**
	 * Force syncing a command via all supporting relays
	 *
	 * Note: This will only force the outgoing event to be sent, not that
	 * the other relays allow receiving this event.
	 */
	#[NCA\HandlesCommand('sync')]
	#[NCA\Untestable]
	public function syncCommand(CmdContext $context, PCommandLine $command): void {
		$context->message = $command();
		$context->forceSync = true;
		$this->commandManager->syncProcessCmd($context);
	}

	/**
	 * Read all defined relays from the database
	 *
	 * @return list<RelayConfig>
	 */
	public function getRelays(): array {
		/** @var Collection<string,Collection<int,RelayLayerArgument>> */
		$arguments = $this->db->table(RelayLayerArgument::getTable())
			->orderBy('id')
			->asObj(RelayLayerArgument::class)
			->groupByString('layer_id');

		/** @var Collection<string,Collection<int,RelayLayer>> */
		$layers = $this->db->table(RelayLayer::getTable())
			->orderBy('id')
			->asObj(RelayLayer::class)
			->each(static function (RelayLayer $layer) use ($arguments): void {
				/** @var Collection<int,RelayLayerArgument> */
				$empty = new Collection();
				$layer->arguments = $arguments->get($layer->id->toString(), $empty)->toList();
			})
			->groupByString('relay_id');

		/** @var Collection<string,Collection<int,RelayEvent>> */
		$events = $this->db->table(RelayEvent::getTable())
			->orderBy('id')
			->asObj(RelayEvent::class)
			->groupByString('relay_id');
		$relays = $this->db->table(RelayConfig::getTable())
			->orderBy('id')
			->asObj(RelayConfig::class)
			->each(static function (RelayConfig $relay) use ($layers, $events): void {
				/** @var Collection<int,RelayLayer> */
				$emptyLayers = new Collection();
				$relay->layers = $layers->get($relay->id->toString(), $emptyLayers)->toList();

				/** @var Collection<int,RelayEvent> */
				$emptyEvents = new Collection();
				$relay->events = $events->get($relay->id->toString(), $emptyEvents)->toList();
			})
			->toList();

		/** @var list<RelayConfig> */
		return $relays;
	}

	/** Read a relay by its ID */
	public function getRelay(\Stringable|string $id): ?RelayConfig {
		$relay = $this->db->table(RelayConfig::getTable())
			->where('id', (string)$id)
			->firstObj(RelayConfig::class);
		if (!isset($relay)) {
			return null;
		}
		$this->completeRelay($relay);
		return $relay;
	}

	/** Read a relay by its name */
	public function getRelayByName(string $name): ?RelayConfig {
		$relay = $this->db->table(RelayConfig::getTable())
			->where('name', $name)
			->firstObj(RelayConfig::class);
		if (!isset($relay)) {
			return null;
		}
		$this->completeRelay($relay);
		return $relay;
	}

	public function addRelay(Relay $relay): bool {
		if (isset($this->relays[$relay->getName()])) {
			return false;
		}
		$relay->setMessageQueueSize($this->relayQueueSize);
		$this->relays[$relay->getName()] = $relay;
		return true;
	}

	/**
	 * Get a fully configured relay layer or null if not possible
	 *
	 * @param string               $name   Name of the layer
	 * @param array<string,string> $params The parameters of the layer
	 */
	public function getRelayLayer(string $name, array $params, ClassSpec $spec): object {
		$name = strtolower($name);
		$arguments = [];
		$paramPos = 0;
		foreach ($spec->params as $parameter) {
			$value = $params[$parameter->name] ?? null;
			if (isset($value)) {
				switch ($parameter->type) {
					case ParamType::Bool:
						if (!in_array($value, ['true', 'false'], true)) {
							throw new UserException(B::format(
								"Argument <strong>{argument}</strong> to <strong>{layer}</strong> must be 'true' or 'false', <kbd>{value}</kbd> given.",
								argument: $parameter->name,
								layer: $name,
								value: $value,
							));
						}
						$arguments []= $value === 'true';
						unset($params[$parameter->name]);
						break;
					case ParamType::Int:
						if (!Safe::pregMatches("/^[+-]?\d+/", $value)) {
							throw new UserException(B::format(
								'Argument <strong>{argument}</strong> to <strong>{layer}</strong> must be a number, <kbd>{value}</kbd> given.',
								argument: $parameter->name,
								layer: $name,
								value: $value,
							));
						}
						$arguments []= (int)$value;
						unset($params[$parameter->name]);
						break;
					case ParamType::StringArray:
						$arguments []= (array)$value;
						unset($params[$parameter->name]);
						break;
					default:
						$arguments []= $value;
						unset($params[$parameter->name]);
				}
			} elseif ($parameter->required) {
				throw new UserException(B::format(
					'Missing required argument <strong>{argument}</strong> to <strong>{layer}</strong>.',
					argument: $parameter->name,
					layer: $name,
				));
			} else {
				$ref = new ReflectionMethod($spec->class, '__construct');
				$conParams = $ref->getParameters();
				if (!isset($conParams[$paramPos])) {
					continue;
				}
				if ($conParams[$paramPos]->isOptional()) {
					$arguments []= $conParams[$paramPos]->getDefaultValue();
				}
			}
			$paramPos++;
		}
		if (count($params) > 0) {
			throw new UserException(B::format(
				'Unknown {parameters} to <strong>{layer}</strong>.',
				parameters: B::text(
					(count($params) > 1) ? 'parameters ' : 'parameter ',
					B::join(array_map(B::kbd(...), array_keys($params)), last: ' and '),
				),
				layer: $name,
			));
		}
		$class = $spec->class;
		try {
			/**
			 * @psalm-suppress MixedMethodCall
			 *
			 * @mago-ignore analysis:unknown-class-instantiation
			 */
			$result = new $class(...$arguments);
			Registry::injectDependencies($result);
			return $result;
		} catch (Throwable $e) {
			$error = ($e instanceof UserException && $e->markup instanceof InlineContent)
				? $e->markup
				: $e->getMessage();
			throw new UserException(B::text("There was an error setting up the {$name} layer: ", $error), 0, $e);
		}
	}

	/** List all relay transports */
	#[
		Http\Api('/relay-component/transport'),
		Http\GET,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 200, class: 'ClassSpec[]', desc: 'The available relay transport layers')
	]
	public function apiGetTransportsEndpoint(Request $request): Response {
		return ApiResponse::create(array_values($this->transports));
	}

	/** List all relay layers */
	#[
		Http\Api('/relay-component/layer'),
		Http\GET,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 200, class: 'ClassSpec[]', desc: 'The available generic relay layers')
	]
	public function apiGetLayersEndpoint(Request $request): Response {
		return ApiResponse::create(array_values($this->stackElements));
	}

	/** List all relay protocols */
	#[
		Http\Api('/relay-component/protocol'),
		Http\GET,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 200, class: 'ClassSpec[]', desc: 'The available relay protocols')
	]
	public function apiGetProtocolsEndpoint(Request $request): Response {
		return ApiResponse::create(array_values($this->relayProtocols));
	}

	/** List all relays */
	#[
		Http\Api('/relay'),
		Http\GET,
		Http\AccessLevelFrom('relay'),
		Http\ApiResult(code: 200, class: 'RelayConfig[]', desc: 'The configured relays')
	]
	public function apiGetRelaysEndpoint(Request $request): Response {
		return ApiResponse::create($this->getRelays());
	}

	/**
	 * Get a single relay
	 *
	 * @param string $relay The name of the relay
	 */
	#[
		Http\Api('/relay/%s'),
		Http\GET,
		Http\AccessLevelFrom('relay'),
		Http\ApiResult(code: 200, class: 'RelayConfig', desc: 'The configured relay'),
		Http\ApiResult(code: 404, desc: 'Relay not found')
	]
	public function apiGetRelayByNameEndpoint(Request $request, string $relay): Response {
		$relay = $this->getRelayByName($relay);
		if (!isset($relay)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		return ApiResponse::create($relay);
	}

	/**
	 * Get a single relay's event config
	 *
	 * @param string $relay The name of the relay
	 */
	#[
		Http\Api('/relay/%s/events'),
		Http\GET,
		Http\AccessLevelFrom('relay'),
		Http\ApiResult(code: 200, class: 'RelayEvent[]', desc: 'The configured relay events'),
		Http\ApiResult(code: 404, desc: 'Relay not found')
	]
	public function apiGetRelayEventsByNameEndpoint(Request $request, string $relay): Response {
		$relay = $this->getRelayByName($relay);
		if (!isset($relay)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		return ApiResponse::create($relay->events);
	}

	/**
	 * Get a single relay's event config
	 *
	 * @param string $relay The name of the relay
	 */
	#[
		Http\Api('/relay/%s/events'),
		Http\PUT,
		Http\AccessLevelFrom('relay'),
		Http\RequestBody(class: 'RelayEvent[]', desc: 'The event configuration', required: true),
		Http\ApiResult(code: 204, desc: 'The event configuration was set'),
		Http\ApiResult(code: 404, desc: 'Relay not found')
	]
	public function apiPutRelayEventsByNameEndpoint(Request $request, string $relay): Response {
		$relay = $this->getRelayByName($relay);
		if (!isset($relay)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		$oRelay = $this->relays[$relay->name]??null;
		if (!isset($oRelay) || !$oRelay->protocolSupportsFeature(RelayProtocolInterface::F_EVENT_SYNC)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		$body = $request->getAttribute(WebserverController::BODY);
		if (!is_array($body)) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}
		foreach ($body as &$item) {
			if (is_array($item)) {
				$item['relay_id'] ??= $relay->id;
			}
		}

		try {
			/**
			 * @psalm-suppress PossiblyInvalidArgument
			 *
			 * @mago-ignore analysis:less-specific-nested-argument-type
			 */
			$events = Hydrator::hydrateObjects(RelayEvent::class, $body)->toArray();
		} catch (Throwable $e) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}

		$this->db->awaitBeginTransaction();
		$oldEvents = $relay->events;
		try {
			$this->db->table(RelayEvent::getTable())
				->where('relay_id', $relay->id)
				->delete();
			$relay->events = [];

			foreach ($events as $event) {
				$this->db->insert($event);
				$relay->addEvent($event);
			}
			$this->relays[$relay->name]->setEvents($relay->events);
		} catch (Throwable $e) {
			$this->db->rollback();
			$relay->events = $oldEvents;
			return new Response(status: HttpStatus::INTERNAL_SERVER_ERROR);
		}
		$this->db->commit();
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/**
	 * Get a single relay's event config
	 *
	 * @param string $relay The name of the relay
	 */
	#[
		Http\Api('/relay/%s/events'),
		Http\PATCH,
		Http\AccessLevelFrom('relay'),
		Http\RequestBody(class: 'RelayEvent', desc: 'The changed event configuration for one event', required: true),
		Http\ApiResult(code: 204, desc: 'The event configuration was set'),
		Http\ApiResult(code: 404, desc: 'Relay not found')
	]
	public function apiPatchRelayEventsByNameEndpoint(Request $request, string $relay): Response {
		$relay = $this->getRelayByName($relay);
		if (!isset($relay)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		$oRelay = $this->relays[$relay->name]??null;
		if (!isset($oRelay) || !$oRelay->protocolSupportsFeature(RelayProtocolInterface::F_EVENT_SYNC)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		$body = $request->getAttribute(WebserverController::BODY);
		try {
			Type\dict(Type\string(), Type\mixed())->assert($body);
		} catch (\Exception) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}

		try {
			/** @var array<string,mixed> */
			$oldData = Hydrator::serialize($relay);
			$update = Util::mergeArraysRecursive($oldData, $body);
			$event = Hydrator::hydrate(RelayEvent::class, $update);
		} catch (Throwable $e) {
			return new Response(
				status: HttpStatus::UNPROCESSABLE_ENTITY,
				body: $e->getMessage()
			);
		}
		if (isset($event->incoming)) {
			$this->changeRelayEventStatus($relay, $event->event, EventDirection::Incoming, $event->incoming);
		}
		if (isset($event->outgoing)) {
			$this->changeRelayEventStatus($relay, $event->event, EventDirection::Outgoing, $event->outgoing);
		}
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/**
	 * Delete a relay
	 *
	 * @param string $relay The name of the relay
	 */
	#[
		Http\Api('/relay/%s'),
		Http\DELETE,
		Http\AccessLevelFrom('relay'),
		Http\ApiResult(code: 204, desc: 'The relay was deleted'),
		Http\ApiResult(code: 404, desc: 'Relay not found')
	]
	public function apiDelRelayByNameEndpoint(Request $request, string $relay): Response {
		$relay = $this->getRelayByName($relay);
		if (!isset($relay)) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		try {
			$this->deleteRelay($relay);
		} catch (Exception $e) {
			return new Response(
				status: HttpStatus::INTERNAL_SERVER_ERROR,
				body: $e->getMessage()
			);
		}
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/**
	 * Get a relay's status
	 *
	 * @param string $relay The name of the relay
	 */
	#[
		Http\Api('/relay/%s/status'),
		Http\GET,
		Http\AccessLevelFrom('relay'),
		Http\ApiResult(code: 200, class: 'RelayStatus', desc: 'The status message of the relay'),
		Http\ApiResult(code: 404, desc: 'Relay not found')
	]
	public function apiGetRelayStatusByNameEndpoint(Request $request, string $relay): Response {
		if (!isset($this->relays[$relay])) {
			return new Response(status: HttpStatus::NOT_FOUND);
		}
		return ApiResponse::create($this->relays[$relay]->getStatus());
	}

	/** Create a new relay */
	#[
		Http\Api('/relay'),
		Http\POST,
		Http\AccessLevelFrom('relay'),
		Http\ApiResult(code: 204, desc: 'Relay created successfully')
	]
	public function apiCreateRelay(Request $request): Response {
		$body = $request->getAttribute(WebserverController::BODY);
		try {
			Type\dict(Type\string(), Type\mixed())->assert($body);
			$relay = Hydrator::hydrate(RelayConfig::class, $body);
		} catch (Throwable) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}

		try {
			$this->createRelay($relay);
		} catch (Exception $e) {
			return new Response(
				status: HttpStatus::INTERNAL_SERVER_ERROR,
				body: $e->getMessage()
			);
		}
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/** List all relay layers */
	#[
		Http\Api('/relay-component/event'),
		Http\GET,
		Http\AccessLevel(AccessLevel::All),
		Http\ApiResult(code: 200, class: 'EventType[]', desc: 'The available non-routable relay events')
	]
	public function apiGetEventsEndpoint(Request $request): Response {
		return ApiResponse::create($this->getRegisteredSyncEvents());
	}

	/**
	 * @param array<string,ClassSpec> $specs
	 * @param string                  $name  What it is, e.g. "relay protocol"
	 *
	 * @throws UserException if there is none called $key
	 */
	protected function renderComponent(array $specs, string $key, string $name): Content {
		$spec = $specs[$key] ?? null;
		if (!isset($spec)) {
			throw new UserException(B::format('No {type} <kbd>{name}</kbd> found.', type: $name, name: $key));
		}
		return RelayRenderer::component($spec)->asDocument();
	}

	protected function saveRelayProperties(RelayConfig $relay): bool {
		$oRelay = $this->relays[$relay->name] ?? null;
		if (!isset($oRelay)) {
			return false;
		}
		$refClass = new ReflectionClass($oRelay);
		foreach ($refClass->getProperties() as $refProp) {
			foreach ($refProp->getAttributes(RelayProp::class) as $refAttr) {
				$attr = $refAttr->newInstance();
				try {
					$value = json_encode($refProp->getValue($oRelay));
				} catch (JsonException $e) {
					return false;
				}
				$this->changeRelayProperty($relay, $attr->name, $value);
			}
		}
		return true;
	}

	protected function changeRelayEventStatus(RelayConfig $relay, string $eventName, EventDirection $direction, bool $enable): bool {
		$oldEvent = $event = $relay->getEvent($eventName);
		if (!isset($event)) {
			if ($enable === false) {
				return false;
			}
			$event = new RelayEvent(event: $eventName, relay_id: $relay->id);
		}
		if ($event->getEnabled($direction) === $enable) {
			return false;
		}
		$event->setEnabled($direction, $enable);
		if (isset($oldEvent)) {
			if ($event->incoming === false && $event->outgoing === false) {
				$this->db->table(RelayEvent::getTable())->delete($event->id);
				$relay->deleteEvent($eventName);
			} else {
				$this->db->update($event);
			}
		} else {
			$this->db->insert($event);
			$relay->addEvent($event);
		}
		$this->relays[$relay->name]->setEvents($relay->events);
		return true;
	}

	/**
	 * Get a list of all registered sync events as array with names
	 *
	 * @return list<EventType>
	 */
	protected function getRegisteredSyncEvents(): array {
		return array_values(
			array_filter(
				$this->eventManager->getEventTypes(),
				static function (EventType $event): bool {
					return fnmatch('sync(*)', $event->name, \FNM_CASEFOLD);
				}
			)
		);
	}

	/** Add layers and args to a relay from the DB */
	protected function completeRelay(RelayConfig $relay): void {
		$relay->layers = $this->db->table(RelayLayer::getTable())
			->where('relay_id', $relay->id)
			->orderBy('id')
			->asObjArr(RelayLayer::class);
		foreach ($relay->layers as $layer) {
			$layer->arguments = $this->db->table(RelayLayerArgument::getTable())
				->where('layer_id', $layer->id)
				->orderBy('id')
				->asObjArr(RelayLayerArgument::class);
		}
		$relay->events = $this->db->table(RelayEvent::getTable())
			->where('relay_id', $relay->id)
			->orderBy('id')
			->asObjArr(RelayEvent::class);
	}

	protected function createRelayFromDB(RelayConfig $conf): Relay {
		if (count($conf->layers) < 2) {
			throw new Exception(
				'Every relay must have at least 1 transport and 1 protocol.'
			);
		}
		// The order is assumed to be transport --- protocol
		// If it's the other way around, let's reverse it
		if (
			!isset($this->transports[$conf->layers[0]->layer])
			&& isset($this->relayProtocols[$conf->layers[0]->layer])
		) {
			$conf->layers = array_reverse($conf->layers);
		}

		/** @var list<RelayLayerInterface> $stack */
		$stack = [];
		$transport = array_shift($conf->layers);
		// @mago-ignore analysis:possibly-null-argument,possibly-null-property-access
		$spec = $this->transports[strtolower($transport->layer)] ?? null;
		if (!isset($spec)) {
			throw new UserException(B::format(
				'<kbd>{name}</kbd> is not a known transport for relaying. Perhaps the order was wrong?',
				name: $transport->layer,
			));
		}

		/** @var TransportInterface */
		$transportLayer = $this->getRelayLayer(
			// @mago-ignore analysis:possibly-null-argument
			$transport->layer,
			// @mago-ignore analysis:possible-method-access-on-null
			$transport->getKVArguments(),
			$spec
		);

		for ($i = 0; $i < count($conf->layers)-1; $i++) {
			$layerName = strtolower($conf->layers[$i]->layer);
			$spec = $this->stackElements[$layerName] ?? null;
			if (!isset($spec)) {
				throw new UserException(B::format(
					'<kbd>{name}</kbd> is not a known layer for relaying. Perhaps the order was wrong?',
					name: $layerName,
				));
			}
			$rLayer = $this->getRelayLayer(
				$layerName,
				$conf->layers[$i]->getKVArguments(),
				$spec
			);
			if ($rLayer instanceof RelayLayerInterface) {
				$stack []= $rLayer;
			}
		}

		$proto = array_pop($conf->layers);
		assert(isset($proto));
		$spec = $this->relayProtocols[strtolower($proto->layer)] ?? null;
		if (!isset($spec)) {
			throw new UserException(B::format(
				'<kbd>{name}</kbd> is not a known relay protocol. Perhaps the order was wrong?',
				name: $proto->layer,
			));
		}

		/** @var RelayProtocolInterface */
		$protocolLayer = $this->getRelayLayer(
			$proto->layer,
			$proto->getKVArguments(),
			$spec
		);

		$relayObj = new Relay(
			name: $conf->name,
			transport: $transportLayer,
			relayProtocol: $protocolLayer,
			stack: $stack,
			events: $conf->events,
		);
		return $this->loadRelayProperties($conf, $relayObj);
	}

	protected function loadRelayProperties(RelayConfig $config, Relay $relay): Relay {
		$relayProps = $this->db->table(RelayProperty::getTable())
			->where('relay_id', $config->id)
			->asObj(RelayProperty::class)
			->keyByString('property');

		$refClass = new ReflectionClass($relay);
		foreach ($refClass->getProperties() as $refProp) {
			foreach ($refProp->getAttributes(RelayProp::class) as $refAttr) {
				$attr = $refAttr->newInstance();

				$dbProp = $relayProps->get($attr->name, null);
				if (isset($dbProp)) {
					$this->logger->info('Setting {relay}.{property} to {value}', [
						'relay' => $relay->getName(),
						'property' => $refProp->getName(),
						'value' => $dbProp->value,
					]);
					try {
						if (isset($dbProp->value)) {
							$value = json_decode($dbProp->value);
							$refProp->setValue($relay, $value);
						}
					} catch (JsonException $e) {
						$this->logger->error('Error setting {relay}.{property}: {error}', [
							'relay' => $relay->getName(),
							'property' => $refProp->getName(),
							'error' => $e->getMessage(),
							'exception' => $e,
						]);
					}
				}
			}
		}
		return $relay;
	}

	private function changeRelayProperty(RelayConfig $relay, string $property, string $value): void {
		$this->db->upsert(new RelayProperty(
			relay_id: $relay->id,
			property: $property,
			value: $value,
		));
	}

	/** A single relay with its layers, status and colors */
	private function renderRelay(RelayConfig $relay): SectionBuilder {
		$section = B::section($relay->name);
		$numLayers = count($relay->layers);
		if ($numLayers === 0) {
			return $section->add(B::p('- empty -'));
		}
		$fields = B::dl();
		foreach ($relay->layers as $i => $layer) {
			[$label, $type, $specs] = match (true) {
				$i === 0 => ['Transport', 'transport', $this->transports],
				$i === $numLayers - 1 => ['Protocol', 'protocol', $this->relayProtocols],
				default => ['Layer', 'layer', $this->stackElements],
			};
			$spec = $specs[$layer->layer] ?? null;
			$fields->addField($label, isset($spec)
				? $layer->render($type, $spec->getSecrets())
				: B::text($layer->layer, '(', B::red('error'), ')'));
		}
		$live = $this->relays[$relay->name] ?? null;
		$fields->addField('Status', self::plainValue(
			isset($live) ? $live->getStatus()->styled() : B::red('error'),
			' [',
			B::cmd("relay rem {$relay->id}", 'delete'),
			'] [',
			B::cmd("relay describe {$relay->id}", 'describe'),
			']',
		));
		$version = $live?->describeProtocolVersion();
		if (isset($version)) {
			$fields->addField('Protocol version', self::plainValue($version));
		}
		if (isset($live) && $live->protocolSupportsFeature(RelayProtocolInterface::F_ONLINE_SYNC)) {
			$fields->addField('Treat online players as guests', self::plainValue(
				B::strong($live->treatOnlineAsGuest ? 'yes' : 'no'),
				' [',
				$live->treatOnlineAsGuest
					? B::cmd("relay guestmode {$relay->id} off", 'disable')
					: B::cmd("relay guestmode {$relay->id} on", 'enable'),
				']',
			));
		}
		$org = new Source(Source::ORG, 'example', 'ORG', 5);
		$guest = new Source(Source::PRIV, 'example', 'Guest', 5);
		return $section->add(
			$fields,
			...$this->renderBbmlFilters($relay),
			...[
				B::p('Colors:'),
				B::indent(B::p(
					$this->getExampleMessage($relay, [$org]),
					B::br(),
					$this->getExampleMessage($relay, [$org, $guest]),
				)),
			],
		);
	}

	/** A value of a field that is not emphasised as a whole, because it has commands */
	private static function plainValue(string|InlineContent ...$content): DdBuilder {
		return B::dd(B::text(...array_values($content)), emphasised: false);
	}

	/**
	 * Render the routes from or to this relay that depend on formatting tags
	 *
	 * @return list<Content> The rendered routes with a warning, or nothing
	 */
	private function renderBbmlFilters(RelayConfig $relay): array {
		$relayName = Source::RELAY . "({$relay->name})";
		$lines = [];
		foreach ($this->messageHub->getRoutes() as $route) {
			$touchesRelay = fnmatch($route->getSource(), $relayName, \FNM_CASEFOLD)
				|| strcasecmp($route->getDest(), $relayName) === 0;
			if (!$touchesRelay || !BbmlFilters::affects($route)) {
				continue;
			}
			$modifiers = array_map(
				static fn (RouteModifier $modifier): string => $modifier->toString(),
				BbmlFilters::filter($route->getRouteModifiers())
			);
			$lines []= B::text(
				B::strong($route->getSource()),
				$route->getTwoWay() ? ' <-> ' : ' -> ',
				B::strong($route->getDest()),
				' ',
				implode(' ', $modifiers),
			);
		}
		if (!count($lines)) {
			return [];
		}
		return [
			B::p(Warning::of(BbmlFilters::WARNING)),
			B::indent(B::p(B::join($lines, B::br()))),
		];
	}

	/**
	 * @param list<Source> $source
	 *
	 * @psalm-param non-empty-list<Source> $source
	 */
	private function getExampleMessage(RelayConfig $relay, array $source): InlineContent {
		$rEvent = $this->markup->routableMessage('xxx');
		$rEvent->setCharacter(new Character('Nady'));
		$rEvent->path = [
			new Source(Source::RELAY, $relay->name),
			...$source,
		];
		$lastHop = $source[count($source)-1];
		$renderedPath = $this->messageHub->renderPath($rEvent, '*', true);
		$msgColor = $this->messageHub->getTextColor($rEvent, Source::ORG);
		$channel = strtolower($lastHop->label ?? 'test');
		if (isset($msgColor)) {
			$example = B::color($msgColor, "This is what text from the {$channel}-chat looks like.");
		} else {
			$example = "Text from the {$channel}-chat has no color set.";
		}
		return B::text(
			$renderedPath,
			isset($renderedPath) ? ' ' : null,
			$example,
			' [',
			B::cmd("route color tag pick {$lastHop->type} via relay({$relay->name})", "{$lastHop->label}-tag color"),
			'] [',
			B::cmd("route color text pick {$lastHop->type} via relay({$relay->name})", 'text color'),
			']',
		);
	}
}
