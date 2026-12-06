<?php declare(strict_types=1);

namespace Nadybot\Core\Markup\Widgets;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Node\{Fragment, LineBreak, Node, Paragraph, Style, StyleName, Text};
use AO\Markup\Widget\{AsWidget, ExpansionContext, Widget, WidgetNode};
use Stringable;

/**
 * Content between two yellow rule lines, used for announcements
 *
 * The rule lines are "-" filled lines of $width characters, the framed
 * content is indented by the width of a tab, like the raffle announcements:
 *
 *   --------------------------------------------------------------------------------
 *       This is the framed content
 *   --------------------------------------------------------------------------------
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
	) {
	}

	/** The rule lines around the content, the content itself indented by one */
	public function fallback(ExpansionContext $ctx, Node ...$children): Node {
		$nodes = [$this->rule(), new LineBreak()];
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
		$nodes []= new LineBreak();
		$nodes []= $this->rule();
		return new Fragment(...$nodes);
	}

	/** A frame around $content */
	public static function of(null|string|int|float|Stringable|InlineContent ...$content): WidgetNode {
		$paragraph = B::p(...$content)->build();
		assert($paragraph instanceof Paragraph);
		return new WidgetNode(new Frame(), ...$paragraph->children);
	}

	/** One yellow rule line */
	private function rule(): Style {
		return new Style(StyleName::Yellow, new Text(str_repeat('-', $this->width)));
	}
}
