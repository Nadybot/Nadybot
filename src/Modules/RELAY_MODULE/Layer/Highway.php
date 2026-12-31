<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE\Layer;

use function Safe\json_encode;
use AO\Markup\Build as B;
use EventSauce\ObjectHydrator\UnableToSerializeObject;
use Nadybot\Core\{Attributes as NCA, Hydrator, Safe};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\Highway\{In, Out, Parser, ParserHighwayException, ParserJsonException};
use Nadybot\Core\Types\ParamType;
use Nadybot\Modules\RELAY_MODULE\{
	Relay,
	RelayLayerInterface,
	RelayMessage,
	RelayStatus,
	RelayStatusType,
	StatusProvider,
};
use Psr\Log\LoggerInterface;

use Safe\Exceptions\JsonException;

/**
 * This is the highway protocol, spoken by the highway websocket-server.
 * It will broadcast incoming messages to all clients in the same room.
 * Room names can be picked freely as long as they are at least 32 characters
 * long. They should be as random as possible to prevent unauthorized
 * access to messages.
 * Shorter room names are system rooms and by definition read-only.
 * For further security, using an encryption layer is recommended.
 */
#[NCA\RelayStackMember(name: 'highway')]
class Highway implements RelayLayerInterface, StatusProvider {
	public const string TYPE_MESSAGE = 'message';
	public const string TYPE_JOIN = 'join';
	public const string TYPE_LEAVE = 'leave';
	public const string TYPE_ROOM_INFO_0_1 = 'room-info';
	public const string TYPE_ROOM_INFO = 'room_info';
	public const string TYPE_SUCCESS = 'success';
	public const string TYPE_ERROR = 'error';
	public const string TYPE_HELLO = 'hello';

	/** @var list<string> */
	protected array $rooms = [];

	protected Relay $relay;

	protected ?RelayStatus $status = null;

	/** @var ?callable */
	protected mixed $initCallback = null;

	/** @var ?callable */
	protected mixed $deInitCallback = null;

	#[NCA\Logger]
	private LoggerInterface $logger;

	/** @param list<string> $rooms The room(s) to join. Must be at least 32 characters long if you want to be able to send. */
	public function __construct(
		#[NCA\Param(name: 'room', type: ParamType::StringArray)] array $rooms
	) {
		foreach ($rooms as $room) {
			if (strlen($room) < 32) {
				throw new UserException(B::format('<strong>room</strong> must be at least 32 characters long.'));
			}
		}
		$this->rooms = $rooms;
	}

	public function setRelay(Relay $relay): void {
		$this->relay = $relay;
	}

	public function getStatus(): RelayStatus {
		return $this->status ?? new RelayStatus();
	}

	public function init(callable $callback): array {
		$cmd = [];
		$this->relay->clients->expect(...$this->rooms);
		foreach ($this->rooms as $room) {
			$joinMsg = new Out\Join(room: $room);
			try {
				$encoded = $this->encodePackage($joinMsg);
			} catch (JsonException | UnableToSerializeObject $e) {
				$this->status = new RelayStatus(
					RelayStatusType::ERROR,
					'Unable to encode subscribe-command into highway protocol: '.
						$e->getMessage()
				);
				$this->logger->error('{error}', [
					'error' => $this->status->text,
					'exception' => $e,
				]);
				return [];
			}
			$this->initCallback = $callback;
			$this->status = new RelayStatus(
				RelayStatusType::INIT,
				"Joining room {$room}"
			);
			$cmd []= $encoded;
		}
		return $cmd;
	}

	public function deinit(callable $callback): array {
		$cmd = [];
		if (!isset($this->status)) {
			$callback();
			return [];
		}
		foreach ($this->rooms as $room) {
			$leaveMsg = new Out\Leave(room: $room);
			try {
				$encoded = $this->encodePackage($leaveMsg);
			} catch (JsonException | UnableToSerializeObject $e) {
				$this->status = new RelayStatus(
					RelayStatusType::ERROR,
					'Unable to encode unsubscribe-command into highway protocol: '.
						$e->getMessage()
				);
				$this->logger->error('{error}', [
					'error' => $this->status->text,
					'exception' => $e,
				]);
				return [];
			}
			$this->deInitCallback = $callback;
			$cmd []= $encoded;
		}
		return $cmd;
	}

	public function send(array $data): array {
		$encoded = [];
		$this->logger->debug('Encoding packets on {relay} to highway', [
			'relay' => $this->relay->getName(),
			'packets' => $data,
		]);
		foreach ($data as $packet) {
			foreach ($this->rooms as $room) {
				$msg = new Out\Message(room: $room, body: $packet);
				try {
					$encoded []= $this->encodePackage($msg);
				} catch (JsonException | UnableToSerializeObject $e) {
					$this->logger->error(
						'Unable to encode the relay data into highway protocol: {error}',
						[
							'error' => $e->getMessage(),
							'exception' => $e,
						]
					);
					continue;
				}
			}
		}
		$this->logger->debug(
			'Encoding packets on {relay} to highway finished successfully',
			[
				'relay' => $this->relay->getName(),
				'encoded' => $encoded,
			]
		);
		return $encoded;
	}

	public function receive(RelayMessage $msg): RelayMessage {
		foreach ($msg->packages as &$data) {
			try {
				$this->logger->debug('Received highway message on relay {relay}', [
					'relay' => $this->relay->getName(),
					'message' => $data,
				]);
				$package = Parser::parseHighwayPackage($data);
				$this->logger->debug('Received highway package {package} on relay {relay}', [
					'relay' => $this->relay->getName(),
					'package' => $package,
				]);
			} catch (ParserJsonException $e) {
				$this->status = new RelayStatus(
					RelayStatusType::ERROR,
					'Unable to decode highway message: ' . $e->getMessage()
				);
				$this->logger->error('Unable to decode highway message on {relay}: {error}', [
					'relay' => $this->relay->getName(),
					'message' => $data,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
				$data = null;
				continue;
			} catch (ParserHighwayException $e) {
				$this->status = new RelayStatus(
					RelayStatusType::ERROR,
					'Invalid highway package received: ' . $e->getMessage()
				);
				$this->logger->error('Invalid highway package received on {relay}: {error}', [
					'relay' => $this->relay->getName(),
					'message' => $data,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
				$data = null;
				continue;
			}
			if ($package instanceof In\RoomInfo) {
				// We are not in this list ourselves
				$this->relay->clients->setRoom($package->room, ...$package->users);
			}
			if (($package instanceof In\RoomInfo) && isset($this->initCallback)) {
				$this->status = new RelayStatus(RelayStatusType::READY, 'ready');
				$callback = $this->initCallback;
				$this->initCallback = null;
				$callback();
				$data = null;
				continue;
			}
			if (($package instanceof In\Success) && isset($this->deInitCallback)) {
				$callback = $this->deInitCallback;
				$this->deInitCallback = null;
				$callback();
				$data = null;
				continue;
			}
			if ($package instanceof In\Error) {
				$this->logger->error('Highway error on {relay}: {message}', [
					'relay' => $this->relay->getName(),
					'message' => $package->message,
				]);
				$this->status = new RelayStatus(
					RelayStatusType::ERROR,
					$package->message,
				);
				$data = null;
				continue;
			}
			if ($package instanceof In\Leave) {
				// Set all reported users of this bot offline
				$this->relay->setClientOffline($package->user);
				$this->relay->clients->leave($package->user, $package->room);
				$data = null;
				continue;
			}
			if ($package instanceof In\Join) {
				$this->relay->clients->join($package->user, $package->room);
				$data = null;
				continue;
			}
			if (!($package instanceof In\Message)) {
				$data = null;
				continue;
			}
			$data = $package->body;
			$msg->sender = $package->user;
		}
		// @phpstan-ignore assign.propertyType
		$msg->packages = array_values(Safe::removeNull($msg->packages));
		$this->logger->debug('Decoding highway message on relay {relay} done', [
			'relay' => $this->relay->getName(),
			'message' => $msg,
		]);
		return $msg;
	}

	private function encodePackage(Out\OutPackage $package): string {
		$json = Hydrator::serialize($package);
		if (isset($json['id'])) {
			unset($json['id']);
		}
		return json_encode($json, \JSON_UNESCAPED_SLASHES|\JSON_UNESCAPED_UNICODE|\JSON_INVALID_UTF8_SUBSTITUTE);
	}
}
