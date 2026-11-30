<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use AO\Markup\{Build as B, Content, Document};
use Nadybot\Core\{Markup, MessageHub, Registry, Safe};
use Nadybot\Core\Routing\Events\Base as EventsBase;
use Nadybot\Core\Routing\{RoutableEvent, RoutableMessage};
use Nadybot\Core\Types\MessageReceiver;

/**
 * This is the abstract base class of all "channels"
 * (endpoints where you can route messages to)
 */
abstract class AbstractChannel implements MessageReceiver {
	/** The name of this channel */
	abstract public function getChannelName(): string;

	/**
	 * Get the message as a document, with the path and text colour of the route
	 *
	 * The message is used as it travels, so documents keep everything, like
	 * literal windows. Only the strings of modifiers and events are imported.
	 */
	protected function getEventDocument(RoutableEvent $event, MessageHub $hub, ?string $channelName=null): ?Document {
		$markup = Registry::getInstance(Markup::class);
		$renderPath = true;
		if ($event->getEvent() !== $event::TYPE_MESSAGE) {
			$baseEvent = $event->data ?? null;
			if (!($baseEvent instanceof EventsBase) || !isset($baseEvent->message)) {
				return null;
			}
			$message = $markup->document($baseEvent->message);
			$renderPath = $baseEvent->renderPath;
		} else {
			$data = ($event instanceof RoutableMessage) ? $event->getMarkup() : $event->getData();
			if (!is_string($data) && !($data instanceof Content)) {
				return null;
			}
			$message = $markup->document($data);
		}
		$channelName ??= $this->getChannelName();
		$textColor = $hub->getTextColor($event, $channelName);
		if (count($matches = Safe::pregMatch('/#([0-9A-Fa-f]{6})/', $textColor))) {
			$message = B::tint($message, '#' . $matches[1]);
		}
		if (!$renderPath) {
			return $message;
		}
		return $markup->prependBbml($message, $hub->renderPath($event, $channelName));
	}

	/**
	 * Get the rendered message as a BBML string
	 *
	 * This is for receivers that still render strings. A message that travels
	 * as a document or content is exported to BBML here, because the path and
	 * colour that are part of the message are markup strings.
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
			} elseif ($msg instanceof Content) {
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
