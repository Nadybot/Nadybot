<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	Exceptions\UserException,
	MessageHub,
	ModuleInstance,
	ParamClass\PUuid,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	Types\AccessLevel
};
use Nadybot\Core\Modules\MESSAGES\MessageHubController;
use Nadybot\Modules\PVP_MODULE\{
	Attributes\Argument,
	FeedMessage\SiteUpdate,
	Handlers\Base,
};
use ReflectionClass;
use Throwable;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'nw track',
		alias: 'towertrack',
		description: 'Track tower sites',
		accessLevel: AccessLevel::Member,
	),
]
class SiteTrackerController extends ModuleInstance {
	public const array EVENTS = [
		'gas-change',
		'site-hot',
		'site-cold',
		'site-planted',
		'site-destroyed',
		'tower-attack',
		'tower-outcome',
		'tower-planted',
		'tower-destroyed',
	];

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private NotumWarsController $nwCtrl;

	#[NCA\Inject]
	private MessageHub $msgHub;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private MessageHubController $msgHubCtrl;

	/** @var array<string,TrackerEntry> */
	private array $trackers = [];

	/**
	 * @var array<string,string>
	 *
	 * @psalm-var array<string,class-string>
	 */
	private array $handlers = [];

	/**
	 * Register an argument handler
	 *
	 * @psalm-param class-string $className
	 */
	public function registerHandler(string $className, string ...$names): void {
		foreach ($names as $name) {
			$this->handlers[$name] = $className;
		}
	}

	/** Check if a given site is currently tracked */
	public function isTracked(SiteUpdate $site, string $event): bool {
		foreach ($this->trackers as $tracker) {
			if ($tracker->matches($site, $event)) {
				return true;
			}
		}
		return false;
	}

	/** Fire the $event for all matching trackers */
	public function fireEvent(RoutableMessage $msg, SiteUpdate $site, string $event): void {
		foreach ($this->trackers as $tracker) {
			if (!$tracker->matches($site, $event)) {
				continue;
			}
			$ignoreEvent = (new Collection($tracker->events))->filter(
				static fn (string $eventPattern): bool => fnmatch($eventPattern, $event, \FNM_CASEFOLD)
			)->isEmpty();
			if ($ignoreEvent) {
				continue;
			}
			$msg->prependPath(Source::fromChannel($tracker->getChannelName()));
			$this->msgHub->handle($msg);
		}
	}

	#[NCA\Setup]
	public function setup(): void {
		foreach (get_declared_classes() as $class) {
			if (!is_a($class, Base::class, true)) {
				continue;
			}
			$refClass = new ReflectionClass($class);
			foreach ($refClass->getAttributes(Argument::class) as $attr) {
				$handler = $attr->newInstance();
				$this->registerHandler($class, ...$handler->names);
			}
		}

		$this->trackers = $this->db->table(TrackerEntry::getTable())
			->asObj(TrackerEntry::class)
			->reduce(
				/**
				 * @param array<string,TrackerEntry> $result
				 *
				 * @return array<string,TrackerEntry>
				 */
				function (array $result, TrackerEntry $entry): array {
					try {
						$parsed = $this->parseExpression($entry->expression);
					} catch (Throwable) {
						return $result;
					}
					$entry->handlers = $parsed->handlers;
					$result[$entry->id->toString()] = $entry;
					$this->msgHub->registerMessageEmitter($entry);
					return $result;
				},
				[],
			);
	}

	/**
	 * Track sites based on one or more criteria
	 * &lt;expression&gt; is a combination of 1 or more patterns and 0 or more events.
	 * Check the <cmd label="list of patterns">nw track patterns</cmd> and the <cmd label="list of events">nw track events</cmd> for details.
	 *
	 * Note: All given patterns have to match, so using the same pattern twice
	 * will most likely give an empty result.
	 */
	#[NCA\HandlesCommand('nw track')]
	#[NCA\Help\Example(
		command: 'nw track add faction=omni max_towers=1',
		description: 'Track all sites owned by omni-orgs with only a CT'
	)]
	#[NCA\Help\Example(
		command: 'nw track add pf=MORT faction=neutral ql=32-52',
		description: 'Track all sites in Mort owned by neutral orgs, where '.
			'the CT has a QL between 32 and 52'
	)]
	public function addTowerTracker(
		CmdContext $context,
		#[Str('track', 'tracker')] string $action,
		#[Str('add')] string $subAction,
		string $expression
	): void {
		$entry = $this->parseExpression($expression);
		$entry->created_by = $context->char->name;
		$this->db->insert($entry);
		$this->msgHub->registerMessageEmitter($entry);
		$this->trackers[$entry->id->toString()] = $entry;
		$numMatches = $this->countMatches($entry);
		$channel = $entry->getChannelName();
		$details = null;
		if (!$this->msgHub->hasRouteFor($channel)) {
			$routes = B::ul()->addItem(self::routeHint("route add {$channel} -> aopriv", "To display them in the bot's private channel", true));
			if (isset($this->config->orgId)) {
				$routes->addItem(self::routeHint("route add {$channel} -> aoorg", 'To display them in the guild channel', true));
			}
			$routes->addItem(self::routeHint("route add {$channel} -> discordpriv(foo)", "To display them in the Discord-channel 'foo'.", false));
			$window = B::window('How to configure routing for a tower tracker')->add(
				B::p(
					'To be able to see the events that your tracker generates, you need to create a route from ',
					B::strong($channel),
					" to where you'd like to see the notifications:",
				),
				$routes,
			);
			$details = B::text(
				' You need to add a route in order to see the events this tracker generates [',
				$window->link('see how'),
				']',
			);
		}
		$context->reply(B::document(B::p(
			B::success("Tracker #{$entry->id} installed successfully, matching {$numMatches} sites."),
			$details,
		)));
	}

	/** Delete a site trackers */
	#[NCA\HandlesCommand('nw track')]
	public function delTowerTracker(
		CmdContext $context,
		#[Str('track', 'tracker')] string $action,
		#[Remove] string $subAction,
		PUuid $id,
	): void {
		$id = $id();
		$tracker = $this->trackers[$id] ?? null;
		if (!isset($tracker)) {
			$context->reply(B::formatError('No tracker <kbd>{id}</kbd> found.', id: $id));
			return;
		}
		$this->db->table(TrackerEntry::getTable())->delete($id);
		$this->msgHub->unregisterMessageEmitter($tracker->getChannelName());
		$routes = $this->msgHub->getRoutes();
		foreach ($routes as $route) {
			if ($route->getSource() === $tracker->getChannelName()) {
				$this->msgHubCtrl->routeDel($context, $subAction, new PUuid($route->getID()->toString()));
			}
		}
		unset($this->trackers[$id]);
		$context->reply(B::formatSuccess('Tracker <strong>{id}</strong> successfully removed.', id: $id));
	}

	/** Show all currently setup site trackers */
	#[NCA\HandlesCommand('nw track')]
	public function listTowerTracker(
		CmdContext $context,
		#[Str('track', 'tracker')] string $action,
		#[Str('list')] ?string $subAction,
	): void {
		if (!count($this->trackers)) {
			$context->reply(B::text('No registered trackers.'));
			return;
		}
		$blocks = [];
		foreach ($this->trackers as $tracker) {
			$blocks []= $this->renderTracker($tracker);
		}
		$context->reply(B::window('Registered trackers (' . count($this->trackers) . ')')->add(...$blocks)->asDocument());
	}

	/** Show all sites matched by a site tracker */
	#[NCA\HandlesCommand('nw track')]
	public function showTowerTrackerMatches(
		CmdContext $context,
		#[Str('track', 'tracker')] string $action,
		#[Str('show', 'view')] string $subAction,
		PUuid $id,
	): void {
		$id = $id();
		$tracker = $this->trackers[$id] ?? null;
		if (!isset($tracker)) {
			$context->reply(B::formatError('No tracker <kbd>{id}</kbd> found.', id: $id));
			return;
		}

		$sites = $this->nwCtrl->getEnabledSites()
			->filter(static fn (SiteUpdate $site): bool => $tracker->matches($site))
			->sortBy('site_id')
			->sortBy('playfield_id');
		$expression = Safe::pregReplace('/\s+'.implode('\s+', array_map('preg_quote', $tracker->events)).'$/', '', $tracker->expression);
		$context->reply(
			B::window("Sites matching tracker '{$expression}' (" . $sites->count() . ')')
				->add(...$this->nwCtrl->renderHotSites(null, ...$sites->toArray()))
				->asDocument()
		);
	}

	/** Show all available site tracker patterns */
	#[NCA\HandlesCommand('nw track')]
	public function showTowerTrackerPatterns(
		CmdContext $context,
		#[Str('track', 'tracker')] string $action,
		#[Str('pattern', 'patterns')] string $subAction,
	): void {
		/** @psalm-var list<class-string> */
		$classes = array_unique(array_values($this->handlers));
		$blocks = [];
		foreach ($classes as $class) {
			$refClass = new ReflectionClass($class);
			foreach ($refClass->getAttributes(Argument::class) as $attr) {
				$spec = $attr->newInstance();
				$name = $spec->names[0];
				$fields = B::dl()
					->addField('Aliases', (count($spec->names) > 1) ? self::strongList(array_slice($spec->names, 1)) : null)
					->addField('Examples', count($spec->examples) ? self::strongList(array_map(
						static fn (string $example): string => "{$name}={$example}",
						$spec->examples,
					)) : null)
					->addField('Type', B::strong($spec->type));
				$blocks []= B::section($name, $fields, B::p(B::i(Safe::pregReplace('/\s*\n\s*/', ' ', $spec->description))));
			}
		}
		$intro = B::p(
			'The following is a list of patterns you can use to limit the scope of your site trackers. ',
			'Your trackers can use any number of patterns, separated by space. ',
			'Unless you specify the events you want to receive, you will receive ',
			B::i('all'),
			' events for the matching tower sites. See ',
			B::cmd('nw track events'),
			" for a list of events to use in '",
			B::strong(B::symbol(), 'nw track add'),
			"'.",
		);
		$context->reply(
			B::window('Available patterns (' . count($blocks) . ')')
				->add($intro, ...$blocks)
				->asDocument()
		);
	}

	/** Show all available site tracker events */
	#[NCA\HandlesCommand('nw track')]
	public function showTowerTrackerEvents(
		CmdContext $context,
		#[Str('track', 'tracker')] string $action,
		#[Str('event', 'events')] string $subAction,
	): void {
		$events = B::ul();
		foreach (self::EVENTS as $event) {
			$events->addItem($event);
		}
		$intro = B::p(
			"If you're setting up a site tracker, you can limit the type of events you want to receive ",
			'for the matching sites. For example, you might be interested in all events for your ',
			"own org's sites, but only in attacks for the sites of other orgs in your alliance. ",
			"Events can always use wildcard-operators, so '",
			B::strong('site-*'),
			"' will match site-planted, site-destroyed, site-hot, and site-cold. ",
			'You can also give multiple events, just as you need it.',
		);
		$context->reply(
			B::window('Available events (' . count(self::EVENTS) . ')')
				->add($intro, B::section('Available site tracker events', $events))
				->asDocument()
		);
	}

	private function renderTracker(TrackerEntry $tracker): Content {
		$expression = Safe::pregReplace('/\s+'.implode('\s+', array_map('preg_quote', $tracker->events)).'$/', '', $tracker->expression);
		$fields = B::dl()
			->addField('ID', B::text(B::strong($tracker->id), ' [', B::cmd("nw track rm {$tracker->id}", 'delete'), ']'))
			->addField('Created', B::text(B::strong(B::datetime($tracker->created_on)), ' by ', B::strong($tracker->created_by)))
			->addField('Events', self::strongList($tracker->events))
			->addField('Matches', B::text(
				B::strong($this->countMatches($tracker)),
				' sites [',
				B::cmd("nw track show {$tracker->id}", 'show'),
				']',
			));
		if (!$this->msgHub->hasRouteFor($tracker->getChannelName())) {
			return B::section($expression, $fields, B::p(B::red('No message route for this tracker')));
		}
		$receivers = $this->msgHub->getReceiversFor($tracker->getChannelName());
		if (count($receivers) > 0) {
			$fields->addField('Routed to', B::join(array_map(B::strong(...), $receivers), ', ', ' and '));
		}
		return B::section($expression, $fields);
	}

	/**
	 * The given values, each emphasized, separated by commas
	 *
	 * @param array<string> $values
	 */
	private static function strongList(array $values): InlineContent {
		return B::join(array_map(static fn (string $value): InlineContent => B::strong($value), array_values($values)), ', ');
	}

	/** One way to route the tracker's events: the command, a link to run it if possible, and what it does */
	private static function routeHint(string $command, string $description, bool $runnable): InlineContent {
		return B::text(
			B::strong(B::symbol(), $command),
			$runnable ? B::text(' [', B::cmd($command, 'do it'), ']') : null,
			B::br(),
			B::i($description),
		);
	}

	private function countMatches(TrackerEntry $entry): int {
		return $this->nwCtrl->getEnabledSites()
			->filter(static fn (SiteUpdate $site): bool => $entry->matches($site))
			->count();
	}

	private function parseExpression(string $expression): TrackerEntry {
		$parser = new TrackerArgumentParser();
		$config = $parser->parse($expression);
		if (!count($config->events)) {
			$config->events = ['*'];
		}
		foreach ($config->events as $eventPattern) {
			$unknownEvent = (new Collection(self::EVENTS))->filter(
				static fn (string $event): bool => fnmatch($eventPattern, $event, \FNM_CASEFOLD)
			)->isEmpty();
			if ($unknownEvent) {
				throw new UserException(B::format('There is no event <kbd>{event}</kbd>.', event: $eventPattern));
			}
		}
		$handlers = [];
		foreach ($config->arguments as $argument) {
			$argument->name = strtolower($argument->name);
			$className = $this->handlers[$argument->name] ?? null;
			if (!isset($className)) {
				throw new UserException(B::format('There is no filter for <kbd>{name}</kbd>.', name: $argument->name));
			}
			if (is_subclass_of($className, Base::class)) {
				/** @var class-string<Base> $className */
				try {
					$handlers []= new $className($argument->value);
				} catch (UserException $e) {
					throw $e;
				} catch (Throwable $e) {
					throw new UserException(B::format('<kbd>{value}</kbd> is not a valid value for {name}.', value: $argument->value, name: $argument->name), 0, $e);
				}
			}
		}
		$entry = new TrackerEntry(
			expression: $expression,
			events: $config->events,
			handlers: $handlers,
			created_by: $this->config->main->character,
		);
		return $entry;
	}
}
