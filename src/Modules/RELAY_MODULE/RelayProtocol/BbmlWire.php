<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE\RelayProtocol;

use AO\Markup\{Content, Document, InlineContent};
use AO\Markup\Node\{CharLink, Fragment, Node, Text};
use AO\Markup\Transform\Tree;
use Nadybot\Core\Markup;
use Nadybot\Core\Routing\Events\Base;
use Nadybot\Core\Routing\RoutableEvent;

/** Turns documents into the text that the protocols of older bots put on the wire */
final class BbmlWire {
	/**
	 * The path in front of a message, followed by a space, or an empty string without one
	 *
	 * The bots that receive it parse the path, so it has no colors and nothing is escaped.
	 */
	public static function path(?InlineContent $path, Markup $markup): string {
		if (!isset($path)) {
			return '';
		}
		$linkToText = static function (Node $node) use (&$linkToText, $markup): Node {
			/** @var \Closure(Node):Node $linkToText */
			if ($node instanceof CharLink) {
				$label = count($node->children) ? $markup->plain(new Document(new Fragment(...$node->children))) : $node->name;
				return new Text("<a href=user://{$node->name}>{$label}</a>");
			}
			return Tree::mapChildren($node, $linkToText);
		};
		return $markup->plain(Tree::mapDocument($markup->document($path), $linkToText)) . ' ';
	}

	/**
	 * An event as the message it carries, for protocols that only know messages
	 *
	 * @return ?RoutableEvent A copy with the message as data, or null if it has none
	 */
	public static function eventAsMessage(RoutableEvent $event, Markup $markup): ?RoutableEvent {
		$message = ($event->data instanceof Base) ? $event->data->message : null;
		if (!isset($message) || self::text($message, $markup) === '') {
			return null;
		}
		$event = clone $event;
		return $event->setData($message);
	}

	/** The BBML of the message that $event routes, or null if it is something else */
	public static function message(RoutableEvent $event, Markup $markup): ?string {
		$data = $event->getData();
		return match (true) {
			$data instanceof Content => self::text($data, $markup),
			is_string($data) => $data,
			default => null,
		};
	}

	/** The BBML of a message */
	public static function text(Content $message, Markup $markup): string {
		return $markup->bbml($message)[0];
	}
}
