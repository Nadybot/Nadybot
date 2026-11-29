<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use AO\Markup\{Content, Document};
use Nadybot\Core\{Markup, MessageHub, Registry};
use Nadybot\Core\Routing\Events\Base as EventsBase;
use Nadybot\Core\Routing\RoutableEvent;
use Nadybot\Core\Types\MessageReceiver;

/**
 * This is the abstract base class of all "channels"
 * (endpoints where you can route messages to)
 */
abstract class AbstractChannel implements MessageReceiver {
	/** The name of this channel */
	abstract public function getChannelName(): string;

	/**
	 * Get the rendered message
	 *
	 * A message that travels as a document or content is exported to BBML here,
	 * because the path and colour that are part of the message are markup strings.
	 */
	protected function getEventMessage(RoutableEvent $event, MessageHub $hub, ?string $channelName=null): ?string {
		$renderPath = true;
		if ($event->getEvent() !== $event::TYPE_MESSAGE) {
			$baseEvent = $event->data??null;
			if (!isset($baseEvent) || !($baseEvent instanceof EventsBase) || !isset($baseEvent->message)) {
				return null;
			}
			$msg = $baseEvent->message;
			$renderPath = $baseEvent->renderPath;
		} else {
			$msg = $event->getData();
			if (is_string($msg)) {
				// the message is BBML already
			} elseif ($msg instanceof Content || $msg instanceof Document) {
				$msg = Registry::getInstance(Markup::class)->bbml($msg)[0];
			} else {
				return null;
			}
		}
		$channelName ??= $this->getChannelName();
		$msgColor = $hub->getTextColor($event, $channelName);
		$message = ($renderPath ? $hub->renderPath($event, $channelName) : '').
			$msgColor.$msg;
		return $message;
	}
}
