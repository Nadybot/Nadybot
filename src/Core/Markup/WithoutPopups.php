<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\Context\RenderContext;
use AO\Markup\Document;
use AO\Markup\Node\{Fragment, Node, PopupLink};
use AO\Markup\Transform\{Transformer, Tree};

/** Replace every popup link with its text, and drop all windows */
final class WithoutPopups implements Transformer {
	public function transform(Document $document, RenderContext $context): Document {
		$body = $this->map($document->body);
		return new Document(
			$body instanceof Fragment ? $body : new Fragment($body),
			[],
		);
	}

	private function map(Node $node): Node {
		$node = Tree::mapChildren($node, $this->map(...));
		if ($node instanceof PopupLink) {
			return new Fragment(...$node->children);
		}
		return $node;
	}
}
