<?php declare(strict_types=1);

namespace Nadybot\Core\EventModifier;

use AO\Markup\{Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	Routing\Events\Base,
	Routing\RoutableEvent,
	Text,
	Types\EventModifier,
};

/**
 * This modifier will remove all popups and only
 * leave the link name.
 */
#[NCA\EventModifier(name: 'remove-popups')]
class RemovePopups implements EventModifier {
	/** @param bool $removeLinks Also try to remove the text of the link to the popup */
	public function __construct(
		#[NCA\Param(name: 'remove-links')] protected bool $removeLinks=false
	) {
	}

	/** {@inheritDoc} */
	public function modify(?RoutableEvent $event=null): ?RoutableEvent {
		if (!isset($event)) {
			return $event;
		}
		if ($event->getEvent() !== $event::TYPE_MESSAGE) {
			$data = $event->getData();
			if (!is_object($data) || !property_exists($data, 'message')) {
				return $event;
			}
			$message = $data->message;
			if (!isset($message) || !is_string($message)) {
				return $event;
			}
			$message = Text::removePopups($message, $this->removeLinks);
			$modifiedEvent = clone $event;
			if (isset($modifiedEvent->data) && ($modifiedEvent->data instanceof Base)) {
				$modifiedEvent->data->message = $message;
			}
			return $modifiedEvent;
		}
		$message = $event->getData();
		if ($message instanceof Content || $message instanceof Document) {
			// Popups cannot be removed from markup without a full rebuild,
			// so keep the document as it is
			return $event;
		}
		if (!isset($message) || !is_string($message)) {
			return null;
		}
		$message = Text::removePopups($message, $this->removeLinks);
		$modifiedEvent = clone $event;
		$modifiedEvent->setData($message);
		return $modifiedEvent;
	}
}
