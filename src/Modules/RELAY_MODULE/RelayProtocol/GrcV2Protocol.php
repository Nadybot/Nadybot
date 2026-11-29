<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE\RelayProtocol;

use AO\Markup\{Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	Blob,
	Markup,
	Registry,
	Routing\Character,
	Routing\Events\Base,
	Routing\RoutableEvent,
	Routing\RoutableMessage,
	Routing\Source,
	Safe,
	Text,
	Util,
};

use Nadybot\Modules\RELAY_MODULE\{
	Relay,
	RelayMessage,
};

/**
 * This is the old Nadybot protocol.
 * It enhances the old grc protocol by adding descriptions
 * in front of the tags and messages, so the client-side
 * can decide how to colorize them. However, it only supports
 * org, guest and raidbot chat.
 */
#[NCA\RelayProtocol(name: 'grcv2')]
class GrcV2Protocol implements RelayProtocolInterface {
	protected static int $supportedFeatures = self::F_NONE;

	protected Relay $relay;

	/**
	 * @param string $command The command we send with each packet
	 * @param string $prefix  The prefix we send with each packet, e.g. "!" or ""
	 */
	public function __construct(
		#[NCA\Param] protected string $command='grc',
		#[NCA\Param] protected string $prefix=''
	) {
	}

	public function send(RoutableEvent $event): array {
		if ($event->getEvent() !== RoutableEvent::TYPE_MESSAGE) {
			if (!isset($event->data) || !($event->data instanceof Base) || !strlen($event->data->message??'')) {
				return [];
			}
			$event2 = clone $event;
			$event2->setData($event->data->message);
			$event = $event2;
		}
		$path = $event->getPath();
		$msgColor = '';
		$hops = [];
		$lastHop = null;
		foreach ($path as $hop) {
			$tag = $hop->render($lastHop);
			if (!isset($tag)) {
				continue;
			}
			if ($hop->type === Source::ORG) {
				$hops []= "<relay_guild_tag_color>[{$tag}]</end>";
				$msgColor = '<relay_guild_color>';
			} elseif ($hop->type === Source::PRIV) {
				if (count($hops)) {
					$hops []= "<relay_guest_tag_color>[{$tag}]</end>";
					$msgColor = '<relay_guest_color>';
				} else {
					$hops []= "<relay_raidbot_tag_color>[{$tag}]</end>";
					$msgColor = '<relay_raidbot_color>';
				}
			} else {
				$hops []= "<relay_guest_tag_color>[{$tag}]</end>";
				$msgColor = '<relay_guest_color>';
			}
		}
		$senderLink = '';
		$character = $event->getCharacter();
		if (isset($character) && Util::isValidSender($character->name)) {
			$senderLink = Text::makeUserlink($character->name) . ': ';
		} else {
			$msgColor = '<relay_bot_color>';
		}
		$data = $event->getData();
		if ($data instanceof Content || $data instanceof Document) {
			$data = Registry::getInstance(Markup::class)->bbml($data)[0];
		}
		if (!is_string($data)) {
			return [];
		}
		$pages = (array)Blob::create($data)->render(formatMessage: true);
		return array_map(
			fn (string $page): string => "{$this->prefix}{$this->command} <v2>".
				implode(' ', $hops) . " {$senderLink}{$msgColor}{$page}</end>",
			$pages
		);
	}

	public function receive(RelayMessage $message): ?RoutableEvent {
		if (!count($message->packages)) {
			return null;
		}
		$data = array_shift($message->packages);
		$command = preg_quote($this->command, '/');
		if (!count($matches = Safe::pregMatch("/^.?{$command} <v2>(.+)/s", $data))) {
			return null;
		}
		$data = $matches[1];
		$message = new RoutableMessage($data);
		while (count($matches = Safe::pregMatch("/^<relay_(.+?)_tag_color>\[(.*?)\]<\/end>\s*(.*)/s", $data))) {
			if (strlen($matches[2])) {
				$type = ($matches[1] === 'guild') ? Source::ORG : Source::PRIV;
				$message->appendPath(new Source($type, $matches[2], $matches[2]));
			}
			$data = $matches[3];
		}
		if (count($matches = Safe::pregMatch("/^<a href=user:\/\/(.+?)>.*?<\/a>\s*:?\s*(.*)/s", $data))) {
			$message->setCharacter(new Character($matches[1]));
			$data = $matches[2];
		} elseif (count($matches = Safe::pregMatch("/^([^ :]+):\s*(.*)/s", $data))) {
			$message->setCharacter(new Character($matches[1]));
			$data = $matches[2];
		}
		if (Safe::pregMatches('/^<relay_bot_color>/s', $data)) {
			$message->char = null;
		}

		$data = Safe::pregReplace('/^<relay_[a-z]+_color>(.*)$/s', '$1', $data);
		$data = Safe::pregReplace("/<\/end>$/s", '', $data);
		$message->setData(Blob::LITERAL . ltrim($data));
		return $message;
	}

	public function setRelay(Relay $relay): void {
		$this->relay = $relay;
	}

	public function init(callable $callback): array {
		$callback();
		return [];
	}

	public function deinit(callable $callback): array {
		$callback();
		return [];
	}

	public static function supportsFeature(int $feature): bool {
		return (static::$supportedFeatures & $feature) === $feature;
	}
}
