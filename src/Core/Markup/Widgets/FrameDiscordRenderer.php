<?php declare(strict_types=1);

namespace Nadybot\Core\Markup\Widgets;

use AO\Markup\Context\RenderContext;
use AO\Markup\Export\{ContentRenderer, NativeRenderer};
use AO\Markup\Node\Text;
use AO\Markup\Widget\WidgetNode;
use Nadybot\Core\Markup\{AsNativeRenderer, NativeRendererFormat};

/**
 * <frame> for Discord: box-drawing rule lines around the content
 *
 * The fallback's rule lines are 70 characters and yellow, aligned for the game's
 * font. Discord's proportional font makes them wrap and look ragged, so Discord
 * gets one short rule line instead, like DiscordRenderer's own one. The framed
 * content is rendered as Discord Markdown, with its item links and emphasis, but
 * without the fallback's indentation, which Discord would collapse anyway.
 * A frame with a title gets a short rule line with the title instead. Colours
 * are left out like all colours in Discord, but a gradient style puts its emoji
 * on both ends of the rule lines: `🌈 ──────── 🌈`.
 *
 * @implements NativeRenderer<Frame>
 */
#[AsNativeRenderer(NativeRendererFormat::Discord)]
final class FrameDiscordRenderer implements NativeRenderer {
	/** A rule line short enough for a proportional font */
	public const RULE = '────────────────────';

	/** The rule on each side of a title */
	public const TITLE_RULE = '────────';

	public function getWidgetClass(): string {
		return Frame::class;
	}

	public function render(WidgetNode $node, RenderContext $context, ContentRenderer $content): string {
		$frame = $node->widget;
		assert($frame instanceof Frame);
		$emoji = GradientStyle::tryFrom($frame->color)?->emoji();
		$decorate = static fn (string $rule): string => isset($emoji) ? "{$emoji} {$rule} {$emoji}" : $rule;
		if (isset($frame->title)) {
			// The title as text, so Discord shows Markdown characters in it as they are
			return $decorate(self::TITLE_RULE . ' ' . $content->inline(new Text($frame->title)) . ' ' . self::TITLE_RULE) . "\n"
				. $content->inline(...$node->children);
		}
		return $decorate(self::RULE) . "\n"
			. $content->inline(...$node->children) . "\n"
			. $decorate(self::RULE);
	}
}
