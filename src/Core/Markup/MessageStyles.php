<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\{RenderContext, Theme};
use AO\Markup\Node\{Color, Fragment, Node, Style, StyleName};
use AO\Markup\Transform\{Transformer, Tree};

/**
 * Show <error> and <success> in the formats of the bot's settings
 *
 * A format is inline AoXml with the slot {message}, e.g. `<red>✗ {message}</red>`.
 * Afterwards, the styles in TINTED_STYLES (currently <kbd>) under an explicit colour
 * (<color> or a style with a theme colour) are tinted towards white, so they stay
 * readable inside a coloured message.
 */
final class MessageStyles implements Transformer {
	/** The styles that get a light tint of their enclosing colour */
	private const TINTED_STYLES = [StyleName::Kbd];

	/** How much of white the tint mixes in */
	private const TINT = 50;

	public function __construct(
		private string $errorFormat,
		private string $successFormat,
	) {
	}

	public function transform(Document $document, RenderContext $context): Document {
		$document = Tree::mapDocument($document, $this->map(...));
		$theme = $context->theme;
		return Tree::walkDocument(
			$document,
			static fn (Node $node, array $ancestors): Node => self::tint($node, $ancestors, $theme)
		);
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

	/**
	 * Give a tinted style under an explicit colour its light variant
	 *
	 * The innermost explicit colour of the ancestors wins. An already tinted node
	 * keeps its colour, which makes this pass idempotent.
	 *
	 * @param list<Node> $ancestors
	 */
	private static function tint(Node $node, array $ancestors, Theme $theme): Node {
		if (!$node instanceof Style || $node->color() !== null || !in_array($node->style, self::TINTED_STYLES, true)) {
			return $node;
		}
		$enclosing = self::enclosingColor($ancestors, $theme);
		return $enclosing === null ? $node : $node->withColor(Color::mix($enclosing, '#FFFFFF', self::TINT));
	}

	/**
	 * The explicit colour the ancestors put around us, or null
	 *
	 * A <color> sets a colour directly; a style sets one if it already has its own
	 * colour or resolves to one in the theme. Styles without a colour (u, i, error,
	 * success) and structural nodes are transparent: the context passes through them.
	 *
	 * @param list<Node> $ancestors
	 */
	private static function enclosingColor(array $ancestors, Theme $theme): ?string {
		for ($i = count($ancestors) - 1; $i >= 0; $i--) {
			$node = $ancestors[$i];
			if ($node instanceof Color) {
				return $node->hex;
			}
			if ($node instanceof Style) {
				$color = $node->color() ?? $node->style->colorOf($theme);
				if ($color !== null) {
					return $color;
				}
			}
		}
		return null;
	}
}
