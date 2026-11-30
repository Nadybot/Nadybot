<?php declare(strict_types=1);

namespace Nadybot\Core\Routing;

use AO\Markup\{Content, Document};
use Nadybot\Core\{Attributes\Event, Markup, Registry};

/**
 * A routable message is a message that can be routed via the message hub
 */
#[Event(mask: 'message')]
class RoutableMessage extends RoutableEvent {
	/**
	 * @param Content        $message       The message: a document, or inline markup
	 *                                      to be built. Use Markup::routableMessage()
	 *                                      for BBML strings.
	 * @param list<Source>   $path          The hops this message has travelled so far
	 * @param bool           $routeSilently Whether to route the event
	 *                                      without displaying anything
	 * @param null|Character $char          The character who triggered the event,
	 *                                      or `null` for system events
	 */
	public function __construct(
		Content $message,
		array $path=[],
		bool $routeSilently=false,
		?Character $char=null,
	) {
		parent::__construct(
			type: self::TYPE_MESSAGE,
			path: $path,
			routeSilently: $routeSilently,
			data: $message,
			char: $char,
		);
	}

	/**
	 * Get the routed message as markup, for the receivers that render it
	 *
	 * This is a string only if an event modifier changed the message,
	 * because modifiers still work on BBML (see getData()).
	 */
	public function getMarkup(): string|Content {
		$data = parent::getData();
		if ($data instanceof Content || is_string($data)) {
			return $data;
		}
		return '';
	}

	/**
	 * Get the routed message as a BBML string, for code that renders strings
	 *
	 * Event modifiers use this, so they can match and change the text.
	 * A document is exported with the bot's context, its styles kept as names to
	 * apply the theme of the target that renders it.
	 */
	public function getData(): string {
		$data = parent::getData();
		if ($data instanceof Content) {
			return Registry::getInstance(Markup::class)->bbml($data)[0];
		}
		if (is_string($data)) {
			return $data;
		}
		return '';
	}
}
