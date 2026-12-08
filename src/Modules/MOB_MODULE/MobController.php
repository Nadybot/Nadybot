<?php declare(strict_types=1);

namespace Nadybot\Modules\MOB_MODULE;

use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\{SectionBuilder, WindowBuilder};
use EventSauce\ObjectHydrator\UnableToHydrateObject;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	Config\BotConfig,
	Events\ConnectEvent,
	Hydrator,
	Markup,
	MessageHub,
	ModuleInstance,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\Dimension,
};
use Nadybot\Modules\WHEREIS_MODULE\{Whereis, WhereisController};
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Safe\Exceptions\JsonException;

#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\EmitsMessages('mobs', '*'),
	NCA\DefineCommand(
		command: 'prisoners',
		alias: ['pris'],
		description: 'Get the status of all escaped prisoners',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'hags',
		description: 'Get the status of all Biodome hags',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'dreads',
		description: 'Get the status of all Dreadlochs bosses',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'ljotur',
		description: 'Get the status of Ljotur the Lunatic',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'otacustes',
		alias: ['ota'],
		description: 'Get the status of Otacustes',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'jack',
		alias: ['legchopper'],
		description: 'Get the status of Jack "Leg-chopper" Menendez and his clones',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'reck',
		description: 'Get the status of mobs in The Reck',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'hollowisland',
		alias: ['hollow', 'hi'],
		description: 'Get the status of Hollow Island',
		accessLevel: AccessLevel::Guest,
	),
]
class MobController extends ModuleInstance {
	public const string MOB_API = 'https://mobs.aobots.org/api/';

	/** @var array<string,array<string,Mob>> */
	public array $mobs = [];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private WhereisController $whereisCtrl;

	#[NCA\Inject]
	private MessageHub $msgHub;

	/** Load all mobs from the API */
	#[NCA\HandlesEvent]
	public function initMobsFromApi(?ConnectEvent $event=null): void {
		if ($this->config->main->dimension !== Dimension::RK5->value) {
			return;
		}
		$client = $this->builder->build();

		$response = $client->request(new Request(self::MOB_API));
		if ($response->getStatus() !== 200) {
			$this->logger->error('Error calling the mob-api: HTTP-code {code}', [
				'code' => $response->getStatus(),
			]);
			return;
		}
		$body = $response->getBody()->buffer();

		try {
			$json = Safe::jsonDecode(
				$body,
				Type\dict(
					Type\string(),
					Type\vec(
						Type\dict(Type\string(), Type\mixed())
					)
				)
			);

			$this->mobs = [];
			foreach ($json as $type => $entries) {
				$this->mobs[$type] = [];

				$mobs = Hydrator::hydrateObjects(Mob::class, $entries)->getIterator();
				foreach ($mobs as $mob) {
					$this->mobs[$type][$mob->key] = $mob;
				}
			}
		} catch (JsonException $e) {
			$this->logger->error('Invalid mob-data received: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		} catch (UnableToHydrateObject | Type\Exception\AssertException $e) {
			$this->logger->error('Unable to parse mob-api: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		}
	}

	/** Load the data for a single mob from the API */
	public function loadMobFromApi(string $type, string $key): void {
		if ($this->config->main->dimension !== Dimension::RK5->value) {
			return;
		}
		$client = $this->builder->build();

		$response = $client->request(new Request(self::MOB_API . $type));
		if ($response->getStatus() !== 200) {
			$this->logger->error('Error calling the mob-api: HTTP-code {code}', [
				'code' => $response->getStatus(),
			]);
			return;
		}
		$body = $response->getBody()->buffer();

		try {
			$json = Safe::jsonDecode(
				$body,
				Type\dict(Type\string(), Type\vec(Type\dict(Type\string(), Type\mixed())))
			);
			foreach ($json as $entry) {
				$mobs = Hydrator::hydrateObjects(Mob::class, $entry)->getIterator();

				foreach ($mobs as $mob) {
					if ($mob->key === $key) {
						$this->mobs[$type] ??= [];
						$this->mobs[$type][$key] = $mob;
					}
				}
			}
		} catch (JsonException $e) {
			$this->logger->error('Invalid mob-data received: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		} catch (UnableToHydrateObject $e) {
			$this->logger->error('Unable to parse mob-api: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		}
	}

	/** Announce when a mob gets attacked as mob(&lt;type&gt;-&lt;key&gt;-attacked) */
	#[NCA\HandlesEvent]
	public function announceMobAttacked(MobAttackedEvent $event): void {
		$mob = $event->mob;
		$msg = B::format(
			'<strong>{name}</strong> is being attacked in {where}.',
			name: $mob->name,
			where: self::locationLink($mob),
		);
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->prependPath(new Source('mobs', "{$mob->type}-{$mob->key}-attacked"));
		$this->msgHub->handle($rMsg);
	}

	/** Announce when a new mob spawns as mob(&lt;type&gt;-&lt;key&gt;-spawn) */
	#[NCA\HandlesEvent]
	public function announceMobSpawn(MobSpawnEvent $event): void {
		$mob = $event->mob;
		$msg = B::format(
			'<strong>{name}</strong> has spawned in {where}.',
			name: $mob->name,
			where: self::locationLink($mob),
		);
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->prependPath(new Source('mobs', "{$mob->type}-{$mob->key}-spawn"));
		$this->msgHub->handle($rMsg);
	}

	/** Announce when a mob gets killed as mob(&lt;type&gt;-&lt;key&gt;-death) */
	#[NCA\HandlesEvent]
	public function announceMobDeath(MobDeathEvent $event): void {
		$mob = $event->mob;
		$msg = B::text(
			B::format(
				'<strong>{name}</strong> was killed in {where}.',
				name: $mob->name,
				where: self::locationLink($mob),
			),
			isset($mob->respawn_timer)
				? B::format(' Respawn will be in {time}.', time: B::duration($mob->respawn_timer))
				: null,
		);
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->prependPath(new Source('mobs', "{$mob->type}-{$mob->key}-death"));
		$this->msgHub->handle($rMsg);
	}

	#[
		NCA\HandlesCommand('prisoners'),
		NCA\Help\Group('mobs'),
	]
	/** Show which of the prisoners in Milky Way is up or down */
	public function showPrisonersCommand(CmdContext $context): void {
		/** @var Collection<int,Mob> */
		$mobs = (new Collection(array_values($this->mobs[Mob::T_PRISONER]??[])))
			->sortBy('name');
		if ($mobs->isEmpty()) {
			$context->reply(B::formatError('There is currently no data for any prisoner. Maybe the API is down.'));
			return;
		}
		$context->reply($this->mobsWindow("Status of all prisoners ({$mobs->count()})", $mobs)->asDocument());
	}

	#[
		NCA\HandlesCommand('hags'),
		NCA\Help\Group('mobs'),
	]
	/** Show which Biodome hag is up or down */
	public function showHagsCommand(
		CmdContext $context,
		#[NCA\Parameter\StrChoice('clan', 'omni')] ?string $type
	): void {
		/**
		 * @var Collection<string,Collection<int,Mob>>
		 *
		 * @phpstan-ignore-next-line
		 */
		$factions = (new Collection(array_values($this->mobs[Mob::T_HAG]??[])))
			->sortBy('name')
			->groupByString(static function (Mob $mob): string {
				return explode('-', $mob->key)[0];
			});

		if (isset($type)) {
			/** @var Collection<string,Collection<int,Mob>> */
			$factions = new Collection([$type => $factions->get($type)]);
			if ($factions->get($type, new Collection())->isEmpty()) {
				$context->reply(B::formatError('There is currently no data for any {type} hags. Maybe the API is down.', type: $type));
				return;
			}
		} elseif ($factions->isEmpty()) {
			$context->reply(B::formatError('There is currently no data for any hags. Maybe the API is down.'));
			return;
		}

		$links = $factions->map(
			/** @param Collection<int,Mob> $hags */
			fn (Collection $hags, string $faction): InlineContent => $this->mobsWindow(ucfirst($faction) . " hags ({$hags->count()})", $hags)->link()
		);
		$context->reply(B::text('Status of all ', B::join($links->toArray(), ' and '), '.'));
	}

	#[
		NCA\HandlesCommand('dreads'),
		NCA\Help\Group('mobs'),
	]
	/** Show which Dreadloch mob is up or down */
	public function showDreadsCommand(
		CmdContext $context,
		#[NCA\Parameter\StrChoice('clan', 'omni')] ?string $type
	): void {
		$sides = [
			'pthunder' => 'omni',
			'woon' => 'omni',
			'moxy' => 'omni',
			'frc-191' => 'omni',
			'pax' => 'omni',
			'crux' => 'clan',
			'sleek' => 'clan',
			'swan' => 'clan',
			'deko' => 'clan',
			'cthunder' => 'clan',
		];

		/**
		 * @var Collection<string,Collection<int,Mob>>
		 *
		 * @phpstan-ignore-next-line
		 */
		$factions = (new Collection(array_values($this->mobs[Mob::T_DREAD]??[])))
			->sortBy('name')
			->groupByString(static function (Mob $mob) use ($sides): string {
				return $sides[$mob->key] ?? 'unknown';
			});
		if (isset($type)) {
			/** @var Collection<string,Collection<int,Mob>> */
			$factions = new Collection([$type => $factions->get($type)]);
			if ($factions->get($type, new Collection())->isEmpty()) {
				$context->reply(B::formatError('There is currently no data for any {type} Dreadloch camp. Maybe the API is down.', type: $type));
				return;
			}
		} elseif ($factions->isEmpty()) {
			$context->reply(B::formatError('There is currently no data for any Dreadloch camp. Maybe the API is down.'));
			return;
		}
		$links = $factions->map(
			/** @param Collection<int,Mob> $dreads */
			fn (Collection $dreads, string $faction): InlineContent => $this->mobsWindow(ucfirst($faction) . " Dreadloch camps ({$dreads->count()})", $dreads)->link()
		);
		$context->reply(B::text('Status of all ', B::join($links->toArray(), ' and '), '.'));
	}

	#[
		NCA\HandlesCommand('jack'),
		NCA\Help\Group('mobs'),
	]
	/** Show which of Jack's clones is currently up */
	public function showLegchopperCommand(CmdContext $context): void {
		/** @var Collection<int,Mob> */
		$mobs = (new Collection(array_values($this->mobs[Mob::T_LEGCHOPPER]??[])))
			->sortBy('name')
			->uasort(static function (Mob $a, Mob $b): int {
				return $a->key === 'jack'
					? -1
					: ($b->key === 'jack' ? 1 : 0);
			});
		if ($mobs->isEmpty()) {
			$context->reply(B::formatError('There is currently no data for Jack Legchopper or his clones. Maybe the API is down.'));
			return;
		}
		$context->reply($this->mobsWindow("Status of Jack and his clones ({$mobs->count()})", $mobs)->asDocument());
	}

	#[
		NCA\HandlesCommand('ljotur'),
		NCA\Help\Group('mobs'),
	]
	/** Show whether Ljotur the Lunatic, or one of his placeholders are up */
	public function showLjoturCommand(CmdContext $context): void {
		$this->showUniqueCommand($context, 'ljotur', 'Ljtur the Lunatic');
	}

	#[
		NCA\HandlesCommand('otacustes'),
		NCA\Help\Group('mobs'),
	]
	/** Show whether Otacustes, or one of his placeholders are up */
	public function showOtacustesCommand(CmdContext $context): void {
		$this->showUniqueCommand($context, 'otacustes', 'Otacustes');
	}

	#[
		NCA\HandlesCommand('reck'),
		NCA\Help\Group('mobs'),
	]
	/** Show status of mobs in The Reck */
	public function showReckCommand(CmdContext $context): void {
		/** @var Collection<int,Mob> */
		$mobs = (new Collection(array_values($this->mobs[Mob::T_RECK]??[])))
			->sortBy('name');
		if ($mobs->isEmpty()) {
			$context->reply(B::formatError('There is currently no data for mobs in The Reck. Maybe the API is down.'));
			return;
		}
		$context->reply($this->mobsWindow("Status of mobs in The Reck ({$mobs->count()})", $mobs)->asDocument());
	}

	#[
		NCA\HandlesCommand('hollowisland'),
		NCA\Help\Group('mobs'),
	]
	/** Show the current status of Hollow Island */
	public function showHollowIslandCommand(CmdContext $context): void {
		/** @var Collection<int,Mob> */
		$mobs = new Collection(array_values($this->mobs[Mob::T_HI]??[]));
		if ($mobs->isEmpty()) {
			$context->reply(B::formatError('There is currently no data for Hollow Island. Maybe the API is down.'));
			return;
		}

		$mobs = $mobs->keyByUsing(static fn (Mob $mob): string => $mob->key)->toArray();

		$window = B::window('Hollow Island')->add(B::section(
			B::text('Hollow Island [', B::waypoint(2_250, 650, 605, '2250x650 BF'), ']'),
			B::p((new HollowIsland($mobs))->renderStatus(time())),
		));
		$context->reply($window->asDocument());
	}

	public function showUniqueCommand(CmdContext $context, string $key, string $name): void {
		/** @var ?Mob */
		$mob = (new Collection(array_values($this->mobs[Mob::T_UNIQUES]??[])))
			->where('key', $key)
			->first();
		if (!isset($mob)) {
			$context->reply(B::formatError('There is currently no data for {name}. Maybe the API is down.', name: $name));
			return;
		}
		$window = B::window($mob->name)->add($this->renderMob($mob));
		$context->reply(B::text($window->link(), ': ', $mob->renderStatus(time())));
	}

	/**
	 * A window with every mob as a section
	 *
	 * @param iterable<Mob> $mobs
	 */
	private function mobsWindow(string $title, iterable $mobs): WindowBuilder {
		$window = B::window($title);
		foreach ($mobs as $mob) {
			$window->add(B::pagebreak(), $this->renderMob($mob));
		}
		return $window;
	}

	private function renderMob(Mob $mob): SectionBuilder {
		/** @var string */
		$basename = Safe::pregReplace("/\s+\(placeholder\)/i", '', $mob->name);
		$whereis = $this->whereisCtrl->getByName($basename);
		if ($whereis->count() === 1) {
			/** @var Whereis */
			$whereMob = $whereis->firstOrFail();
			$mob->x = $whereMob->xcoord;
			$mob->y = $whereMob->ycoord;
		}
		return B::section(
			B::text($mob->name, ' [', self::waypoint($mob), '] - ', B::i("{$mob->type}-{$mob->key}")),
			B::p($mob->renderStatus(time())),
		);
	}

	/** A waypoint link to the mob, e.g. "1234x567 MW" */
	private static function waypoint(Mob $mob): InlineContent {
		return B::waypoint(
			$mob->x,
			$mob->y,
			$mob->playfield->value,
			"{$mob->x}x{$mob->y} {$mob->playfield->short()}",
		);
	}

	/**
	 * The playfield as a link to a window with the mob's waypoint
	 *
	 * The game only follows waypoint links in windows, not in the chat.
	 */
	private static function locationLink(Mob $mob): InlineContent {
		return B::window("{$mob->name} waypoint")
			->add(B::p(self::waypoint($mob)))
			->link($mob->playfield->long());
	}
}
