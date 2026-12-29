<?php declare(strict_types=1);

namespace Nadybot\Modules\NEWS_MODULE;

use function Amp\async;
use function Amp\Future\await;

use Amp\Http\HttpStatus;
use Amp\Http\Server\{Request, Response};
use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\TableBuilder;
use AO\Markup\Node\Align;
use Closure;
use DateInterval;
use DateTimeZone;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Http,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Attributes\Parameter\StrChoice,
	CmdContext,
	Collection,
	Events\JoinMyPrivEvent,
	Events\LogonEvent,
	Markup,
	ModuleInstance,
	Modules\BAN\BanController,
	MyOrg,
	Nadybot,
	Registry,
	SettingManager,
	Types\AccessLevel,
	Types\CommandReply,
	Types\SettingMode,
	Types\TemplateFormat,
};
use Nadybot\Modules\WEBSERVER_MODULE\{
	ApiResponse,
	WebChatConverter,
	WebserverController
};
use ReflectionClass;
use ReflectionMethod;
use Safe\DateTimeImmutable;
use Throwable;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'startpage',
		accessLevel: AccessLevel::Mod,
		description: 'configures the personal startpage',
	),
	NCA\DefineCommand(
		command: 'start',
		accessLevel: AccessLevel::Member,
		description: 'Shows your personal startpage',
	),
]
class StartpageController extends ModuleInstance {
	/** The tiles to show on the startpage */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $startpageLayout = '';

	/** The message when sending the startpage to people */
	#[NCA\Setting\Template(
		help: 'startpage_startmsg.aoxml',
		exampleValues: [
			'name' => 'Nady',
			'myname' => '<myname/>',
			'orgname' => '<myguild/>',
			'date' => 'Tue, 19-Oct-2021',
			'time' => '23:45:12',
		],
		format: TemplateFormat::AoXml,
	)]
	public string $startpageStartmsg = 'Welcome, {name}!';

	/** When to show non-org-members the startpage */
	#[NCA\Setting\Options(options: [
		'Do not show to non-org-members' => 0,
		'When Logging in' => 1,
		'When joining the private channel' => 2,
	])]
	public int $startpageShowMembers = 2;

	/** @var array<string,NewsTile> */
	protected array $tiles = [];

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private BanController $banController;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private WebChatConverter $webChatConverter;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Setup]
	public function setup(): void {
		$instances = Registry::getAllInstances();
		foreach ($instances as $instance) {
			$class = new ReflectionClass($instance);
			foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				$this->parseRefMethod($instance, $method);
			}
		}
	}

	/** Show startpage to (org) members logging in */
	#[NCA\HandlesEvent]
	public function logonEvent(LogonEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->chatBot->isReady()
			|| $eventObj->wasOnline !== false
		) {
			return;
		}
		if ($this->myOrg->isMember($sender)) {
			$this->showStartpage($sender, $this->getMassTell($sender));
			return;
		}
		$uid = $this->chatBot->getUid($sender);
		if ($uid === null) {
			return;
		}
		if ($this->startpageShowMembers !== 1) {
			return;
		}
		if ($this->accessManager->getAccessLevelForCharacter($sender) === AccessLevel::All) {
			return;
		}
		if ($this->banController->isOnBanlist($uid)) {
			return;
		}
		$this->showStartpage($sender, $this->getMassTell($sender));
	}

	/** Show startpage to players joining private channel */
	#[NCA\HandlesEvent]
	public function privateChannelJoinEvent(JoinMyPrivEvent $eventObj): void {
		$sender = $eventObj->sender;
		if (!$this->chatBot->isReady() || $this->myOrg->isMember($sender)) {
			return;
		}
		if ($this->startpageShowMembers !== 2) {
			return;
		}
		$this->showStartpage($sender, $this->getMassTell($sender));
	}

	#[
		NCA\NewsTile(
			name: 'time',
			description: 'Shows the current date and time in UTC and game',
			example: '<section title="Time">'.
				'Current time: <strong>Mon, 18-Oct-2021 14:15:16</strong> (RK year 29495)'.
				'</section>'
		)
	]
	public function timeTile(string $sender): Content {
		$time = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$aoTime = $time->add(new DateInterval('P27474Y'));
		return B::section(
			B::text('Time [', B::cmd('time', 'see more'), ']'),
			B::text(
				'Current time: ',
				B::strong($time->format('l, d-M-Y H:i:s T')),
				' (RK year ' . $aoTime->format('Y') . ')',
			),
		);
	}

	public function registerNewsTile(NewsTile $tile): bool {
		if (isset($this->tiles[$tile->name])) {
			return false;
		}
		$this->tiles[$tile->name] = $tile;
		return true;
	}

	public function setTiles(string ...$tileNames): bool {
		$coll = (new Collection($tileNames))->unique();
		if ($coll->count() !== count($tileNames)) {
			throw new DuplicateTileException('You cannot display a news tile more than once.');
		}
		$invalid = $coll->filter(function (string $tileName): bool {
			return !isset($this->tiles[$tileName]);
		});
		if ($invalid->isNotEmpty()) {
			throw new InvalidTileException($invalid->firstOrFail() . ' is not a valid tile.');
		}
		return $this->settingManager->save('startpage_layout', $coll->flatten()->join(';'));
	}

	/**
	 * Get a list of all registered tiles
	 *
	 * @return array<string,NewsTile>
	 */
	public function getTiles(): array {
		return $this->tiles;
	}

	/**
	 * Get a list of all active tiles that are valid
	 *
	 * @return array<string,NewsTile>
	 */
	public function getActiveLayout(): array {
		$tileString = $this->startpageLayout;
		if ($tileString === '') {
			return [];
		}
		$tileNames = explode(';', $tileString);
		$tiles = [];
		foreach ($tileNames as $tileName) {
			if (isset($this->tiles[$tileName])) {
				$tiles[$tileName] = $this->tiles[$tileName];
			}
		}
		return $tiles;
	}

	/** The message that is sent with the startpage */
	public function getStartpageMessage(string $sender): InlineContent {
		$now = new DateTimeImmutable();
		return $this->markup->renderTemplate($this->startpageStartmsg, TemplateFormat::AoXml, [
			'name' => $sender,
			'myname' => B::myname(),
			'orgname' => B::myguild(),
			'date' => $now->format('l, d-M-Y'),
			'time' => $now->format('H:i:s'),
		]);
	}

	public function showStartpage(string $sender, CommandReply $sendto, bool $showEmpty=false): void {
		$tiles = $this->getActiveLayout();
		if (!count($tiles)) {
			if ($showEmpty) {
				$sendto->reply(B::format('Your startpage is currently <strong>empty</strong>.'));
			}
			return;
		}
		$calls = [];
		foreach ($tiles as $name => $tile) {
			$calls []= async($tile->call(...), $sender);
		}

		/** @var list<null|string|Content> */
		$results = array_values(await($calls));

		/** @var list<Content> */
		$parts = [];
		foreach ($results as $result) {
			if (!isset($result)) {
				continue;
			}
			$parts []= is_string($result)
				? $this->markup->document($result)
				: $result;
		}
		if (!count($parts)) {
			if ($showEmpty) {
				$sendto->reply(B::format('Your startpage is currently <strong>empty</strong>.'));
			}
			return;
		}
		$message = $this->getStartpageMessage($sender);
		$window = B::window($this->markup->plain($message));
		foreach ($parts as $part) {
			$window->add($part);
		}
		$sendto->reply($window->asDocument(link: $message));
	}

	/** Show your personal startpage */
	#[NCA\HandlesCommand('start')]
	#[NCA\Help\Group('start')]
	public function startCommand(CmdContext $context): void {
		$this->showStartpage($context->char->name, $context, true);
	}

	/** Show the current startpage layout */
	#[NCA\HandlesCommand('startpage')]
	#[NCA\Help\Group('start')]
	#[NCA\Help\Epilogue(
		'To customize the message that is sent with the startpage:'.
		'<indent><cmd>settings change startpage_startmsg</cmd></indent>'
	)]
	public function startpageCommand(CmdContext $context): void {
		$this->showStartpageLayout($context, false);
	}

	/** Pick an entry for the startpage at position &lt;pos&gt; (0 being the top) */
	#[NCA\HandlesCommand('startpage')]
	#[NCA\Help\Group('start')]
	public function startpagePickCommand(CmdContext $context, #[Str('pick')] string $action, int $pos): void {
		$tiles = $this->getActiveLayout();
		$unusedTiles = $this->getTiles();
		foreach ($tiles as $name => $tile) {
			unset($unusedTiles[$name]);
		}
		ksort($unusedTiles);
		$window = B::window('Pick a tile to insert');
		$numSections = 0;
		foreach ($unusedTiles as $name => $tile) {
			$window->add(B::section(
				B::text($name, ' [', B::cmd("startpage pick {$pos} {$name}", 'pick this'), ']'),
				$tile->description,
				isset($tile->example)
					? B::quote($this->markup->parse($tile->example))
					: null,
			));
			$numSections++;
		}
		if ($numSections === 0) {
			$context->reply(B::error('You already assigned positions to all tiles.'));
			return;
		}
		$context->reply($window->asDocument());
	}

	/** Show the description of a tile */
	#[NCA\HandlesCommand('startpage')]
	#[NCA\Help\Group('start')]
	public function startpageDescribeTileCommand(CmdContext $context, #[Str('describe')] string $action, string $tileName): void {
		$allTiles = $this->getTiles();
		$tile = $allTiles[$tileName] ?? null;
		if (!isset($tile)) {
			$context->reply(B::formatError('There is no tile <kbd>{tile}</kbd>.', tile: $tileName));
			return;
		}
		$context->reply(B::format(
			'<strong>{tile}</strong>: {description}',
			tile: $tileName,
			description: str_replace("\n", ' ', $tile->description),
		));
	}

	/** Assign &lt;tile name&gt; to position &lt;pos&gt; of the startpage */
	#[NCA\HandlesCommand('startpage')]
	#[NCA\Help\Group('start')]
	public function startpagePickTileCommand(
		CmdContext $context,
		#[Str('pick')] string $action,
		int $pos,
		string $tileName
	): void {
		$currentTiles = $this->getActiveLayout();
		if (isset($currentTiles[$tileName])) {
			$context->reply(B::formatError('You already assigned a position to this tile.'));
			return;
		}
		$allTiles = $this->getTiles();
		if (!isset($allTiles[$tileName])) {
			$context->reply(B::formatError('There is no tile <kbd>{tile}</kbd>.', tile: $tileName));
			return;
		}

		$tileKeys = array_keys($currentTiles);
		array_splice($tileKeys, $pos, 0, [$tileName]);
		$this->setTiles(...$tileKeys);
		$this->showStartpageLayout($context, true);
	}

	/** Move tiles around on the startpage */
	#[NCA\HandlesCommand('startpage')]
	#[NCA\Help\Group('start')]
	public function startpageMoveTileCommand(
		CmdContext $context,
		#[Str('move')] string $action,
		string $tileName,
		#[StrChoice('up', 'down')] string $direction
	): void {
		$currentTiles = $this->getActiveLayout();
		if (!isset($currentTiles[$tileName])) {
			$context->reply(B::formatError(
				'<kbd>{tile}</kbd> is currently not on your startpage.',
				tile: $tileName
			));
			return;
		}
		$delta = (strtolower($direction) === 'up') ? -1 : 1;
		$tileKeys = array_keys($currentTiles);
		$oldPos = array_search($tileName, $tileKeys, true);
		if ($oldPos === false) {
			$context->reply(B::formatError(
				'<kbd>{tile}</kbd> is currently not on your startpage.',
				tile: $tileName
			));
			return;
		}
		$newPos = $oldPos + $delta;
		if ($newPos < 0 || $newPos >= count($tileKeys)) {
			$context->reply(B::formatError('Cannot move <kbd>{tile}</kbd> further.', tile: $tileName));
			return;
		}
		$toMove = $tileKeys[$newPos];
		$tileKeys[$newPos] = $tileName;
		$tileKeys[$oldPos] = $toMove;
		$this->setTiles(...$tileKeys);

		$this->showStartpageLayout($context, true);
	}

	/** Remove a tile from the startpage */
	#[NCA\HandlesCommand('startpage')]
	#[NCA\Help\Group('start')]
	public function startpageRemTileCommand(
		CmdContext $context,
		#[Remove] string $action,
		string $tileName
	): void {
		$currentTiles = $this->getActiveLayout();
		if (!isset($currentTiles[$tileName])) {
			$context->reply(B::formatError('<kbd>{tile}</kbd> is currently not used.', tile: $tileName));
			return;
		}
		unset($currentTiles[$tileName]);
		$tileKeys = array_keys($currentTiles);
		$this->setTiles(...$tileKeys);
		$this->showStartpageLayout($context, true);
	}

	/** List all news tiles */
	#[
		Http\Api('/startpage/tiles'),
		Http\GET,
		Http\AccessLevelFrom('startpage'),
		Http\ApiResult(code: 200, class: 'NewsTile[]', desc: 'List of all news items')
	]
	public function apiListTilesEndpoint(Request $request): Response {
		$tiles = array_values($this->getTiles());
		$result = [];
		foreach ($tiles as $tile) {
			$newTile = clone $tile;
			if (isset($tile->example)) {
				$newTile->example = $this->webChatConverter->convertMessage(
					$this->markup->bbml($this->markup->parse($tile->example))[0]
				);
			}
			$result []= $newTile;
		}
		return ApiResponse::create($result);
	}

	/** Get the currently configured startpage layout */
	#[
		Http\Api('/startpage/layout'),
		Http\GET,
		Http\AccessLevelFrom('startpage'),
		Http\ApiResult(code: 200, class: 'string[]', desc: 'The order of the tiles')
	]
	public function apiGetStartpageLayoutEndpoint(Request $request): Response {
		return ApiResponse::create(array_keys($this->getActiveLayout()));
	}

	/** List all news tiles */
	#[
		Http\Api('/startpage/layout'),
		Http\PUT,
		Http\AccessLevelFrom('startpage'),
		Http\RequestBody(class: 'string[]', desc: 'The new order for the tiles', required: true),
		Http\ApiResult(code: 204, desc: 'New layout saved')
	]
	public function apiSetStartpageLayoutEndpoint(Request $request): Response {
		$tiles = $request->getAttribute(WebserverController::BODY);
		if (!is_array($tiles)) {
			return new Response(status: HttpStatus::UNPROCESSABLE_ENTITY);
		}

		/** @var list<string> $tiles */
		try {
			$this->setTiles(...$tiles);
		} catch (Throwable $e) {
			return new Response(
				status: HttpStatus::UNPROCESSABLE_ENTITY,
				body: $e->getMessage()
			);
		}
		return new Response(status: HttpStatus::NO_CONTENT);
	}

	/**
	 * Parse a method for NewsTile annotations and add the tiles
	 *
	 * @param object           $instance The object instance we're processing
	 * @param ReflectionMethod $method   The method we're scanning
	 */
	protected function parseRefMethod(object $instance, ReflectionMethod $method): void {
		$newsTileAttrs = $method->getAttributes(NCA\NewsTile::class);
		if (!count($newsTileAttrs)) {
			return;
		}
		$className = $instance::class;
		$funcName = "{$className}::" . $method->getName() . '()';

		$attrObj = $newsTileAttrs[0]->newInstance();
		$name = $attrObj->name;
		$closure = $method->getClosure($instance);

		$tile = new NewsTile(
			name: $name,
			callback: $closure,
			description: $attrObj->description,
			example: $attrObj->example,
		);
		$this->registerNewsTile($tile);
	}

	/**
	 * Creates a CommandReply object that sens mass tells
	 *
	 * @param string $receiver The character to send the mass tells to
	 */
	protected function getMassTell(string $receiver): CommandReply {
		$sendto = new class () implements CommandReply {
			public Nadybot $chatBot;
			public string $receiver;

			/** {@inheritDoc} */
			public function reply(string|array|Content $msg): void {
				foreach (is_array($msg) ? $msg : [$msg] as $part) {
					$this->chatBot->sendMassTell($part, $this->receiver);
				}
			}
		};
		$sendto->chatBot = $this->chatBot;
		$sendto->receiver = $receiver;
		return $sendto;
	}

	protected function createTileCallback(callable $callback, string $name, int $numCall): Closure {
		return static function (?string $text) use ($callback, $numCall, $name): void {
			$callback($numCall, $text, $name);
		};
	}

	protected function showStartpageLayout(CmdContext $context, bool $changed): void {
		$tiles = $this->getActiveLayout();
		if (!count($tiles)) {
			$getStarted = B::window('Startpage')
				->add(B::text('Use ', B::cmd('startpage pick 0'), ' to get started.'));
			$context->reply(B::format(
				'The current startpage is empty. {link}',
				link: $getStarted->link('[get started]'),
			));
			return;
		}
		$window = B::window($changed ? 'New startpage layout' : 'Current startpage layout');
		$window->add($this->renderLayout($tiles));
		$context->reply($window->asDocument());
	}

	/** @param iterable<string,NewsTile> $tiles */
	protected function renderLayout(iterable $tiles): Document {
		$table = B::table(border: false);
		$this->addInsertRow($table, 0);
		$i = 0;
		$tiles = new Collection($tiles);
		foreach ($tiles as $name => $tile) {
			$this->addLayoutRow($table, $i, $name, $tiles->count());
			$i++;
		}
		$this->addInsertRow($table, $i);
		return B::document(
			B::p(
				'This is the order in which the individual tiles will be displayed.',
				B::br(),
				'You can move the tiles up and down to re-arrange them, or you can',
				B::br(),
				'delete those which you no longer want.',
				B::br(),
				'Use [insert new] to add a new tile at the chosen position.',
			),
			B::section('Your layout', $table),
			B::p('[', B::cmd('start', 'preview'), ']'),
		);
	}

	/** A row of the layout editor to insert a new tile at position $num */
	private function addInsertRow(TableBuilder $table, int $num): void {
		$table->addRow(null, null, B::text('[', B::cmd("startpage pick {$num}", 'insert new'), ']'));
	}

	/** One row of the layout editor: position, move links and the tile with its actions */
	private function addLayoutRow(TableBuilder $table, int $i, string $name, int $tileCount): void {
		$upLink = ($i > 0)
			? B::cmd("startpage move {$name} up", 'up')
			: B::cmd(command: null, unavailable: true, label: '[up]');
		$downLink = ($i < $tileCount - 1)
			? B::cmd("startpage move {$name} down", 'down')
			: B::cmd(command: null, unavailable: true, label: '[down]');
		$table->addRow(B::td($i + 1, align: Align::Right), '-', B::text(
			$upLink,
			' ',
			$downLink,
			'   ',
			B::strong($name),
			' [',
			B::cmd("startpage describe {$name}", 'details'),
			']',
			' [',
			B::cmd("startpage rem {$name}", 'delete'),
			']',
		));
	}
}
