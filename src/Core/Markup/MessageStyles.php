<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\RenderContext;
use AO\Markup\Node\{Fragment, Node, Style, StyleName};
use AO\Markup\Transform\{Transformer, Tree};

/**
 * Show <error> and <success> in the formats of the bot's settings
 *
 * A format is inline AoXml with the slot {message}, e.g. `<red>✗ {message}</red>`.
 */
final class MessageStyles implements Transformer {
	public function __construct(
		private string $errorFormat,
		private string $successFormat,
	) {
	}

	public function transform(Document $document, RenderContext $context): Document {
		return Tree::mapDocument($document, $this->map(...));
	}

	private function map(Node $node): Node {
		$node = Tree::mapChildren($node, $this->map(...));
		if ($node instanceof Style && $node->style === StyleName::Error) {
			return self::apply($this->errorFormat, $node);
		}
		if ($node instanceof Style && $node->style === StyleName::Success) {
			return self::apply($this->successFormat, $node);
		}
		return $node;
	}

	private static function apply(string $format, Style $message): Node {
		if (!str_contains($format, '{message}')) {
			return new Fragment(...$message->children);
		}
		return B::format($format, message: new Fragment(...$message->children))->build();
	}
}
