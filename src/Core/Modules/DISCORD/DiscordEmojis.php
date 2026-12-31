<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\DISCORD;

use AO\Markup\Context\RenderContext;
use AO\Markup\Document;
use AO\Markup\Node\{Fragment, Image, ImageSource, Node, Style, Table, Text};
use AO\Markup\Transform\{Transformer, Tree};

/**
 * Replace AO icons and faction styles with the emojis of a Discord guild
 *
 * Icons like GFX_GUI_ICON_PROFESSION_1 become an emoji followed by a space, and
 * the styles neutral, clan, omni, on and off get an emoji in front of their text.
 * The guild's own emojis are used if it has them, standard emojis otherwise.
 *
 * Tables are left as they are: Discord shows them as code blocks, where custom
 * emojis appear as their raw text, and standard emojis break the alignment.
 */
final class DiscordEmojis implements Transformer {
	public function __construct(
		private DiscordController $discord,
		private ?Guild $guild,
	) {
	}

	public function transform(Document $document, RenderContext $context): Document {
		return Tree::mapDocument($document, $this->map(...));
	}

	private function map(Node $node): Node {
		if ($node instanceof Table) {
			return $node;
		}
		$node = Tree::mapChildren($node, $this->map(...));
		if ($node instanceof Image && $node->source === ImageSource::Tdb) {
			$emoji = $this->discord->iconEmoji($this->guild, $node->id);
			return isset($emoji) ? new Text("{$emoji} ") : $node;
		}
		if ($node instanceof Style) {
			$emoji = $this->discord->styleEmoji($this->guild, $node->style->value);
			return isset($emoji) ? new Fragment(new Text($emoji), $node) : $node;
		}
		return $node;
	}
}
