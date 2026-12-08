<?php declare(strict_types=1);

namespace Nadybot\Core\Markup\Widgets;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\WidgetBuilder;
use AO\Markup\Node\{Color, Fragment, LineBreak, Node, Style, StyleName, Text};
use AO\Markup\Widget\{AsWidget, ExpansionContext, Widget};
use Nadybot\Core\Safe;
use Stringable;

/**
 * Content between two rule lines, used for announcements
 *
 * The rule lines are "-" filled lines of $width characters, the framed
 * content is indented by the width of a tab, like the raffle announcements:
 *
 *   --------------------------------------------------------------------------------
 *       This is the framed content
 *   --------------------------------------------------------------------------------
 *
 * With a title, there is only one line above the content, with the title in
 * its middle: `--------[ AUCTION ]--------`.
 *
 * The frame is inline content: the lines around it flow in the same paragraph,
 * so an announcement can start with a rule without breaking.
 *
 * Native renderers can style it differently, like Discord's box-drawing rule lines.
 */
#[AsWidget('frame', void: false)]
final class Frame implements Widget {
	public function __construct(
		/** The length of the rule lines in characters */
		public readonly int $width=70,
		/**
		 * The colour of the rule lines: a raw colour (yellow, red, …),
		 * #RRGGBB, or a style of <gradient> (rainbow)
		 */
		public readonly string $color='yellow',
		/** A title in the line above the content, instead of the two rule lines */
		public readonly ?string $title=null,
	) {
	}

	/** The rule lines around the content, the content itself indented by one */
	public function fallback(ExpansionContext $ctx, Node ...$children): Node {
		$top = isset($this->title) ? $this->titleLine($this->title) : str_repeat('-', $this->width);
		$nodes = [$this->rule($ctx, $top), new LineBreak()];
		$indent = count($children) > 0 ? new Text('    ') : null;
		foreach ($children as $child) {
			if ($child instanceof LineBreak) {
				$nodes []= $child;
				$indent = new Text('    ');
				continue;
			}
			if (isset($indent)) {
				$nodes []= $indent;
				$indent = null;
			}
			$nodes []= $child;
		}
		if (!isset($this->title)) {
			$nodes []= new LineBreak();
			$nodes []= $this->rule($ctx, str_repeat('-', $this->width));
		}
		return new Fragment(...$nodes);
	}

	/** A frame around $content */
	public static function of(null|string|int|float|Stringable|InlineContent ...$content): WidgetBuilder {
		return B::widget(new Frame(), ...$content);
	}

	/** The rule line with the title in its middle */
	private function titleLine(string $title): string {
		$title = "[ {$title} ]";
		$left = intdiv(max(0, $this->width - mb_strlen($title)), 2);
		return str_repeat('-', $left) . $title . str_repeat('-', max(0, $this->width - mb_strlen($title) - $left));
	}

	/** One rule line in the colour of the frame */
	private function rule(ExpansionContext $ctx, string $line): Node {
		$text = new Text($line);
		$gradient = GradientStyle::tryFrom($this->color);
		if (isset($gradient)) {
			return (new Gradient(style: $gradient, chunk: 5))->colored($ctx, $text);
		}
		if (Safe::pregMatches('/^#[0-9a-f]{6}$/i', $this->color)) {
			return new Color(strtoupper($this->color), $text);
		}
		$style = StyleName::tryFrom($this->color);
		if (!isset($style) || $style->isSemantic()) {
			$ctx->render->logger->warning('<frame>: unknown colour "{color}", using yellow', ['color' => $this->color]);
			$style = StyleName::Yellow;
		}
		return new Style($style, $text);
	}
}
