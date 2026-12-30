<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\Context\{PlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Metric\AoFontMetric;
use AO\Markup\Node\{CommandChannel, CommandDisplay, CommandLink, Node, Style, StyleName, Text};
use AO\Markup\Transform\{PlaceholderResolver, Transformer, Tree, WidgetExpander};

/**
 * Make a message ready for the web UI, which only knows the core elements of AoXML
 *
 * Widgets are replaced by what they look like, and everything the UI cannot know is
 * filled in: the names of the bot and its org, and the symbol of commands. Commands
 * stay commands, so the UI can run them.
 */
final class WebBinder implements Transformer {
	public function transform(Document $document, RenderContext $context): Document {
		$document = (new WidgetExpander(new AoFontMetric()))->transform($document, $context);
		$document = (new PlaceholderResolver())->transform($document, $context);
		$symbol = $context->placeholders->get(PlaceholderProvider::SYMBOL) ?? '';
		$bot = $context->placeholders->get(PlaceholderProvider::MY_NAME) ?? '';
		$bind = static function (Node $node) use (&$bind, $symbol, $bot): Node {
			/** @var \Closure(Node):Node $bind */
			if ($node instanceof CommandLink) {
				$command = $symbol . $node->text();
				$label = match ($node->label) {
					CommandDisplay::Command => $command,
					CommandDisplay::Tell => match ($node->via) {
						CommandChannel::Tell => "/tell {$bot} {$command}",
						CommandChannel::Priv => "/g {$bot} {$command}",
						CommandChannel::Org => "/o {$command}",
					},
					default => $node->label,
				};
				return new CommandLink($node->command, $label, $node->via, $node->unavailable);
			}
			$node = Tree::mapChildren($node, $bind);
			if ($node instanceof Style && $node->style === StyleName::Syntax) {
				// The style means "without the symbol", so it cannot stay
				return new Style(StyleName::Strong, new Text($symbol), ...$node->children);
			}
			return $node;
		};
		return Tree::mapDocument($document, $bind);
	}
}
