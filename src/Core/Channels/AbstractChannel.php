<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use AO\Markup\{Build as B, Document};
use Nadybot\Core\{Markup, MessageHub, Registry, Safe};
use Nadybot\Core\Routing\RoutableEvent;
use Nadybot\Core\Types\MessageReceiver;

/**
 * This is the abstract base class of all "channels"
 * (endpoints where you can route messages to)
 */
abstract class AbstractChannel implements MessageReceiver {
	use RoutedMessage;

	/** The name of this channel */
	abstract public function getChannelName(): string;

	/**
	 * Get the message as a document, with the path and text colour of the route
	 *
	 * The message is used as it travels, so documents keep everything, like
	 * literal windows. Only the strings of modifiers and events are imported.
	 */
	protected function getEventDocument(RoutableEvent $event, MessageHub $hub, ?string $channelName=null): ?Document {
		$routed = $this->routedMessage($event);
		if (!isset($routed)) {
			return null;
		}
		[$message, $renderPath] = $routed;
		$channelName ??= $this->getChannelName();
		$textColor = $hub->getTextColor($event, $channelName);
		if (count($matches = Safe::pregMatch('/#([0-9A-Fa-f]{6})/', $textColor))) {
			$message = B::tint($message, '#' . $matches[1]);
		}
		if (!$renderPath) {
			return $message;
		}
		return Registry::getInstance(Markup::class)->prependBbml($message, $hub->renderPath($event, $channelName));
	}
}
