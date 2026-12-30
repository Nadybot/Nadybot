<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\Context\{PlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Node\{CommandDisplay, CommandLink, Node, Placeholder, Style, StyleName, Text};
use AO\Markup\Transform\{Transformer, Tree};

/**
 * Show commands with the symbol they are typed with, whatever symbol their links use
 *
 * A link always sends its command as a tell, so the symbol of the render context is
 * the one of tells. In other channels, the same command can have another symbol.
 */
final class CommandSymbol implements Transformer {
	public function __construct(private string $symbol) {
	}

	public function transform(Document $document, RenderContext $context): Document {
		if ($context->placeholders->get(PlaceholderProvider::SYMBOL) === $this->symbol) {
			return $document;
		}
		$show = function (Node $node) use (&$show): Node {
			/** @var \Closure(Node):Node $show */
			if ($node instanceof Placeholder && $node->name === PlaceholderProvider::SYMBOL) {
				return new Text($this->symbol);
			}
			if ($node instanceof CommandLink) {
				return ($node->label === CommandDisplay::Command)
					? new CommandLink($node->command, $this->symbol . $node->text(), $node->via, $node->unavailable)
					: $node;
			}
			$node = Tree::mapChildren($node, $show);
			if ($node instanceof Style && $node->style === StyleName::Syntax) {
				// The style puts the symbol of the context in front
				return new Style(StyleName::Strong, new Text($this->symbol), ...$node->children);
			}
			return $node;
		};
		return Tree::mapDocument($document, $show);
	}
}
