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
	 * @param string|Content|Document $message       The message: a BBML string, a document,
	 *                                               or inline markup to be built
	 * @param list<Source>            $path          The hops this message has travelled so far
	 * @param bool                    $routeSilently Whether to route the event
	 *                                               without displaying anything
	 * @param null|Character          $char          The character who triggered the event,
	 *                                               or `null` for system events
	 */
	public function __construct(
		string|Content|Document $message,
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
	 * Get the routed message as a BBML string, for code that renders strings
	 *
	 * A document is exported with the bot's context, its styles kept as names to
	 * apply the theme of the target that renders it.
	 */
	public function getData(): string {
		$data = parent::getData();
		if ($data instanceof Content || $data instanceof Document) {
			return Registry::getInstance(Markup::class)->bbml($data)[0];
		}
		if (is_string($data)) {
			return $data;
		}
		return '';
	}
}
