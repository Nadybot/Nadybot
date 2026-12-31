<?php declare(strict_types=1);

namespace Nadybot\Core;

use function Amp\async;
use function Amp\Future\awaitAll;

use AO\Markup\{Build as B, InlineContent};
use Exception;
use JsonException;
use Monolog\Logger;
use Nadybot\Core\{
	Attributes as NCA,
	Config\BotConfig,
	DBSchema\Route,
	DBSchema\RouteHopColor,
	DBSchema\RouteHopFormat,
	DBSchema\RouteModifier,
	DBSchema\RouteModifierArgument,
	Exceptions\UserException,
	Modules\ALTS\AltsController,
	Modules\ALTS\NickController,
	Modules\MESSAGES\MessageHubController,
	Routing\RoutableEvent,
	Routing\Source,
	Types\Dimension,
	Types\EventModifier,
	Types\HopColorType,
	Types\MessageEmitter,
	Types\MessageReceiver,
};
use Nadybot\Core\Types\ParamType;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Throwable;

/**
 * The message hub is the central point to route messages back and forth
 * between various configured endpoints.
 */
#[NCA\Instance]
class MessageHub {
	/** @var Collection<int,RouteHopColor> */
	public static Collection $colors;

	/**
	 * An associative array that stores a `MessageReciver` for a destination identifier
	 *
	 * @var array<string,MessageReceiver>
	 */
	protected array $receivers = [];

	/**
	 * An associative array that stores a `MessageEmitter` for a source identifier
	 *
	 * @var array<string,MessageEmitter>
	 */
	protected array $emitters = [];

	/** @var array<string,array<string,list<MessageRoute>>> */
	protected array $routes = [];

	/** Is loading of the routing complete */
	private bool $routingLoaded = false;

	/**
	 * An associative array of all parsed event modifiers
	 *
	 * @var array<string,ClassSpec>
	 */
	private array $modifiers = [];

	/** @var list<RoutableEvent> */
	private array $eventQueue = [];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private BuddylistManager $buddyListManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private NickController $nickController;

	#[NCA\Inject]
	private MessageHubController $msgHubCtrl;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->parseMessageEmitters();
		foreach (get_declared_classes() as $class) {
			if (!is_a($class, EventModifier::class, true)) {
				continue;
			}
			$spec = Util::getClassSpecFromClass($class, NCA\EventModifier::class);
			if (isset($spec)) {
				$this->registerEventModifier($spec);
			}
		}
		$this->loadTagFormat();
		$this->loadTagColor();
	}

	/**
	 * Parse all classes for `NCA\EmitsMessages` attributes, and
	 * register them in this message hub.
	 */
	public function parseMessageEmitters(): void {
		$instances = Registry::getAllInstances();
		foreach ($instances as $instance) {
			$refClass = new ReflectionClass($instance);
			foreach ($refClass->getAttributes(NCA\EmitsMessages::class) as $attr) {
				$obj = $attr->newInstance();
				$this->registerMessageEmitter($obj);
			}
		}
	}

	/** Load all route format settings from the database and cache them */
	public function loadTagFormat(): void {
		$query = $this->db->table(RouteHopFormat::getTable());
		Source::$format = $query
			->orderByDesc($query->raw($query->colFunc('LENGTH', 'hop')))
			->asObj(RouteHopFormat::class);
	}

	/** Load all tag color settings from the database and cache them */
	public function loadTagColor(): void {
		$query = $this->db->table(RouteHopColor::getTable());
		static::$colors = $query
			->orderByDesc($query->raw($query->colFunc('LENGTH', 'hop')))
			->orderByDesc($query->raw($query->colFunc('LENGTH', 'where')))
			->orderByDesc($query->raw($query->colFunc('LENGTH', 'via')))
			->asObj(RouteHopColor::class);
	}

	/** Determine the most specific emitter for a channel */
	public function getEmitter(string $channel): ?MessageEmitter {
		$channel = strtolower($channel);
		if (isset($this->emitters[$channel])) {
			return $this->emitters[$channel];
		}
		foreach ($this->emitters as $emitterChannel => $emitter) {
			if (!str_contains($emitterChannel, '(')) {
				$emitterChannel .= '(*)';
			}
			if (fnmatch($emitterChannel, $channel, \FNM_CASEFOLD)) {
				return $emitter;
			}
			if (fnmatch($channel, $emitterChannel, \FNM_CASEFOLD)) {
				return $emitter;
			}
		}
		return null;
	}

	/** Get an event modifier by its name */
	public function getModifier(string $name): ?ClassSpec {
		return $this->modifiers[strtolower($name)] ?? null;
	}

	/**
	 * Get all event modifiers, keyed by their name
	 *
	 * @return array<string,ClassSpec>
	 */
	public function getModifiers(): array {
		return $this->modifiers;
	}

	/** Check if the routing has been fully loaded and is ready */
	public function routingLoaded(): bool {
		return $this->routingLoaded;
	}

	/** Set if the routing has been fully loaded and is ready */
	public function setRoutingLoaded(bool $loaded=true): bool {
		return $this->routingLoaded = $loaded;
	}

	/**
	 * Register an event modifier for public use
	 *
	 * @throws Exception if the event modifier already exists
	 */
	public function registerEventModifier(ClassSpec $spec): void {
		$name = strtolower($spec->name);
		if (isset($this->modifiers[$name])) {
			$printArgs = [];
			foreach ($this->modifiers[$name]->params as $param) {
				if (!$param->required) {
					$printArgs []= "[{$param->type->value} {$param->name}]";
				} else {
					$printArgs []= "{$param->type->value} {$param->name}";
				}
			}
			throw new Exception(
				"There is already an EventModifier {$name}(".
				implode(', ', $printArgs).
				')'
			);
		}
		$this->modifiers[$name] = $spec;
	}

	/**
	 * Get a fully configured event modifier or `null` if not possible
	 *
	 * @param string                        $name   Name of the modifier
	 * @param array<string,string|string[]> $params The parameters of the modifier
	 *
	 * @throws Exception on errors creating the class instance, a UserException on invalid arguments
	 */
	public function getEventModifier(string $name, array $params): ?EventModifier {
		$name = strtolower($name);
		$spec = $this->modifiers[$name] ?? null;
		if (!isset($spec)) {
			return null;
		}

		/** @var list<mixed> */
		$arguments = [];
		$paramPos = 0;
		foreach ($spec->params as $parameter) {
			$value = $params[$parameter->name] ?? null;
			if (isset($value)) {
				switch ($parameter->type) {
					case ParamType::Bool:
						if (!is_string($value) || !in_array($value, ['true', 'false'], true)) {
							throw new UserException(B::format(
								"Argument <strong>{param}</strong> to <strong>{name}</strong> must be 'true' or 'false', ".
								'<kbd>{value}</kbd> given.',
								param: $parameter->name,
								name: $name,
								value: implode(', ', (array)$value),
							));
						}
						$arguments []= $value === 'true';
						unset($params[$parameter->name]);
						break;
					case ParamType::Int:
						if (!is_string($value) || !Safe::pregMatches("/^[+-]?\d+/", $value)) {
							throw new UserException(B::format(
								'Argument <strong>{param}</strong> to <strong>{name}</strong> must be a number, '.
								'<kbd>{value}</kbd> given.',
								param: $parameter->name,
								name: $name,
								value: implode(', ', (array)$value),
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
						foreach ((array)$value as $v) {
							$arguments []= $v;
						}
						unset($params[$parameter->name]);
				}
			} elseif ($parameter->required) {
				throw new UserException(B::format(
					'Missing required argument <strong>{param}</strong> to <strong>{name}</strong>.',
					param: $parameter->name,
					name: $name,
				));
			} else {
				try {
					$ref = new ReflectionMethod($spec->class, '__construct');
				} catch (ReflectionException $e) {
					continue;
				}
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
				'Unknown {parameters} {names} to <strong>{name}</strong>.',
				parameters: count($params) > 1 ? 'parameters' : 'parameter',
				names: B::join(array_map(B::strong(...), array_keys($params)), last: ' and '),
				name: $name,
			));
		}
		$class = $spec->class;
		if (!is_subclass_of($class, EventModifier::class)) {
			throw new Exception("{$class} is registered as an EventModifier, but not a subclass of it.");
		}
		try {
			$obj = new $class(...$arguments);
			Registry::injectDependencies($obj);
			return $obj;
		} catch (Throwable $e) {
			throw new Exception("There was an error setting up the {$name} modifier: " . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * Register an object for handling messages for a channel
	 *
	 * @return $this The same instance
	 */
	public function registerMessageReceiver(MessageReceiver $messageReceiver): self {
		$channel = $messageReceiver->getChannelName();
		$this->receivers[strtolower($channel)] = $messageReceiver;
		$this->logger->info('Registered new event receiver for {channel}', [
			'channel' => $channel,
		]);
		return $this;
	}

	/**
	 * Register an object as an emitter for a channel
	 *
	 * @return $this The same instance
	 */
	public function registerMessageEmitter(MessageEmitter $messageEmitter): self {
		$channel = $messageEmitter->getChannelName();
		$this->emitters[strtolower($channel)] = $messageEmitter;
		$this->logger->info('Registered new event emitter for {channel}', [
			'channel' => $channel,
		]);
		return $this;
	}

	/**
	 * Unregister an object for handling messages for a channel
	 *
	 * @return $this The same instance
	 */
	public function unregisterMessageReceiver(string $channel): self {
		unset($this->receivers[strtolower($channel)]);
		$this->logger->info('Removed event receiver for {channel}', [
			'channel' => $channel,
		]);
		return $this;
	}

	/**
	 * Unregister an object as an emitter for a channel
	 *
	 * @return $this The same instance
	 */
	public function unregisterMessageEmitter(string $channel): self {
		unset($this->emitters[strtolower($channel)]);
		$this->logger->info('Removed event emitter for {channel}', [
			'channel' => $channel,
		]);
		return $this;
	}

	/**
	 * Determine the most specific receiver for a channel
	 *
	 * @return ?MessageReceiver `null` if none matches
	 */
	public function getReceiver(string $channel): ?MessageReceiver {
		$channel = strtolower($channel);
		if (isset($this->receivers[$channel])) {
			return $this->receivers[$channel];
		}
		foreach ($this->receivers as $receiverChannel => $receiver) {
			if (fnmatch($receiverChannel, $channel, \FNM_CASEFOLD)) {
				return $receiver;
			}
		}
		return null;
	}

	/**
	 * Get a list of all message receivers as an associative array
	 *
	 * @return array<string,MessageReceiver>
	 */
	public function getReceivers(): array {
		return $this->receivers;
	}

	/** Check if there is a route defined for a message sender name */
	public function hasRouteFor(string $sender): bool {
		$sender = strtolower($sender);
		foreach ($this->routes as $source => $dest) {
			if (!str_contains($source, '(')) {
				$source .= '(*)';
			}
			if (fnmatch($source, $sender, \FNM_CASEFOLD)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get all the routing targets for a sender
	 *
	 * @return list<string>
	 */
	public function getReceiversFor(string $sender): array {
		$receivers = [];
		$sender = strtolower($sender);
		foreach ($this->routes as $source => $dest) {
			if (!str_contains($source, '(')) {
				$source .= '(*)';
			}
			if (fnmatch($source, $sender, \FNM_CASEFOLD)) {
				foreach ($dest as $destName => $routes) {
					foreach ($routes as $route) {
						$receivers []= $route->getDest();
					}
				}
			}
		}
		return $receivers;
	}

	/** Check if there is a route defined for a message sender to a receiver */
	public function hasRouteFromTo(string $sender, string $destination): bool {
		$sender = strtolower($sender);
		foreach ($this->routes as $source => $dest) {
			if (!str_contains($source, '(')) {
				$source .= '(*)';
			}
			if (!fnmatch($source, $sender, \FNM_CASEFOLD)) {
				continue;
			}
			foreach ($dest as $destName => $routes) {
				if (!count($routes)) {
					continue;
				}
				$receiver = $this->getReceiver($destName);
				if (!isset($receiver)) {
					continue;
				}
				if (fnmatch($receiver->getChannelName(), $destination, \FNM_CASEFOLD)) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Get a list of all message emitters as an associative array
	 *
	 * @return array<string,MessageEmitter>
	 */
	public function getEmitters(): array {
		return $this->emitters;
	}

	/** Dispatch a routable event to be routed according to the configured connections */
	public function handle(RoutableEvent $event): RouteResult {
		$this->logger->info('Received event to route');
		$path = $event->getPath();
		if (!count($path)) {
			$this->logger->info('Discarding event without path');
			return RouteResult::Routed;
		}
		$type = strtolower("{$path[0]->type}({$path[0]->name})");
		$eventLogLevel = null;
		if ($path[0]->type === Source::LOG) {
			/**
			 * @psalm-suppress ArgumentTypeCoercion
			 *
			 * @phpstan-ignore-next-line
			 */
			$eventLogLevel = Logger::toMonologLevel($path[0]->name);
		}
		try {
			$this->logger->info('Trying to route {type} - {event}', [
				'type' => $type,
				'event' => $event,
			]);
		} catch (JsonException) {
			// Ignore
		}
		if ($this->routingLoaded === false) {
			$this->eventQueue []= $event;
			return RouteResult::Routed;
		}
		if (($queued = array_pop($this->eventQueue)) !== null) {
			$this->handle($queued);
		}
		$returnStatus = RouteResult::Routed;
		$deliveries = [];
		foreach ($this->routes as $source => $dest) {
			if (!str_contains($source, '(')) {
				$source .= '(*)';
			}
			if (isset($eventLogLevel)
				&& count($matches = Safe::pregMatch('/^' . preg_quote(Source::LOG, '/') . "\(([a-z]+)\)$/i", $source))
			) {
				try {
					/**
					 * @psalm-suppress ArgumentTypeCoercion
					 *
					 * @phpstan-ignore-next-line
					 */
					$srcLevel = Logger::toMonologLevel($matches[1]);
					if ($eventLogLevel < $srcLevel) {
						continue;
					}
				} catch (Exception) {
					continue;
				}
			} elseif (!fnmatch($source, $type, \FNM_CASEFOLD)) {
				continue;
			}
			foreach ($dest as $destName => $routes) {
				$receiver = $this->getReceiver($destName);
				if (!isset($receiver)) {
					$this->logger->info('No receiver registered for {destination}', [
						'destination' => $destName,
					]);
					continue;
				}
				foreach ($routes as $route) {
					if ($route->isDisabled()) {
						$this->logger->info('Routing to {destination} temporarily disabled', [
							'destination' => $destName,
						]);
						$returnStatus = max($returnStatus, RouteResult::Routed);
						continue;
					}
					$modifiedEvent = $route->modifyEvent($event);
					if (!isset($modifiedEvent)) {
						$this->logger->info('Event filtered away for {destination}', [
							'destination' => $destName,
						]);
						$returnStatus = max($returnStatus, RouteResult::Routed);
						continue;
					}
					$this->logger->info('Event routed to {destination}', [
						'destination' => $destName,
					]);
					$destination = $route->getDest();
					if (count($matches = Safe::pregMatch("/\((.+)\)$/", $destination))) {
						$destination = $matches[1];
					}
					$deliveries []= async($receiver->receive(...), $modifiedEvent, $destination);
					if (!$modifiedEvent->routeSilently) {
						$returnStatus = RouteResult::Delivered;
					}
				}
			}
		}
		awaitAll($deliveries);
		return $returnStatus;
	}

	/**
	 * Get what to prepend to a message to denote its source path and sender
	 *
	 * @param RoutableEvent $event        The event to which the path shall be rendered
	 * @param string        $where        Name of the channel where to render to his to
	 * @param bool          $withColor    Use color for the rendering
	 * @param bool          $withUserLink Turn character names into clickable links
	 *
	 * @return ?InlineContent `[Org] Name:` without a space at the end, or `null` if there is nothing to show
	 */
	public function renderPath(RoutableEvent $event, string $where, bool $withColor=true, bool $withUserLink=true): ?InlineContent {
		$parts = [];
		$hops = $this->renderHops($event, $where, $withColor);
		if (isset($hops)) {
			$parts []= $hops;
		}
		$sender = $this->getSenderName($event);
		$char = $event->getCharacter();
		if (isset($sender, $char)) {
			$path = $event->getPath();
			$lastHop = end($path);
			$isLinked = $withUserLink
				&& $this->config->main->dimension === $char->dimension
				&& $lastHop instanceof Source
				&& in_array($lastHop->type, [Source::ORG, Source::PRIV, Source::PUB, Source::TELL], true)
				&& ($char->id === null || $this->chatBot->isRealCharacter($char->id));
			$name = $isLinked ? B::char($char->name, ($sender === $char->name) ? null : $sender) : $sender;
			$parts []= B::text($name, ':');
		}
		return count($parts) ? B::join($parts, ' ') : null;
	}

	/**
	 * Render all hops an event has passed, like `[Org] [Guest]`
	 *
	 * @param RoutableEvent $event     The event whose hops to render
	 * @param string        $where     The channel to which they are rendered
	 * @param bool          $withColor Render with colors
	 *
	 * @return ?InlineContent The hops, or `null` if none is shown
	 */
	public function renderHops(RoutableEvent $event, string $where, bool $withColor=true): ?InlineContent {
		$hops = [];
		foreach ($event->getPath() as $hop) {
			$renderedHop = $this->renderSource($hop, $event, $where, $withColor);
			if (isset($renderedHop)) {
				$hops []= $renderedHop;
			}
		}
		return count($hops) ? B::join($hops, ' ') : null;
	}

	/**
	 * Get the name of an event's sender in the configured format, e.g. with their nickname
	 *
	 * @return ?string The name, or `null` if there is no sender, or if it is part of
	 *                 the path already, because we render `[Name]` for tells
	 */
	public function getSenderName(RoutableEvent $event): ?string {
		$char = $event->getCharacter();
		$path = $event->getPath();
		$lastHop = end($path);
		if (!isset($char) || ($lastHop instanceof Source && $lastHop->type === Source::TELL)) {
			return null;
		}
		$mainChar = $this->altsController->getMainOf($char->name);
		$name = Text::renderPlaceholders(
			$this->msgHubCtrl->routedSenderFormat,
			[
				'char' => $char->name,
				'nick' => $this->nickController->getNickname($char->name),
				'main' => ($char->name === $mainChar) ? null : $mainChar,
			]
		);
		$name = Safe::pregReplace('/^(.+) \(\1\)$/', '$1', $name);
		if ($char->dimension !== $this->config->main->dimension) {
			$name .= '@' . $this->dimensionToSuffix($char->dimension);
		}
		return $name;
	}

	/**
	 * Render a single hop of a route
	 *
	 * @param Source        $source    The hop to render
	 * @param RoutableEvent $event     The full routed event
	 * @param string        $where     The channel to which this is rendered
	 * @param bool          $withColor Render with colors
	 *
	 * @return ?InlineContent A rendered hop, or `null` if the hop is not shown or not in the event's path
	 */
	public function renderSource(Source $source, RoutableEvent $event, string $where, bool $withColor): ?InlineContent {
		$hops = $event->getPath();
		$hopPos = array_search($source, $hops, true);
		if ($hopPos === false) {
			return null;
		}
		$lastHop = ($hopPos === 0) ? null : $hops[$hopPos-1];
		$name = $source->render($lastHop);
		if (!isset($name)) {
			return null;
		}
		$color = $withColor ? $this->getHopColor($hops, $where, $source, HopColorType::TagColor)?->tag_color : null;
		return isset($color) ? B::color("#{$color}", "[{$name}]") : B::text("[{$name}]");
	}

	/** Get the character name of a tell source/destination, or `null` if not such */
	public function getCharacter(string $dest): ?string {
		$regExp = '/' . preg_quote(Source::TELL, '/') . "\((.+)\)$/";
		if (!count($matches = Safe::pregMatch($regExp, $dest))) {
			return null;
		}
		return $matches[1];
	}

	/** Add a route to the routing table, either adding or replacing */
	public function addRoute(MessageRoute $route): void {
		$source = $route->getSource();
		$dest = $route->getDest();

		$this->routes[$source] ??= [];
		$this->routes[$source][$dest] ??= [];
		$this->routes[$source][$dest] []= $route;
		$char = $this->getCharacter($dest);
		if (isset($char)) {
			$this->buddyListManager->addName($char, 'msg_hub');
		}
		if (!$route->getTwoWay()) {
			return;
		}
		$this->routes[$dest] ??= [];
		$this->routes[$dest][$source] ??= [];
		$this->routes[$dest][$source] []= $route;
		$char = $this->getCharacter($source);
		if (isset($char)) {
			$this->buddyListManager->addName($char, 'msg_hub');
		}
	}

	/**
	 * Get all configured message routes
	 *
	 * @return list<MessageRoute>
	 */
	public function getRoutes(): array {
		$allRoutes = [];
		foreach ($this->routes as $source => $destData) {
			foreach ($destData as $dest => $routes) {
				foreach ($routes as $route) {
					$allRoutes [$route->getID()->toString()] = $route;
				}
			}
		}
		return array_values($allRoutes);
	}

	/**
	 * Get a list of commands to re-create all routes
	 *
	 * @param bool $useForce Use `addforce` instead of `add`, so using the generated
	 *                       commands won't give any errors.
	 *
	 * @return list<string> A list of commands to execute to create the current routes
	 */
	public function getRouteDump(bool $useForce=false): array {
		$routes = $this->getRoutes();
		$cmd = $useForce ? 'addforce' : 'add';
		return array_map(static function (MessageRoute $route) use ($cmd): string {
			$routeCode = $route->getSource();
			if ($route->getTwoWay()) {
				$routeCode .= ' <-> ';
			} else {
				$routeCode .= ' -> ';
			}
			$routeCode .= $route->getDest();
			$mods = $route->renderModifiers();
			if (count($mods)) {
				$routeCode .= ' ' . implode(' ', $mods);
			}
			return "!route {$cmd} {$routeCode}";
		}, $routes);
	}

	/**
	 * Delete a message route by its ID
	 *
	 * @return ?MessageRoute The deleted route, or `null` if nothing was deleted
	 */
	public function deleteRouteID(\Stringable|string $id): ?MessageRoute {
		$id = (string)$id;
		$result = null;
		foreach ($this->routes as $source => $destData) {
			foreach ($destData as $dest => $routes) {
				for ($i = 0; $i < count($routes); $i++) {
					$route = $routes[0];
					if ((string)$route->getID() !== $id) {
						continue;
					}
					$result = $route;
					array_splice($this->routes[$source][$dest], $i, 1);
					$char = $this->getCharacter($dest);
					if (isset($char)) {
						$this->buddyListManager->remove($char, 'msg_hub');
					}
					if ($result->getTwoWay()) {
						$char = $this->getCharacter($source);
						if (isset($char)) {
							$this->buddyListManager->remove($char, 'msg_hub');
						}
					}
				}

				if (!count($this->routes[$source][$dest])) {
					unset($this->routes[$source][$dest]);
				}
			}
		}
		return $result;
	}

	/**
	 * Remove all routes from the routing table
	 *
	 * @return int Number of removed routes
	 */
	public function deleteAllRoutes(): int {
		$routes = $this->getRoutes();
		$needTransaction = $this->db->inTransaction() === false;
		if ($needTransaction) {
			$this->db->awaitBeginTransaction();
		}
		try {
			$this->db->table(RouteModifierArgument::getTable())->truncate();
			$this->db->table(RouteModifier::getTable())->truncate();
			$this->db->table(Route::getTable())->truncate();
		} catch (Exception $e) {
			if ($needTransaction) {
				$this->db->rollback();
			}
			throw $e;
		}
		if ($needTransaction) {
			$this->db->commit();
		}
		$this->routes = [];
		return count($routes);
	}

	/**
	 * Convert a DB-representation of a route to the real deal
	 *
	 * @param Route $route The DB representation
	 *
	 * @return MessageRoute The actual message route
	 *
	 * @throws Exception whenever this is impossible, a UserException if a modifier
	 *                   does not exist or has invalid arguments
	 */
	public function createMessageRoute(Route $route): MessageRoute {
		$msgRoute = new MessageRoute($route);
		Registry::injectDependencies($msgRoute);
		foreach ($route->modifiers as $modifier) {
			$modObj = $this->getEventModifier(
				$modifier->modifier,
				$modifier->getKVArguments()
			);
			if (!isset($modObj)) {
				throw new UserException(B::format('There is no modifier <kbd>{name}</kbd>.', name: $modifier->modifier));
			}
			$msgRoute->addModifier($modObj);
		}
		return $msgRoute;
	}

	/**
	 * Get the hop color definition for a hop in route
	 *
	 * @param list<Source> $path   The full hop-path that needs to be rendered
	 * @param string       $where  The name of the channel where this is to be rendered
	 * @param Source       $source The hop to render
	 * @param HopColorType $color  Which color to return (text or tag)
	 *
	 * @return null|RouteHopColor The matching hop color definition,
	 *                            or `null` if nothing matches
	 */
	public function getHopColor(array $path, string $where, Source $source, HopColorType $color): ?RouteHopColor {
		$colorDefs = static::$colors;
		if (isset($source->name)) {
			$fullDefs = $colorDefs->filter(static function (RouteHopColor $color): bool {
				return str_contains($color->hop, '(');
			});
			foreach ($fullDefs as $colorDef) {
				if (!fnmatch($colorDef->hop, "{$source->type}({$source->name})", \FNM_CASEFOLD)) {
					continue;
				}
				$colorWhere = $colorDef->where??'*';
				if (!fnmatch($colorWhere, $where, \FNM_CASEFOLD)
					&& !fnmatch($colorWhere.'(*)', $where, \FNM_CASEFOLD)) {
					continue;
				}
				if (isset($colorDef->via) && !$this->isSentVia($colorDef->via, $path)) {
					continue;
				}
				if ($colorDef->getColor($color) !== null) {
					return $colorDef;
				}
			}
		}
		foreach ($colorDefs as $colorDef) {
			$colorWhere = $colorDef->where??'*';
			if (!fnmatch($colorWhere, $where, \FNM_CASEFOLD)
				&& !fnmatch($colorWhere.'(*)', $where, \FNM_CASEFOLD)) {
				continue;
			}
			if (isset($colorDef->via) && !$this->isSentVia($colorDef->via, $path)) {
				continue;
			}
			if (fnmatch($colorDef->hop, $source->type, \FNM_CASEFOLD)
				&& $colorDef->getColor($color) !== null
			) {
				return $colorDef;
			}
		}
		return null;
	}

	/**
	 * Get the color for the text of a routable message
	 *
	 * @param RoutableEvent $event The event to render
	 * @param string        $where The name of the hop to render this on
	 *
	 * @return ?string A color like `#123456`, or `null` if the text has none
	 */
	public function getTextColor(RoutableEvent $event, string $where): ?string {
		$path = $event->path;
		if (!count($path)) {
			return null;
		}

		/** @var ?Source */
		$hop = $path[count($path)-1] ?? null;
		if (!isset($event->char) || $event->char->id === $this->chatBot->char?->id) {
			if (!isset($hop) || $hop->type !== Source::SYSTEM) {
				// The setting is stored as a font tag
				$sysColor = $this->settingManager->getString('default_routed_sys_color')??'';
				return Safe::pregMatch('/#[0-9A-Fa-f]{6}/', $sysColor)[0] ?? null;
			}
		}
		if (!isset($hop)) {
			return null;
		}
		$color = $this->getHopColor($path, $where, $hop, HopColorType::TextColor);
		return isset($color->text_color) ? "#{$color->text_color}" : null;
	}

	/**
	 * Check if $via is part of $path
	 *
	 * @param list<Source> $path
	 */
	protected function isSentVia(string $via, array $path): bool {
		for ($i = 0; $i < count($path)-1; $i++) {
			$viaName = $path[$i]->type;
			if (isset($path[$i]->name)) {
				$viaName .= "({$path[$i]->name})";
			}
			if (fnmatch($via, $viaName, \FNM_CASEFOLD)
				|| fnmatch($via.'(*)', $viaName, \FNM_CASEFOLD)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return a suffix for each character when relaying messages cross-dimension.
	 * This is based on the dimension they are on.
	 */
	private function dimensionToSuffix(int $dimension): string {
		return Dimension::tryFrom($dimension)?->getRelaySuffix() ?? "RK{$dimension}";
	}
}
