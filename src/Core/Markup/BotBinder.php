<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\Context\{PlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Metric\AoFontMetric;
use AO\Markup\Node\{ClientCommandLink, CommandChannel, CommandDisplay, CommandLink, ItemLink, Node, Style, StyleName, Text};
use AO\Markup\Transform\{PlaceholderResolver, Transformer, Tree, WidgetExpander};
use AO\Markup\Widget\Builtin\{Date, Datetime, Duration, Number, Time};

/**
 * Make a message mean the same when another bot shows it
 *
 * Commands, the name of the bot, its org and its symbol always refer to the bot that
 * renders them. Here, they are replaced by what they are for this bot. Of the widgets,
 * only times and numbers are kept, because the other bot may not know the others.
 */
final class BotBinder implements Transformer {
	/** Widgets that every bot has and shows in its own format */
	private const array KEPT_WIDGETS = [Date::class, Datetime::class, Duration::class, Number::class, Time::class];

	public function transform(Document $document, RenderContext $context): Document {
		$document = (new WidgetExpander(new AoFontMetric(), self::KEPT_WIDGETS))->transform($document, $context);
		$document = (new PlaceholderResolver())->transform($document, $context);
		$bind = static function (Node $node) use (&$bind, $context): Node {
			/** @var \Closure(Node):Node $bind */
			if ($node instanceof CommandLink) {
				return self::command($node, $context);
			}
			$node = Tree::mapChildren($node, $bind);
			if ($node instanceof Style && $node->style === StyleName::Syntax) {
				// The style puts the symbol of the bot in front
				return new Style(StyleName::Strong, new Text(self::value(PlaceholderProvider::SYMBOL, $context)), ...$node->children);
			}
			return $node;
		};
		return Tree::mapDocument($document, $bind);
	}

	private static function command(CommandLink $node, RenderContext $context): Node {
		$symbol = self::value(PlaceholderProvider::SYMBOL, $context);
		$label = match ($node->label) {
			CommandDisplay::Command => $symbol . $node->text(),
			CommandDisplay::Tell => self::channel($node->via, $symbol . $node->text(), $context),
			default => $node->label,
		};
		if ($node->unavailable) {
			return new CommandLink([], $label, $node->via, true);
		}
		$command = self::typed($symbol);
		foreach ($node->command as $part) {
			$command .= ($part instanceof ItemLink)
				? "<a href=itemref://{$part->lowId}/{$part->highId}/{$part->ql}>" . self::typed(CommandLink::itemName($part)) . '</a>'
				: self::typed($part->text);
		}
		return new ClientCommandLink(self::channel($node->via, $command, $context), new Text($label));
	}

	private static function channel(CommandChannel $via, string $command, RenderContext $context): string {
		$name = self::value(PlaceholderProvider::MY_NAME, $context);
		return match ($via) {
			CommandChannel::Tell => "/tell {$name} {$command}",
			CommandChannel::Priv => "/g {$name} {$command}",
			CommandChannel::Org => "/o {$command}",
		};
	}

	/** Text as the client sends it when it is typed: a link sends its command exactly as written */
	private static function typed(string $text): string {
		return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
	}

	private static function value(string $placeholder, RenderContext $context): string {
		return $context->placeholders->get($placeholder) ?? '';
	}
}
