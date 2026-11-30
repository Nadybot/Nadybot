<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use AO\Markup\{Content, Document};
use Nadybot\Core\{Markup, Registry};
use Nadybot\Core\Routing\Events\Base;
use Nadybot\Core\Routing\{RoutableEvent, RoutableMessage};

/** Get the message of a routed event as a document, for the receivers that render it */
trait RoutedMessage {
	/**
	 * The message of a routed event as a document, as it travels
	 *
	 * Documents keep everything, like literal windows. Only the strings
	 * of event modifiers and events are imported.
	 *
	 * @return null|array{Document,bool} The message, and whether to render the
	 *                                   path in front of it, or `null` if the
	 *                                   event has no message
	 */
	protected function routedMessage(RoutableEvent $event): ?array {
		$markup = Registry::getInstance(Markup::class);
		if ($event->getEvent() !== $event::TYPE_MESSAGE) {
			$baseEvent = $event->data ?? null;
			if (!($baseEvent instanceof Base) || !isset($baseEvent->message)) {
				return null;
			}
			return [$markup->document($baseEvent->message), $baseEvent->renderPath];
		}
		$data = ($event instanceof RoutableMessage) ? $event->getMarkup() : $event->getData();
		if (!is_string($data) && !($data instanceof Content)) {
			return null;
		}
		return [$markup->document($data), true];
	}
}
