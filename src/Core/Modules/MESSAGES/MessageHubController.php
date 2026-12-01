<?php

declare(strict_types=1);

namespace Nadybot\Core\Modules\MESSAGES;

use function Safe\json_encode;
use AO\Markup\{Build as B, Content, InlineContent};
use Exception;
use Monolog\Logger;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\DurationStr,
	Attributes\Parameter\Regexp,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Channels\DiscordChannel,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	DBSchema\Route,
	DBSchema\RouteHopColor,
	DBSchema\RouteHopFormat,
	DBSchema\RouteModifier,
	DBSchema\RouteModifierArgument,
	Exceptions\UserException,
	Markup,
	MessageHub,
	MessageRoute,
	ModuleInstance,
	ParamClass\PColor,
	ParamClass\PUuid,
	Routing\MarkupDependentModifiers,
	Routing\Source,
	Safe,
	SettingHandlers\ColorSettingHandler,
	Types\AccessLevel,
	Types\HopColorType,
	Types\MessageEmitter,
	Types\ParamType,
	Types\Status,
	Util,
};
use Nadybot\Core\Types\TemplateFormat;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\UuidInterface;
use ReflectionClass;
use ReflectionException;
use Safe\Exceptions\JsonException;

use Throwable;

/**
 * @author Nadyita (RK5)
 * Commands this class contains:
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'route',
		accessLevel: AccessLevel::Mod,
		description: 'Set which message are routed from where to where',
		defaultStatus: Status::Enabled
	)
]
class MessageHubController extends ModuleInstance {
	/** Marks routes whose modifiers depend on formatting tags, as AoXml */
	public const string MARKUP_MARKER = '(<red>check modifiers</red>)';

	/** How to render the sender's name of routed messages */
	#[NCA\Setting\Template(
		format: TemplateFormat::Text,
		options: [
			'Char' => '{char}',
			'Char (Nick)/Char (Main)/Char' => '{char}{?nick: ({nick})}{!nick:{?main: ({main})}}',
			'Char (Nick)/Char' => '{char}{?nick: ({nick})}',
			'Nick/Char' => '{?nick:{nick}}{!nick:{char}}',
			'Nick (Char)/Main (Char)/Char' => '{?nick:{nick} ({char})}{!nick:{?main:{main} ({char})}{!main:{char}}}',
			'Nick (Char)/Char' => '{?nick:{nick} ({char})}{!nick:{char}}',
		],
		exampleValues: ['char' => 'Char', 'nick' => 'Nickname', 'main' => 'Main'],
		help: 'routed_sender_format.aoxml',
	)]
	public string $routedSenderFormat = '{char}';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Markup $markup;

	/** Load defined routes from the database and activate them */
	public function loadRouting(): void {
		$arguments = $this->db->table(RouteModifierArgument::getTable())
			->orderBy('id')
			->asObj(RouteModifierArgument::class)
			->groupByString('route_modifier_id');

		$modifiers = $this->db->table(RouteModifier::getTable())
			->orderBy('id')
			->asObj(RouteModifier::class)
			->each(static function (RouteModifier $mod) use ($arguments): void {
				/** @var list<RouteModifierArgument> */
				$modArguments = $arguments->get($mod->id->toString(), new Collection())->toList();
				$mod->arguments = $modArguments;
			})
			->groupByString('route_id');
		$this->db->table(Route::getTable())
			->orderBy('id')
			->asObj(Route::class)
			->each(function (Route $route) use ($modifiers): void {
				/** @var list<RouteModifier> */
				$routeModifiers = $modifiers->get($route->id->toString(), new Collection())->toList();
				$route->modifiers = $routeModifiers;
				try {
					$msgRoute = $this->messageHub->createMessageRoute($route);
					$this->messageHub->addRoute($msgRoute);
					$this->warnAboutMarkup($msgRoute);
				} catch (Exception $e) {
					$this->logger->error('{error}', [
						'error' => $e->getMessage(),
						'exception' => $e,
					]);
				}
			});
		$this->messageHub->setRoutingLoaded(true);
	}

	/** Log a warning if the route has modifiers that depend on formatting tags */
	public function warnAboutMarkup(MessageRoute $route): void {
		$modifiers = MarkupDependentModifiers::filter($route->getRouteModifiers());
		if (!count($modifiers)) {
			return;
		}
		$this->logger->warning(
			'The route {source} -> {destination} uses modifiers that refer to formatting tags: {modifiers}. '.
			'Message routing will soon work on AoXml, and filters will only see the plain text of a message. '.
			'These modifiers will then stop working as intended.',
			[
				'source' => $route->getSource(),
				'destination' => $route->getDest(),
				'modifiers' => implode(' ', array_map(
					static fn (RouteModifier $modifier): string => $modifier->toString(),
					$modifiers
				)),
			]
		);
	}

	/** Mute an existing route for a given period of time */
	#[NCA\HandlesCommand('route')]
	#[NCA\Help\Example(
		'route mute 17 1h',
		'Disable route #17 for 1 hour'
	)]
	public function routeMuteIdCommand(
		CmdContext $context,
		#[Str('mute', 'disable')] string $action,
		PUuid $id,
		#[DurationStr, Str('off')] string $duration
	): void {
		$id = $id();
		$route = $this->getMsgRoute($id);
		if (!isset($route)) {
			$context->reply(self::noSuchRoute($id));
			return;
		}
		if (strtolower($duration) === 'off') {
			$route->unmute();
			$context->reply(B::formatSuccess('Route {route} <on>enabled</on> again.', route: self::routeName($route)));
			$this->db->table(Route::getTable())
				->where('id', $route->getID())
				->update(['disabled_until' => null]);
			return;
		}
		$durationSecs = Util::parseTime($duration);
		if ($durationSecs === 0) {
			$context->reply(B::formatError('<kbd>{duration}</kbd> is not a valid duration.', duration: $duration));
			return;
		}
		$route->disable($durationSecs);
		$this->db->table(Route::getTable())
			->where('id', $route->getID())
			->update(['disabled_until' => time() + $durationSecs]);
		$context->reply(B::formatSuccess(
			'Route {route} <off>muted</off> for <strong>{duration}</strong>.',
			route: self::routeName($route),
			duration: $duration,
		));
	}

	/** Mute an existing route by choosing how long */
	#[NCA\HandlesCommand('route')]
	public function routeMuteCommand(
		CmdContext $context,
		#[Str('mute', 'disable')] string $action,
		PUuid $id,
	): void {
		$id = $id();
		$route = $this->getMsgRoute($id);
		if (!isset($route)) {
			$context->reply(self::noSuchRoute($id));
			return;
		}
		$choice = B::choice("route mute {$id}");
		foreach ([60, 300, 600, 1_800, 3_600, 6*3_600, 24*3_600] as $durationInSecs) {
			$choice->addOption("{$durationInSecs}s", B::duration($durationInSecs));
		}
		$context->reply(
			B::window('Choose how long to mute ' . self::routeName($route))
				->add(B::section('Choose mute duration')->add($choice))
				->asDocument()
		);
	}

	/** Create a new route from &lt;from&gt; to &lt;to&gt; with optional modifiers */
	#[NCA\HandlesCommand('route')]
	#[NCA\Help\Example(
		'route add system(*) -> web',
		'Route all system messages to the web interface'
	)]
	#[NCA\Help\Example(
		'route add aopriv <-> aoorg if-has-prefix(prefix="-")',
		'Relay between org and private channel by using a dash prefix'
	)]
	#[NCA\Help\Example(
		'route add tradebot -> aotell(Nady) if-matches(text=machi case-sensitive=false)',
		'Send all messages from Darknet containing "machi" to Nady'
	)]
	#[NCA\Help\Prologue(
		"Routes define from which source to which destination\n".
		"messages will be forwarded. They consist of a source,\n".
		"a destination and any number of modifiers, where modifiers\n".
		"can either modify or completely drop a message.\n"
	)]
	#[NCA\Help\Epilogue(
		'For more information, see the <url href="https://github.com/Nadybot/Nadybot/wiki/Routing">Nadybot WIKI</url>'
	)]
	public function routeAddCommand(
		CmdContext $context,
		#[Str('add', 'addforce')] string $action,
		#[Str('from')] ?string $fromConst,
		PSource $from,
		PDirection $direction,
		PSource $to,
		?string $modifiers
	): void {
		$force = strtolower($action) === 'addforce';
		$to = $this->fixDiscordChannelName($to());
		$from = $this->fixDiscordChannelName($from());
		if ($to === Source::PRIV) {
			$to = Source::PRIV . "({$this->config->main->character})";
		}
		if ($from === Source::PRIV) {
			$from = Source::PRIV . "({$this->config->main->character})";
		}
		$receiver = $this->messageHub->getReceiver($to);
		if (!$force && !isset($receiver)) {
			$context->reply(B::formatError('Unknown target <kbd>{to}</kbd>.', to: $to));
			return;
		}

		$senders = new Collection($this->messageHub->getEmitters());
		$hasSender = $senders->first(static function (MessageEmitter $e) use ($from): bool {
			return fnmatch($e->getChannelName(), $from, \FNM_CASEFOLD)
				|| fnmatch($from, $e->getChannelName(), \FNM_CASEFOLD);
		});
		if (!$force && !isset($hasSender)) {
			$context->reply(B::formatError('No message source for <kbd>{from}</kbd> found.', from: $from));
			return;
		}
		$route = new Route(
			source: $from,
			destination: $to,
		);
		if ($direction->isTwoWay()) {
			$route->two_way = true;
			$receiver = $this->messageHub->getReceiver($from);
			if (!$force && !isset($receiver)) {
				$context->reply(B::formatError('Unable to route to <kbd>{from}</kbd>.', from: $from));
				return;
			}
		}
		if (isset($modifiers)) {
			$parser = new ModifierExpressionParser();
			try {
				$modifiers = $parser->parse($route, $modifiers);
			} catch (ModifierParserException $e) {
				$context->reply($this->markup->error($e->markup));
				return;
			}
		}

		$inTransaction = $this->db->inTransaction();

		/** @var ?list<RouteModifier> $modifiers */
		if (!$inTransaction) {
			$this->db->awaitBeginTransaction();
		}
		try {
			$this->db->insert($route);
			foreach ($modifiers??[] as $modifier) {
				$this->db->insert($modifier);
				foreach ($modifier->arguments as $argument) {
					$this->db->insert($argument);
				}
				$route->modifiers []= $modifier;
			}
		} catch (Throwable $e) {
			if (!$inTransaction) {
				$this->db->rollback();
			}
			$context->reply(B::formatError('Error saving the route: {error}', error: $e->getMessage()));
			return;
		}
		try {
			$msgRoute = $this->messageHub->createMessageRoute($route);
		} catch (Exception $e) {
			if (!$inTransaction) {
				$this->db->rollback();
			}
			$context->reply(($e instanceof UserException) ? $this->markup->error($e->markup) : B::error($e->getMessage()));
			return;
		}
		if (!$inTransaction) {
			$this->db->commit();
		}
		$this->messageHub->addRoute($msgRoute);
		$modifiers = array_map(static fn (RouteModifier $modifier): string => $modifier->toString(), $route->modifiers);
		$msg = B::formatSuccess(
			'Route added from <strong>{from}</strong> to <strong>{to}</strong>{using}.',
			from: $from,
			to: $to,
			using: count($modifiers) ? ' using ' . implode(' ', $modifiers) : null,
		);
		if (MarkupDependentModifiers::affects($msgRoute)) {
			$msg = B::document($msg, B::br(), B::format('<red>Warning:</red> {warning}', warning: MarkupDependentModifiers::WARNING));
		}
		$context->reply($msg);
	}

	/** List all route sources */
	#[NCA\HandlesCommand('route')]
	public function routeListFromCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Regexp('from|sources?|src', example: 'src')] string $subAction
	): void {
		$emitters = $this->messageHub->getEmitters();
		$count = count($emitters);
		ksort($emitters);

		/** @var Collection<string,MessageEmitter> */
		$emitters = new Collection($emitters);

		$context->reply($this->renderEmitters("Message sources ({$count})", $emitters));
	}

	/** List all route destinations */
	#[NCA\HandlesCommand('route')]
	public function routeListToCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Regexp('to|dsts?|dests?|destinations?', example: 'dst')] string $subAction
	): void {
		$receivers = $this->messageHub->getReceivers();
		$count = count($receivers);
		ksort($receivers);

		// The receivers are emitters as well, they all have a channel name
		/** @psalm-suppress InvalidArgument */
		$context->reply($this->renderEmitters("Message targets ({$count})", new Collection($receivers))); // @phpstan-ignore-line
	}

	/** List all route modifiers */
	#[NCA\HandlesCommand('route')]
	public function routeListModifiersCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Regexp('mods?|modifiers?', example: 'mods')] string $subAction
	): void {
		$mods = $this->messageHub->getModifiers();
		$count = count($mods);
		if (!$count) {
			$context->reply(B::text('No message modifiers available.'));
			return;
		}
		ksort($mods);
		$window = B::window("Message modifiers ({$count})");
		foreach ($mods as $mod) {
			$window->add(B::pagebreak(), B::section($mod->name)->add(
				B::i(self::lines($mod->description ?? 'Someone forgot to add a description')),
				B::format('[{details}]', details: B::cmd("route list mod {$mod->name}", 'details')),
			));
		}
		$context->reply($window->asDocument());
	}

	/** Get detailed information about a route modifier */
	#[NCA\HandlesCommand('route')]
	public function routeListModifierCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[Regexp('mods?|modifiers?', example: 'mod')] string $subAction,
		string $modifier
	): void {
		$mod = $this->messageHub->getModifier($modifier);
		if (!isset($mod)) {
			$context->reply(B::formatError('No message modifier <kbd>{name}</kbd> found.', name: $modifier));
			return;
		}
		$refClass = new ReflectionClass($mod->class);
		try {
			$refConstr = $refClass->getMethod('__construct');
			$refParams = $refConstr->getParameters();
		} catch (ReflectionException $e) {
			$refParams = [];
		}
		$window = B::window($mod->name)->add(
			B::section('Description')->add(self::lines($mod->description ?? 'Someone forgot to add a description')),
		);
		if (count($mod->params)) {
			$params = B::ul();
			foreach ($mod->params as $parNum => $param) {
				$type = ($param->type === ParamType::Secret) ? ParamType::String : $param->type;
				$optional = null;
				if (!$param->required) {
					$optional = ' (optional)';
					$refParam = $refParams[$parNum] ?? null;
					if (isset($refParam) && $refParam->isDefaultValueAvailable()) {
						try {
							$defaultValue = $refParam->getDefaultValue();
							if (isset($defaultValue)) {
								$optional = ' (optional, default='.
									json_encode(
										$defaultValue,
										\JSON_UNESCAPED_SLASHES|\JSON_THROW_ON_ERROR|\JSON_INVALID_UTF8_SUBSTITUTE
									) . ')';
							}
						} catch (JsonException) {
						}
					}
				}
				$params->addItem(B::format(
					'<green>{type}</green> <strong>{name}</strong>{optional}<br/><i>{description}</i>',
					type: $type->value,
					name: $param->name,
					optional: $optional,
					description: self::lines($param->description ?? 'No description'),
				));
			}
			$window->add(B::section('Parameters')->add($params));
		}
		$context->reply($window->asDocument());
	}

	/** Delete a route by its ID */
	#[NCA\HandlesCommand('route')]
	public function routeDel(CmdContext $context, #[Remove] string $action, PUuid $id): void {
		$id = $id();
		$route = $this->getRoute($id);
		if (!isset($route)) {
			$context->reply(self::noSuchRoute($id));
			return;
		}

		/** @var list<UuidInterface> List of modifier-ids for the route */
		$modifiers = array_column($route->modifiers, 'id');
		$this->db->awaitBeginTransaction();
		try {
			if (count($modifiers)) {
				$this->db->table(RouteModifierArgument::getTable())
					->whereIn('route_modifier_id', $modifiers)
					->delete();
				$this->db->table(RouteModifier::getTable())
					->where('route_id', $id)
					->delete();
			}
			$this->db->table(Route::getTable())
				->delete($id);
		} catch (Throwable $e) {
			$this->db->rollback();
			$context->reply(B::formatError('Error deleting the route: {error}', error: $e->getMessage()));
			return;
		}
		$this->db->commit();
		$deleted = $this->messageHub->deleteRouteID($id);
		if (isset($deleted)) {
			$context->reply(B::formatSuccess('Route #{id} ({route}) deleted.', id: $id, route: $this->renderRoute($deleted)));
		} else {
			$context->reply(B::formatSuccess('Route <strong>{id}</strong> deleted.', id: $id));
		}
	}

	/** Get a list view of all defined routes */
	#[NCA\HandlesCommand('route')]
	public function routeList(CmdContext $context, #[Str('list')] string $action): void {
		$routes = $this->messageHub->getRoutes();
		if (!count($routes)) {
			$context->reply(B::text('There are no routes defined.'));
			return;
		}

		/** @var list<InlineContent> */
		$list = [];
		usort($routes, static function (MessageRoute $route1, MessageRoute $route2): int {
			return strcmp($route1->getSource(), $route2->getSource());
		});
		foreach ($routes as $route) {
			$list []= B::format('{links} {route}', links: self::routeLinks($route), route: $this->renderRoute($route));
		}
		$context->reply(
			B::window('Message Routes (' . count($routes) . ')')
				->add(
					B::section('Active routes')->add(B::join($list, separator: B::br())),
					$this->renderMarkupWarning($routes),
				)
				->asDocument()
		);
	}

	/** Get a tree view of all defined routes. If 'all' is given, it will include system routes as well */
	#[NCA\HandlesCommand('route')]
	public function routeTree(
		CmdContext $context,
		#[Str('tree')] ?string $tree,
		#[Str('all')] ?string $all
	): void {
		$routes = $this->messageHub->getRoutes();
		if (!count($routes)) {
			$context->reply(B::text('There are no routes defined.'));
			return;
		}

		/** @var array<string,list<MessageRoute>> $grouped */
		$grouped = [];
		$numTotal = count($routes);
		$numShown = 0;
		foreach ($routes as $route) {
			$isSystemRoute = Safe::pregMatches('/^system/', $route->getDest())
				|| Safe::pregMatches('/^system/', $route->getSource());
			if (!isset($all) && $isSystemRoute) {
				continue;
			}
			$dests = [strtolower($route->getDest())];
			if ($route->getTwoWay()) {
				$dests []= $route->getSource();
			}
			foreach ($dests as $dest) {
				if ($this->messageHub->getReceiver($dest) === null) {
					continue;
				}
				$grouped[strtolower($dest)] ??= [];
				$grouped[strtolower($dest)] []= $route;
			}
			$numShown++;
		}

		/** @var array<string,array<string,list<list<Content>>>> */
		$result = [];
		foreach ($grouped as $receiver => $recRoutes) {
			$result[$receiver] = [];
			foreach ($recRoutes as $route) {
				$twoWay = $route->getTwoWay() && $this->messageHub->getReceiver($route->getSource()) !== null;
				$routeName = $route->getSource();
				if ($route->getTwoWay() && (strcasecmp($route->getSource(), $receiver) === 0)) {
					$routeName = $route->getDest();
				}
				$result[$receiver][$routeName] ??= [];
				$result[$receiver][$routeName] []= [
					B::text($twoWay ? '<->' : '<-'),
					self::routeLinks($route),
					B::format(
						'<strong>{name}</strong>{details}',
						name: $routeName,
						details: $this->renderRouteDetails($route),
					),
				];
			}
		}
		$title = ($numShown < $numTotal) ? "Message routes ({$numShown} / {$numTotal})" : "Message routes ({$numTotal})";
		$window = B::window($title);
		ksort($result);
		foreach ($result as $receiver => $senders) {
			ksort($senders);
			$table = B::table();
			foreach ($senders as $rows) {
				foreach ($rows as $row) {
					$table->addRow(...$row);
				}
			}
			$window->add(B::section($receiver)->add($table));
		}
		$window->add($this->renderMarkupWarning($routes));
		if (!isset($all)) {
			$window->add(B::footer(B::format(
				'This view does not include system messages. Use {all} or {list} to see them.',
				all: B::cmd('route all'),
				list: B::cmd('route list'),
			)));
		}
		$context->reply($window->asDocument());
	}

	/** Show the current colors for all sources and routes */
	#[NCA\HandlesCommand('route')]
	public function routeListColorConfigCommand(
		CmdContext $context,
		#[Str('color')] string $action
	): void {
		$colors = $this->messageHub::$colors;
		if ($colors->isEmpty()) {
			$context->reply(B::text('No colors have been defined yet.'));
			return;
		}
		$table = B::table()->addHeaderRow('Route', 'Tag', 'Text');
		foreach ($colors as $color) {
			$id = $color->hop;
			if (isset($color->where)) {
				$id .= " -> {$color->where}";
			}
			if (isset($color->via)) {
				$id .= " via {$color->via}";
			}
			$table->addRow(
				self::hopName($color->hop, $color->where, $color->via),
				self::colorCell($color->tag_color, "route color tag rem {$id}", "route color tag pick {$id}"),
				self::colorCell($color->text_color, "route color text rem {$id}", "route color text pick {$id}"),
			);
		}
		$context->reply(
			B::window('Routing colors (' . count($colors) . ')')->add(
				B::section('Color definitions')->add($table),
				B::section('Setting colors')->add(
					B::format(
						'You can specify colors for any of the types and names listed at {list}. '.
						"Types are 'system', 'aopriv', etc. and names are specific sub-parts of these, ".
						"like 'gsp' in 'system(gsp)'.",
						list: B::cmd('route list src'),
					),
					'Set the colors with',
					B::ul()
						->addItem(B::syntax('route color tag pick type(name)'))
						->addItem(B::syntax('route color text pick type(name)'))
						->addItem(B::syntax('route color text pick type(name) -> type(name)'))
						->addItem(B::syntax('route color text pick type(name) -> type(name) via type(name)')),
				),
			)->asDocument()
		);
	}

	/** Remove the tag or text color definition for a source or route */
	#[NCA\HandlesCommand('route')]
	public function routeTagColorRemCommand(
		CmdContext $context,
		#[Str('color')] string $action,
		HopColorType $type,
		#[Remove] string $subAction,
		PSource $tag,
		?PWhere $where,
		?PVia $via
	): void {
		$tag = $this->fixDiscordChannelName($tag());
		if (isset($where)) {
			$where = $this->fixDiscordChannelName($where());
		}

		/** @x-var ?string $where */
		if (isset($via)) {
			$via = $this->fixDiscordChannelName($via());
		}

		/** @x-var ?string $via */
		$color = $this->getHopColor($tag, $where??null, $via??null);
		$name = self::hopName($tag, $where ?? null, $via ?? null);
		$otherType = HopColorType::TextColor;
		if ($type === HopColorType::TextColor) {
			$otherType = HopColorType::TagColor;
		}
		if (!isset($color) || $color->getColor($type) === null) {
			$context->reply(B::formatError('No {type} color for {name} defined.', type: $type->value, name: $name));
			return;
		}
		if ($color->getColor($otherType) !== null) {
			$color->setColor($type, null);
			$this->db->update($color);
			$context->reply(B::formatSuccess('{type} color definition for {name} deleted.', type: ucfirst($type->value), name: $name));
			return;
		}
		$this->db->table(RouteHopColor::getTable())
			->delete($color->id);
		$this->messageHub->loadTagColor();
		$context->reply(B::formatSuccess('Color definition for {name} deleted.', name: $name));
	}

	/** Remove all color definitions for tags and texts */
	#[NCA\HandlesCommand('route')]
	#[NCA\Untestable]
	public function routeTagColorRemAllCommand(
		CmdContext $context,
		#[Str('color')] string $action,
		#[Str('remall')] string $subAction
	): void {
		$this->db->table(RouteHopColor::getTable())
			->truncate();
		$this->messageHub->loadTagColor();
		$context->reply(B::success('All route color definitions deleted.'));
	}

	/** Set the tag or text color for a source or route */
	#[NCA\HandlesCommand('route')]
	public function routeSetColorCommand(
		CmdContext $context,
		#[Str('color')] string $action,
		HopColorType $type,
		#[Str('set')] string $subAction,
		PSource $tag,
		?PWhere $where,
		?PVia $via,
		PColor $color
	): void {
		$tag = strtolower($this->fixDiscordChannelName($tag()));
		$where = isset($where)
			? strtolower($this->fixDiscordChannelName($where()))
			: null;
		$via = isset($via)
			? strtolower($this->fixDiscordChannelName($via()))
			: null;
		$name = self::hopName($tag, $where, $via);
		$color = $color->getCode();
		if (strlen($tag) > 50) {
			$context->reply(B::error('Your tag is longer than the supported 50 characters.'));
			return;
		}
		if (strlen($where??'') > 50) {
			$context->reply(B::error('Your destination is longer than the supported 50 characters.'));
			return;
		}
		if (strlen($via??'') > 50) {
			$context->reply(B::error('Your via hop is longer than the supported 50 characters.'));
			return;
		}
		$colorDef = $this->getHopColor($tag, $where, $via);
		$update = isset($colorDef);
		if (!isset($colorDef)) {
			$colorDef = new RouteHopColor(
				hop: $tag,
				where: $where,
				via: $via,
			);
		}
		$colorDef->setColor($type, $color);
		if ($update) {
			$this->db->update($colorDef);
		} else {
			$this->db->insert($colorDef);
			$this->messageHub->loadTagColor();
		}
		$context->reply(B::formatSuccess(
			'{type} color for {name} set to {color}.',
			type: ucfirst($type->value),
			name: $name,
			color: B::color("#{$color}", "#{$color}"),
		));
	}

	/** Pick the tag or text color for a source or route */
	#[NCA\HandlesCommand('route')]
	public function routePickColorCommand(
		CmdContext $context,
		#[Str('color')] string $action,
		HopColorType $type,
		#[Str('pick')] string $subAction,
		PSource $tag,
		?PWhere $where,
		?PVia $via
	): void {
		$tag = strtolower($this->fixDiscordChannelName($tag()));
		$where = isset($where)
			? strtolower($this->fixDiscordChannelName($where()))
			: null;
		$via = isset($via)
			? strtolower($this->fixDiscordChannelName($via()))
			: null;
		$id = $name = $tag;
		if (isset($where)) {
			$name .= " -> {$where}";
			$id .= " -> {$where}";
		}
		if (isset($via)) {
			$name .= " via {$via}";
			$id .= " via {$via}";
		}
		if (strlen($tag) > 50) {
			$context->reply(B::error('Your tag name is too long.'));
			return;
		}
		if (strlen($where??'') > 50) {
			$context->reply(B::error('Your destination is too long.'));
			return;
		}
		if (strlen($via??'') > 50) {
			$context->reply(B::error('Your via hop name is too long.'));
			return;
		}
		$colorList = ColorSettingHandler::getExampleColors();
		$choice = B::choice("route color {$type->value} set {$id}");
		foreach ($colorList as $color => $colorName) {
			$choice->addOption($color, B::format(
				'{example} ({name})',
				example: B::color($color, 'Example Text'),
				name: $colorName,
			));
		}
		$context->reply(
			B::window('Choose from colors (' . count($colorList) . ')')
				->add(B::section("Pick a {$type->value} color for {$name}")->add($choice))
				->asDocument()
		);
	}

	/** Show how the hops of a route are rendered */
	#[NCA\HandlesCommand('route')]
	public function routeListFormatCommand(
		CmdContext $context,
		#[Str('format')] string $action
	): void {
		$formats = Source::$format;
		if ($formats->isEmpty()) {
			$context->reply(B::text('No formats have been defined yet.'));
			return;
		}
		$table = B::table()->addHeaderRow('Hop', 'Render', 'Display');
		foreach ($formats as $format) {
			$switch = $format->render
				? B::cmd("route format render {$format->hop} false", 'disable')
				: B::cmd("route format render {$format->hop} true", 'enable');
			$table->addRow(
				B::format('<strong>{hop}</strong> [{clear}]', hop: $format->hop, clear: B::cmd("route format rem {$format->hop}", 'clear')),
				B::format('<strong>{render}</strong> [{switch}]', render: $format->render ? 'true' : 'false', switch: $switch),
				B::strong($format->format),
			);
		}
		$context->reply(
			B::window('Routing formats (' . count($formats) . ')')->add(
				B::section('Format definitions')->add($table),
				B::section('Setting formats')->add(
					B::format(
						'You can specify the format for any of the types and names listed at {list}. '.
						"Types are 'system', 'aopriv', etc. and names are specific sub-parts of these, ".
						"like 'gsp' in 'system(gsp)'.",
						list: B::cmd('route list src'),
					),
					'Set the format with',
					B::ul()
						->addItem(B::syntax('route format render type(name) false'))
						->addItem(B::syntax('route format display type(name) gsp:%s')),
				),
			)->asDocument()
		);
	}

	/** Reset the rendering of a hop to the default */
	#[NCA\HandlesCommand('route')]
	public function routeFormatClearCommand(
		CmdContext $context,
		#[Str('format')] string $action,
		#[Remove] string $subAction,
		PSource $hop
	): void {
		$hop = $this->fixDiscordChannelName($hop());
		if (!$this->clearHopFormat($hop)) {
			$context->reply(B::formatError('No format defined for <strong>{hop}</strong>.', hop: $hop));
			return;
		}
		$context->reply(B::formatSuccess('Format cleared for <strong>{hop}</strong>.', hop: $hop));
	}

	/** Reset the rendering of all hops to their default */
	#[NCA\HandlesCommand('route')]
	#[NCA\Untestable]
	public function routeFormatRemAllCommand(
		CmdContext $context,
		#[Str('format')] string $action,
		#[Str('remall')] string $subAction
	): void {
		$this->db->table(RouteHopFormat::getTable())->truncate();
		$this->messageHub->loadTagFormat();
		$context->reply(B::success('All route format definitions deleted.'));
	}

	/** Switch the displaying of a hop's name on or off */
	#[NCA\HandlesCommand('route')]
	public function routeFormatChangeRenderCommand(
		CmdContext $context,
		#[Str('format')] string $action,
		#[Str('render')] string $subAction,
		PSource $hop,
		bool $render
	): void {
		$hop = $this->fixDiscordChannelName($hop());
		if (strlen($hop) > 50) {
			$context->reply(self::tooLong('tag', $hop));
			return;
		}
		$this->setHopRender($hop, $render);
		$context->reply(B::success('Format saved.'));
	}

	/** Change the display text format of a hop's name */
	#[NCA\HandlesCommand('route')]
	public function routeFormatChangeDisplayCommand(
		CmdContext $context,
		#[Str('format')] string $action,
		#[Str('display')] string $subAction,
		PSource $hop,
		string $format
	): void {
		$hop = $this->fixDiscordChannelName($hop());
		if (strlen($hop) > 50) {
			$context->reply(self::tooLong('tag', $hop));
			return;
		}
		if (strlen($format) > 50) {
			$context->reply(self::tooLong('display format', $format));
			return;
		}
		try {
			$this->setHopDisplay($hop, $format);
		} catch (Exception $e) {
			$context->reply(B::error($e->getMessage()));
			return;
		}
		$context->reply(B::success('Display format saved.'));
	}

	/** Remove all routes. Do not use unless you know what you are doing */
	#[
		NCA\HandlesCommand('route'),
		NCA\Untestable,
	]
	public function routeRemAllCommand(
		CmdContext $context,
		#[Str('remall')] string $action
	): void {
		try {
			$numDeleted = $this->messageHub->deleteAllRoutes();
		} catch (Exception $e) {
			$context->reply(B::formatError('Unknown error clearing the routing table: {error}', error: $e->getMessage()));
			return;
		}
		$context->reply(B::formatSuccess('<strong>{count}</strong> routes deleted.', count: $numDeleted));
	}

	/** Turn on/off rendering of a specific hop */
	public function setHopRender(string $hop, bool $state): void {
		/** @var ?RouteHopFormat */
		$format = Source::$format->first(static fn (RouteHopFormat $x): bool => $x->hop === $hop);
		if (!isset($format)) {
			$format = new RouteHopFormat(
				hop: $hop,
				format: '%s',
			);
		}
		$format->render = $state;
		$this->db->upsert($format);
		$this->messageHub->loadTagFormat();
	}

	/** Define how to render a specific hop */
	public function setHopDisplay(string $hop, string $format): void {
		if (Safe::pregMatches('/%[^%]/', $format)) {
			$_ignore = sprintf($format, 'text');
		}
		$spec = Source::$format->first(static fn (RouteHopFormat $x): bool => $x->hop === $hop);

		if (!isset($spec)) {
			$spec = new RouteHopFormat(hop: $hop);
		}
		$spec->format = $format;
		$this->db->upsert($spec);
		$this->messageHub->loadTagFormat();
	}

	public function clearHopFormat(string $hop): bool {
		/** @var ?RouteHopFormat */
		$format = Source::$format->first(static fn (RouteHopFormat $x): bool => $x->hop === $hop);
		if (!isset($format)) {
			return false;
		}
		if ($this->db->table(RouteHopFormat::getTable())->delete($format->id) === 0) {
			return false;
		}
		$this->messageHub->loadTagFormat();
		return true;
	}

	public function getHopColor(string $hop, ?string $where=null, ?string $via=null): ?RouteHopColor {
		return $this->messageHub::$colors
			->first(static function (RouteHopColor $x) use ($hop, $where, $via): bool {
				if (isset($where) !== isset($x->where)) {
					return false;
				}
				if (isset($where) && strcasecmp($x->where??'', $where) !== 0) {
					return false;
				}
				if (isset($via) !== isset($x->via)) {
					return false;
				}
				if (isset($via) && strcasecmp($x->via??'', $via) !== 0) {
					return false;
				}
				return strcasecmp($x->hop, $hop) === 0;
			});
	}

	public function getRoute(\Stringable|string $id): ?Route {
		$route = $this->db->table(Route::getTable())
			->where('id', (string)$id)
			->firstObj(Route::class);
		if (!isset($route)) {
			return null;
		}
		$route->modifiers = $this->db->table(RouteModifier::getTable())
			->where('route_id', (string)$id)
			->orderBy('id')
			->asObjArr(RouteModifier::class);
		foreach ($route->modifiers as $modifier) {
			$modifier->arguments = $this->db->table(RouteModifierArgument::getTable())
				->where('route_modifier_id', $modifier->id)
				->orderBy('id')
				->asObjArr(RouteModifierArgument::class);
		}
		return $route;
	}

	public function getMsgRoute(UuidInterface|string $id): ?MessageRoute {
		$routes = $this->messageHub->getRoutes();
		foreach ($routes as $route) {
			if ((string)$route->getID() === (string)$id) {
				return $route;
			}
		}
		return null;
	}

	/**
	 * The explanation for routes marked as depending on formatting tags
	 *
	 * @param iterable<MessageRoute> $routes
	 *
	 * @return ?Content The explanation, or null if no route is affected
	 */
	public function renderMarkupWarning(iterable $routes): ?Content {
		foreach ($routes as $route) {
			if (MarkupDependentModifiers::affects($route)) {
				return B::footer(B::format(self::MARKUP_MARKER . ' {warning}', warning: MarkupDependentModifiers::WARNING));
			}
		}
		return null;
	}

	/** The route $route in a single line */
	public function renderRoute(MessageRoute $route): InlineContent {
		return B::format(
			'<strong>{from}</strong> {direction} <strong>{to}</strong>{details}',
			from: $route->getSource(),
			direction: $route->getTwoWay() ? '<->' : '->',
			to: $route->getDest(),
			details: $this->renderRouteDetails($route),
		);
	}

	/** Get the type (the part before the bracket) of an emitter */
	public function getEmitterType(MessageEmitter $emitter): string {
		$type = $emitter->getChannelName();
		$bracket = strpos($type, '(');
		if ($bracket === false) {
			return $type;
		}
		return substr($type, 0, $bracket);
	}

	/**
	 * A section with the names of an emitter group
	 *
	 * @param Collection<int,MessageEmitter> $values
	 */
	public function renderEmitterGroup(Collection $values, string $group): Content {
		if ($group === Source::LOG) {
			// Log group is sorted by severity, descending
			$values = $values->uasort(static function (MessageEmitter $e1, MessageEmitter $e2): int {
				return self::logLevel($e2) <=> self::logLevel($e1);
			});
		}
		$names = $values->map(static function (MessageEmitter $emitter): string {
			$name = $emitter->getChannelName();
			if ($emitter instanceof DiscordChannel && !Safe::pregMatches('/^[[:graph:]]+$/s', $name)) {
				$name .= ' or discordpriv(' . $emitter->getChannelID() . ')';
			}
			return $name;
		})->toList();
		return B::section($group)->add(B::join($names, separator: B::br()));
	}

	protected function fixDiscordChannelName(string $name): string {
		if (!count($matches = Safe::pregMatch("/^discordpriv\((\d+?)\)$/", $name))) {
			return str_replace(['&lt;', '&gt;'], ['<', '>'], $name);
		}
		$emitters = $this->messageHub->getEmitters();
		foreach ($emitters as $emitter) {
			if ($emitter instanceof DiscordChannel
				&& ($emitter->getChannelID() === $matches[1])) {
				return $emitter->getChannelName();
			}
		}
		return $name;
	}

	/** The error that there is no route $id */
	private static function noSuchRoute(UuidInterface|string $id): InlineContent {
		return B::formatError('No route <kbd>{id}</kbd> found.', id: (string)$id);
	}

	/** The route as "source -> destination", for titles and messages */
	private static function routeName(MessageRoute $route): string {
		$direction = $route->getTwoWay() ? '<->' : '->';
		return "{$route->getSource()} {$direction} {$route->getDest()}";
	}

	/** The [delete] and [mute]/[unmute] links of a route */
	private static function routeLinks(MessageRoute $route): InlineContent {
		$id = (string)$route->getID();
		$disabledUntil = $route->getDisabled();
		$mute = (isset($disabledUntil) && $disabledUntil > time())
			? B::cmd("route mute {$id} off", 'unmute')
			: B::cmd("route mute {$id}", 'mute');
		return B::format('[{delete}] [{mute}]', delete: B::cmd("route del {$id}", 'delete'), mute: $mute);
	}

	/** The modifiers of a route, its markup warning and how long it is muted, each with a leading space */
	private function renderRouteDetails(MessageRoute $route): InlineContent {
		$parts = [];
		foreach ($route->renderModifierLinks() as $modifier) {
			$parts []= B::text(' ', $modifier);
		}
		if (MarkupDependentModifiers::affects($route)) {
			$parts []= B::format(' ' . self::MARKUP_MARKER);
		}
		$disabledUntil = $route->getDisabled();
		if (isset($disabledUntil) && $disabledUntil > time()) {
			$parts []= B::format(' (<red>muted for {duration}</red>)', duration: B::duration($disabledUntil - time()));
		}
		return B::join($parts, separator: '');
	}

	/** A text with line breaks */
	private static function lines(string $text): InlineContent {
		return B::join(explode("\n", trim($text)), separator: B::br());
	}

	/**
	 * A window with the emitters grouped by type
	 *
	 * @param Collection<string,MessageEmitter> $emitters
	 */
	private function renderEmitters(string $title, Collection $emitters): Content {
		$window = B::window($title);
		foreach ($emitters->groupByString($this->getEmitterType(...)) as $group => $values) {
			$window->add(B::pagebreak(), $this->renderEmitterGroup($values, $group));
		}
		return $window->asDocument();
	}

	/** The name of a hop, with its destination and the hop it came via */
	private static function hopName(string $hop, ?string $where, ?string $via): InlineContent {
		return B::format(
			'<strong>{hop}</strong>{where}{via}',
			hop: $hop,
			where: isset($where) ? B::format(' -> <strong>{where}</strong>', where: $where) : null,
			via: isset($via) ? B::format(' via <strong>{via}</strong>', via: $via) : null,
		);
	}

	/** A colour in its colour with links to change and clear it, or "<unset>" with a link to pick one */
	private static function colorCell(?string $color, string $remCommand, string $pickCommand): InlineContent {
		if (!isset($color)) {
			return B::format('{unset} [{pick}]', unset: B::grey('<unset>'), pick: B::cmd($pickCommand, 'pick'));
		}
		return B::format(
			'{color} [{pick}] [{clear}]',
			color: B::color("#{$color}", "#{$color}"),
			pick: B::cmd($pickCommand, 'pick'),
			clear: B::cmd($remCommand, 'clear'),
		);
	}

	/** The error that a $what is longer than 50 characters */
	private static function tooLong(string $what, string $value): InlineContent {
		return B::formatError(
			'Your {what} <kbd>{value}</kbd> is longer than the supported 50 characters.',
			what: $what,
			value: $value,
		);
	}

	/** The log level of a log emitter like "logs(warning)", or 0 */
	private static function logLevel(MessageEmitter $emitter): int {
		if (!count($matches = Safe::pregMatch("/\((.+)\)$/", $emitter->getChannelName()))) {
			return 0;
		}
		try {
			/**
			 * @psalm-suppress ArgumentTypeCoercion
			 *
			 * @phpstan-ignore-next-line
			 */
			return Logger::toMonologLevel($matches[1]);
		} catch (Exception) {
			return 0;
		}
	}
}
