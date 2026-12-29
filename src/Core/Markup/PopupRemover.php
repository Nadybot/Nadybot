<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\Context\RenderContext;
use AO\Markup\Document;
use AO\Markup\Node\{Fragment, LineBreak, Node, Paragraph, PopupLink, Text};
use AO\Markup\Transform\{Transformer, Tree};

/**
 * Removes all popups from a message, and either keeps the text of their links or not
 *
 * Without the links, the space in front of them goes away as well, and so do the
 * brackets of "[link]".
 */
final class PopupRemover implements Transformer {
	/** @param bool $removeLinks Also remove the text of the links */
	public function __construct(
		private bool $removeLinks=false,
	) {
	}

	public function transform(Document $document, RenderContext $context): Document {
		$children = $this->strip($document->body->children);
		if ($children === $document->body->children && !count($document->windows)) {
			return $document;
		}
		return new Document(new Fragment(...$children));
	}

	/**
	 * @param list<Node> $nodes
	 *
	 * @return list<Node> $nodes itself if there is no popup in it
	 */
	private function strip(array $nodes): array {
		$result = [];
		$afterLink = false;
		$inBrackets = false;
		foreach ($nodes as $node) {
			if ($node instanceof PopupLink) {
				if (!$this->removeLinks) {
					array_push($result, ...$node->children);
					continue;
				}
				$inBrackets = self::endsWithBracket($result);
				$afterLink = true;
				if (!$inBrackets) {
					$result = self::trimEnd($result);
				}
				continue;
			}
			if ($inBrackets && $node instanceof Text && str_starts_with($node->text, ']')) {
				$result = self::trimEnd(self::dropBracket($result));
				$node = new Text(substr($node->text, 1));
			}
			$inBrackets = false;
			$stripped = Tree::mapContent($node, fn (array $children): array => $this->strip($children));
			if ($stripped !== $node && $stripped instanceof Paragraph && !count($stripped->children)) {
				continue;
			}
			if (!($stripped instanceof Text) || $stripped->text !== '') {
				$result []= $stripped;
			}
		}
		return ($afterLink || $result !== $nodes) ? $result : $nodes;
	}

	/** @param list<Node> $nodes */
	private static function endsWithBracket(array $nodes): bool {
		$last = end($nodes);
		return $last instanceof Text && str_ends_with($last->text, '[');
	}

	/**
	 * @param list<Node> $nodes
	 *
	 * @return list<Node>
	 */
	private static function dropBracket(array $nodes): array {
		$last = array_pop($nodes);
		if ($last instanceof Text) {
			$nodes []= new Text(substr($last->text, 0, -1));
		}
		return $nodes;
	}

	/**
	 * Remove the whitespace and line breaks at the end
	 *
	 * @param list<Node> $nodes
	 *
	 * @return list<Node>
	 */
	private static function trimEnd(array $nodes): array {
		while (count($nodes)) {
			$last = array_pop($nodes);
			if ($last instanceof LineBreak) {
				continue;
			}
			if (!($last instanceof Text)) {
				$nodes []= $last;
				break;
			}
			$text = rtrim($last->text);
			if ($text !== '') {
				$nodes []= new Text($text);
				break;
			}
		}
		return $nodes;
	}
}
