<?php declare(strict_types=1);

namespace Nadybot\Core\Routing;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use Nadybot\Core\Markup;
use Nadybot\Core\Routing\Events\Base;

/**
 * The message of an event as AoXml, the way route filters see and change it
 *
 * This is the routed message, or the optional message of other events, e.g. that
 * someone is online now.
 */
final class FilteredMessage {
	private function __construct(
		private RoutableEvent $event,
		private Markup $markup,
		private string|Content $message,
		public readonly string $text,
	) {
	}

	/** The message of $event, or null if it has none */
	public static function of(RoutableEvent $event, Markup $markup): ?self {
		$message = match (true) {
			$event->data instanceof Base => $event->data->message,
			default => $event->getData(),
		};
		if (!is_string($message) && !($message instanceof Content)) {
			return null;
		}
		return new self($event, $markup, $message, $markup->filterText($message));
	}

	/** The message as a document, with everything the text does not show, like widgets */
	public function document(): Document {
		return $this->markup->document($this->message);
	}

	/**
	 * A copy of the event with $text as message
	 *
	 * @return ?RoutableEvent The event, or null if $text is no valid AoXml
	 */
	public function withText(string $text): ?RoutableEvent {
		$document = $this->markup->parseValid($text);
		return isset($document) ? $this->withDocument($document) : null;
	}

	/**
	 * A copy of the event with $prefix in front of the first line of the message
	 *
	 * @param bool $space Whether there is a space between them
	 */
	public function withPrefix(InlineContent $prefix, bool $space): RoutableEvent {
		return $this->withDocument(
			B::prepend($this->document(), $prefix, $space ? ' ' : null)
		);
	}

	/** A copy of the event with $document as message */
	public function withDocument(Document $document): RoutableEvent {
		$event = clone $this->event;
		if ($event->data instanceof Base) {
			$event->data->message = $document;
			return $event;
		}
		return $event->setData($document);
	}
}
