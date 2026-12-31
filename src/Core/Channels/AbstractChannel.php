<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use AO\Markup\{Build as B, Document};
use Nadybot\Core\MessageHub;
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
	 * literal windows. Only strings are imported.
	 */
	protected function getEventDocument(RoutableEvent $event, MessageHub $hub, ?string $channelName=null): ?Document {
		$routed = $this->routedMessage($event);
		if (!isset($routed)) {
			return null;
		}
		[$message, $renderPath] = $routed;
		$channelName ??= $this->getChannelName();
		$textColor = $hub->getTextColor($event, $channelName);
		if (isset($textColor)) {
			$message = B::tint($message, $textColor);
		}
		if (!$renderPath) {
			return $message;
		}
		$path = $hub->renderPath($event, $channelName);
		return isset($path) ? B::prepend($message, $path, ' ') : $message;
	}
}
