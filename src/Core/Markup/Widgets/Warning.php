<?php declare(strict_types=1);

namespace Nadybot\Core\Markup\Widgets;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\WidgetBuilder;
use AO\Markup\Node\{Emoji, Node, Style, StyleName, Text};
use AO\Markup\Widget\{AsWidget, ExpansionContext, Widget};
use Stringable;

/**
 * A hint that something is incomplete or may be wrong, not an error
 *
 * `<warning>Cannot compute the QLs.</warning>` is a warning sign and the text,
 * all in yellow: "⚠️ Cannot compute the QLs." where emojis show (console,
 * Discord, web), an underlined "/!\" before it in the game and in BBML.
 */
#[AsWidget('warning', void: false)]
final class Warning implements Widget {
	/**
	 * The sign and the content in yellow
	 *
	 * The sign is two emojis, each empty where the other shows: the underlined
	 * alt text "/!\" for targets without emojis (an alt text has no markup of
	 * its own), and "⚠️" for the others.
	 */
	public function fallback(ExpansionContext $ctx, Node ...$children): Node {
		return new Style(
			StyleName::Yellow,
			new Style(StyleName::Underline, new Emoji('', '/!\\')),
			new Emoji('⚠️', ''),
			new Text(' '),
			...$children,
		);
	}

	/** A warning with $content */
	public static function of(null|string|int|float|Stringable|InlineContent ...$content): WidgetBuilder {
		return B::widget(new Warning(), ...$content);
	}
}
