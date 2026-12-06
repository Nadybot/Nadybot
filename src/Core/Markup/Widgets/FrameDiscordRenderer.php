<?php declare(strict_types=1);

namespace Nadybot\Core\Markup\Widgets;

use AO\Markup\Context\RenderContext;
use AO\Markup\Export\Discord\Markdown;
use AO\Markup\Export\{NativeRenderer, TextContent};
use AO\Markup\Widget\WidgetNode;
use Nadybot\Core\Markup\{AsNativeRenderer, NativeRendererFormat};

/**
 * <frame> for Discord: box-drawing rule lines around the content
 *
 * The fallback's rule lines are 70 characters and yellow, aligned for the game's
 * font. Discord's proportional font makes them wrap and look ragged, so Discord
 * gets one short rule line instead, like DiscordRenderer's own one. The framed
 * content is the plain text of its children: the fallback's indentation would be
 * collapsed by Discord anyway.
 *
 * @implements NativeRenderer<Frame>
 */
#[AsNativeRenderer(NativeRendererFormat::Discord)]
final class FrameDiscordRenderer implements NativeRenderer {
	/** A rule line short enough for a proportional font */
	public const RULE = '────────────────────';

	public function getWidgetClass(): string {
		return Frame::class;
	}

	public function render(WidgetNode $node, RenderContext $context): string {
		return self::RULE . "\n"
			. Markdown::escape(TextContent::of(...$node->children)) . "\n"
			. self::RULE;
	}
}
