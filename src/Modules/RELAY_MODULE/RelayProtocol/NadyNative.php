<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE\RelayProtocol;

use function Safe\{json_decode, json_encode};

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Transform\WebImageResolver;
use EventSauce\ObjectHydrator\UnableToSerializeObject;
use Nadybot\Core\{
	Attributes as NCA,
	Config\BotConfig,
	EventManager,
	Events\SyncEvent,
	Exceptions\UserException,
	Hydrator,
	Markup,
	Routing\Character,
	Routing\Events\Base,
	Routing\Events\Online,
	Routing\RoutableEvent,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	SettingManager,
	SyncEventFactory,
};
use Nadybot\Core\Modules\ALTS\AltsController;
use Nadybot\Modules\{
	ONLINE_MODULE\OnlineController,
	RELAY_MODULE\Relay,
	RELAY_MODULE\RelayMessage,
	RELAY_MODULE\RelayProtocol\Nadybot\OnlineBlock,
	RELAY_MODULE\RelayProtocol\Nadybot\OnlineList,
	RELAY_MODULE\RelayProtocol\Nadybot\RelayCharacter,
};
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Safe\Exceptions\JsonException;
use stdClass;

use Throwable;

/**
 * This is the native protocol if your relay consists
 * only of Nadybots 5.2 or newer. It supports message-passing,
 * proper colorization and event-passing.
 *
 * The markup of messages is BBML in version 1 and AoXML in version 2, where the packets
 * also have a "v":2. Every bot reads both, and announces what it can read as "versions"
 * in its online_list and online_list_request packets: the bots of version 1 ignore this,
 * and unlike unknown packets, they never forward these two to other relays.
 */
#[NCA\RelayProtocol(name: 'nadynative')]
class NadyNative implements RelayProtocolInterface, VersionedProtocol {
	/** @var non-empty-list<int> */
	private const array VERSIONS = [1, 2];

	protected static int $supportedFeatures = 3;

	protected Relay $relay;
	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private OnlineController $onlineController;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private EventManager $eventManager;

	/**
	 * @param bool $syncOnline Sync the online list with the other bots of this relay
	 * @param ?int $version    The version of the protocol to send. By default, it is the latest one that all bots in the relay understand.
	 *                         Only highway() and tell() know who is in the relay, with everything else this is version 1
	 */
	public function __construct(
		#[NCA\Param(name: 'sync-online')] protected bool $syncOnline=true,
		#[NCA\Param] protected ?int $version=null,
	) {
		if (isset($version) && !in_array($version, self::VERSIONS, true)) {
			throw new UserException(B::format(
				'<strong>version</strong> must be one of {versions}, <kbd>{version}</kbd> given.',
				versions: implode(', ', self::VERSIONS),
				version: $version,
			));
		}
	}

	public function describeVersion(): InlineContent {
		$latest = max(self::VERSIONS);
		$version = $this->getVersion();
		if (isset($this->version)) {
			return B::text(B::strong($version), ' (fixed)');
		}
		if ($version === $latest) {
			return B::strong($version);
		}
		if (!$this->relay->clients->areKnown()) {
			return B::text(B::strong($version), ', because it is not known who is in the relay');
		}
		$old = $this->relay->clients->withoutVersion($latest);
		$names = array_values(array_unique(Safe::removeNull($old)));
		sort($names);
		$unknown = count($old) - count(Safe::removeNull($old));
		$bots = array_map(B::strong(...), $names);
		if ($unknown > 0) {
			$bots []= B::count($unknown, count($names) ? 'other bot' : 'bot');
		}
		return B::text(B::strong($version), ", because version {$latest} is not supported by ", B::join($bots, last: ' and '));
	}

	public function send(RoutableEvent $event): array {
		$this->logger->debug('Relay {relay} received event to route', [
			'relay' => $this->relay->getName(),
			'event' => $event,
		]);
		$version = $this->getVersion();
		$event = clone $event;
		$message = null;
		if ($event->data instanceof Base) {
			$event->data->renderPath = true;
			$message = $event->data->message;
			$event->data->message = null;
		}
		if ($event->data instanceof Content) {
			$event->data = $this->encodeMarkup($event->data, $version);
		} elseif (is_string($event->data) && $version > 1) {
			$event->data = $this->encodeMarkup($event->data, $version);
		} elseif (is_string($event->data)) {
			$event->data = str_replace('<myname>', $this->config->main->character, $event->data);
		} elseif ($event->data instanceof stdClass && is_string($text = $event->data->message??null)) {
			$event->data->message = str_replace('<myname>', $this->config->main->character, $text);
		}
		try {
			/** @var array{data:array<string,mixed>} */
			$serialized = Hydrator::literalSerialize(object: $event);
			if ($event->data instanceof SyncEvent) {
				$serialized['data']['type'] = EventManager::getEventType($event->data);
			}
			if (isset($message)) {
				$serialized['data']['message'] = $this->encodeMarkup($message, $version);
			}
			if ($version > 1) {
				$serialized = ['v' => $version, ...$serialized];
			}
			$data = json_encode($serialized, \JSON_UNESCAPED_SLASHES|\JSON_INVALID_UTF8_SUBSTITUTE);
		} catch (JsonException | UnableToSerializeObject $e) {
			$this->logger->error('Cannot send event via Nadynative protocol: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return [];
		}
		return [$data];
	}

	public function receive(RelayMessage $message): ?RoutableEvent {
		$this->logger->debug('Relay {relay} received message to route', [
			'relay' => $this->relay->getName(),
			'message' => $message,
		]);
		if (!count($message->packages)) {
			return null;
		}
		$serialized = array_shift($message->packages);
		try {
			$data = Safe::jsonDecode($serialized, Type\dict(Type\string(), Type\mixed()), 10, \JSON_UNESCAPED_SLASHES|\JSON_INVALID_UTF8_SUBSTITUTE);
		} catch (JsonException $e) {
			$this->logger->error(
				'Invalid data received via Nadynative protocol',
				[
					'exception' => $e,
					'data' => $serialized,
				]
			);
			return null;
		}

		$version = $data['v'] ?? 1;
		if (!is_int($version) || !in_array($version, self::VERSIONS, true)) {
			$this->logger->warning('Ignoring a message of the unknown Nadynative version {version} on {relay}', [
				'version' => $version,
				'relay' => $this->relay->getName(),
			]);
			return null;
		}

		$data['type'] ??= RoutableEvent::TYPE_MESSAGE;
		assert(is_string($data['type']));
		switch ($data['type']) {
			case 'online_list_request':
				$this->readVersions($message->sender, $data);
				$this->sendOnlineList();
				return null;
			case 'online_list':
				$this->readVersions($message->sender, $data);
				unset($data['versions']);
				if ($this->syncOnline) {
					/** @var array<string,mixed> $data */
					$cmd = Hydrator::literalHydrate(OnlineList::class, $data);
					$this->handleOnlineList($message->sender, $cmd);
				}
				return null;
		}
		$event = new RoutableEvent(type: $data['type']);
		$path = $data['path']??[];
		if (is_iterable($path)) {
			foreach ($path as $hop) {
				/** @var array<string,mixed> $hop */
				$source = Hydrator::literalHydrate(Source::class, $hop);
				$event->appendPath($source);
			}
		}

		/** @var ?array{type?:string,message?:mixed} */
		$eventData = $data['data']??null;
		if (isset($data['char']['name'])) {
			$char = Type\mixedDict()->coerce($data['char']);
			$event->setCharacter(Hydrator::literalHydrate(Character::class, $char));
		}
		if ($event->type === RoutableEvent::TYPE_EVENT
			&& is_array($eventData)
			&& ($eventData['type']??null) === Online::TYPE
			&& isset($message->sender)
			&& $this->syncOnline
		) {
			$onlineMessage = $eventData['message'] ?? null;
			unset($eventData['message']);
			$event->data = Hydrator::literalHydrate(Online::class, $eventData);
			if (is_string($onlineMessage)) {
				$event->data->message = $this->decodeMarkup($onlineMessage, $version);
			}
			$this->logger->debug('Received online event for {relay}: {event}', [
				'relay' => $this->relay->getName(),
				'event' => $event,
			]);
			$this->handleOnlineEvent($message->sender, $event);
			return $event;
		}
		if ($event->type === RoutableEvent::TYPE_EVENT
			&& is_array($eventData)
			&& fnmatch('sync(*)', $eventData['type']??'', \FNM_CASEFOLD)
		) {
			$this->logger->debug('Received sync event for {relay}', [
				'relay' => $this->relay->getName(),
				'event' => $event,
			]);
			$this->handleExtSyncEvent($eventData);
			return null;
		}
		$decoded = json_decode(json_encode($eventData), false, 10, \JSON_UNESCAPED_SLASHES|\JSON_INVALID_UTF8_SUBSTITUTE);
		if (!is_null($decoded) && !is_string($decoded)) {
			return null;
		}
		$event->data = (is_string($decoded) && $version > 1) ? $this->decodeMarkup($decoded, $version) : $decoded;
		if ($event->type === RoutableEvent::TYPE_MESSAGE && is_string($decoded)) {
			$event = new RoutableMessage(
				$this->decodeMarkup($decoded, $version),
				path: $event->path,
				routeSilently: $event->routeSilently,
				char: $event->char,
			);
		}
		$this->logger->debug('Received routable event for {relay}: {event}', [
			'relay' => $this->relay->getName(),
			'event' => $event,
		]);
		return $event;
	}

	public function init(callable $callback): array {
		$callback();
		$this->eventManager->subscribe('sync(*)', $this->handleSyncEvent(...));
		return [
			$this->jsonEncode($this->getOnlineList()),
			$this->jsonEncode((object)['type' => 'online_list_request', 'versions' => $this->getReadableVersions()]),
		];
	}

	public function deinit(callable $callback): array {
		$this->eventManager->unsubscribe('sync(*)', $this->handleSyncEvent(...));
		$callback();
		return [];
	}

	public function setRelay(Relay $relay): void {
		$this->relay = $relay;
	}

	public function handleSyncEvent(SyncEvent $event): void {
		if (isset($event->sourceBot, $event->sourceDimension)

			&& ($event->sourceDimension !== $this->config->main->dimension
				|| $event->sourceBot !== $this->config->main->character)
		) {
			// We don't want to relay other bots' events
			return;
		}
		if (!$this->relay->allowOutSyncEvent($event) && !$event->forceSync) {
			return;
		}
		$sEvent = clone $event;
		$sEvent->sourceBot = $this->config->main->character;
		$sEvent->sourceDimension = $this->config->main->dimension;
		$rEvent = new RoutableEvent(
			type: RoutableEvent::TYPE_EVENT,
			data: $sEvent,
		);
		$this->relay->receive($rEvent, '*');
	}

	public static function supportsFeature(int $feature): bool {
		return (static::$supportedFeatures & $feature) === $feature;
	}

	/** @param array<string,mixed> $event */
	protected function handleExtSyncEvent(array $event): void {
		try {
			$fullEvent = SyncEventFactory::create($event);
		} catch (Throwable $e) {
			$this->logger->error('Invalid sync-event received: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		}
		$this->logger->debug('Received {event}', ['event' => $fullEvent]);
		if (!$this->relay->allowIncSyncEvent($fullEvent)) {
			return;
		}
		$this->eventManager->dispatch($fullEvent);
	}

	protected function sendOnlineList(): void {
		$this->relay->receiveFromMember(
			$this,
			[$this->jsonEncode($this->getOnlineList())]
		);
	}

	protected function handleOnlineList(?string $sender, object $onlineList): void {
		/** @var OnlineList $onlineList */
		if (!isset($sender)) {
			// If we don't know the sender of that package, we can never
			// put people to offline when the bot leaves
			return;
		}
		foreach ($onlineList->online as $block) {
			$lastHop = $block->path[array_key_last($block->path) ?? 0] ?? null;
			if (isset($lastHop) && $lastHop->type === Source::PRIV) {
				$this->relay->clients->setName($sender, $lastHop->name);
			}
			$this->handleOnlineBlock($sender, $block);
		}
	}

	protected function handleOnlineBlock(string $sender, OnlineBlock $block): void {
		$hops = [];
		$lastHop = null;
		foreach ($block->path as $hop) {
			$source = new Source(
				$hop->type,
				$hop->name,
				$hop->label??null,
				$hop->server ?? null
			);
			$hops []= $source->render($lastHop);
			$lastHop = $source;
		}
		$hops = Safe::removeNull($hops);
		$where = implode(' ', $hops);
		foreach ($block->users as $user) {
			$this->relay->setOnline(
				$sender,
				$where,
				$user->name,
				$user->id??null,
				$user->dimension??null,
				$user->main,
			);
		}
	}

	protected function handleOnlineEvent(string $sender, RoutableEvent $event): void {
		$hops = [];
		$lastHop = null;
		foreach ($event->path as $hop) {
			$hops []= $hop->render($lastHop);
			$lastHop = $hop;
		}
		$hops = Safe::removeNull($hops);
		$where = implode(' ', $hops);

		/** @var Online */
		$llEvent = $event->data;
		if (!isset($llEvent->char)) {
			return;
		}
		$call = $llEvent->online
			? $this->relay->setOnline(...)
			: $this->relay->setOffline(...);
		$call($sender, $where, $llEvent->char->name, $llEvent->char->id, $llEvent->char->dimension, $llEvent->main??null);
	}

	protected function getOnlineList(): OnlineList {
		$block = null;
		$onlineList = new OnlineList(versions: $this->getReadableVersions());
		if (!$this->syncOnline) {
			return $onlineList;
		}
		$onlineOrg = $this->onlineController->getPlayers('guild', $this->config->main->character);
		$isOrg = strlen($this->config->general->orgName);
		if ($isOrg) {
			$block = new OnlineBlock();
			$orgLabel = $this->settingManager->getString('relay_guild_abbreviation');
			if (!isset($orgLabel) || $orgLabel === 'none') {
				$orgLabel = null;
			}
			$block->path []= new Source(
				Source::ORG,
				$this->config->general->orgName,
				$orgLabel
			);
			foreach ($onlineOrg as $player) {
				$char = new RelayCharacter(
					$player->name,
					$player->charid ?? null,
					$player->dimension ?? $this->config->main->dimension
				);
				$char->main = $this->altsController->getMainOf($player->name);
				$block->users []= $char;
			}
			$onlineList->online []= $block;
		}

		$privBlock = new OnlineBlock();
		$onlinePriv = $this->onlineController->getPlayers('priv', $this->config->main->character);
		$privLabel = null;
		if (isset($block)) {
			$privLabel = 'Guest';
			$privBlock->path = $block->path;
		}
		$privBlock->path []= new Source(
			Source::PRIV,
			$this->config->main->character,
			$privLabel,
		);
		foreach ($onlinePriv as $player) {
			$char = new RelayCharacter(
				$player->name,
				$player->charid ?? null,
				$player->dimension ?? $this->config->main->dimension
			);
			$char->main = $this->altsController->getMainOf($player->name);
			$privBlock->users []= $char;
		}
		$onlineList->online []= $privBlock;
		return $onlineList;
	}

	protected function jsonEncode(mixed $data): string {
		return json_encode($data, \JSON_UNESCAPED_SLASHES|\JSON_INVALID_UTF8_SUBSTITUTE|\JSON_THROW_ON_ERROR);
	}

	/** The version to send */
	private function getVersion(): int {
		return $this->version ?? $this->relay->clients->commonVersion(self::VERSIONS);
	}

	/**
	 * The versions to announce: with a fixed version, nobody shall send us a later one
	 *
	 * @return list<int>
	 */
	private function getReadableVersions(): array {
		return array_values(array_filter(
			self::VERSIONS,
			fn (int $version): bool => $version <= ($this->version ?? \PHP_INT_MAX)
		));
	}

	/** @param array<string,mixed> $data The packet in which $sender announces its versions */
	private function readVersions(?string $sender, array $data): void {
		if (!isset($sender)) {
			return;
		}
		$versions = [];
		$announced = $data['versions'] ?? [1];
		foreach (is_array($announced) ? $announced : [1] as $version) {
			if (is_int($version)) {
				$versions []= $version;
			}
		}
		$this->relay->clients->setVersions($sender, $versions);
	}

	private function encodeMarkup(string|Content $message, int $version): string {
		if ($version > 1) {
			return $this->markup->relayAoXml($message);
		}
		return str_replace('<myname>', $this->config->main->character, $this->markup->bbml($message)[0]);
	}

	private function decodeMarkup(string $message, int $version): Document {
		$document = ($version > 1) ? $this->markup->parse($message) : $this->markup->importRelayed($message);
		// The host of an image sees the IP address of everyone who views it in the web UI
		return (new WebImageResolver())->transform($document, $this->markup->context());
	}
}
