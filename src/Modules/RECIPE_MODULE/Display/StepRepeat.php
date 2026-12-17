<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Display;

use AO\Markup\{Build as B, Content};
use AO\Markup\Builder\WidgetBuilder;
use AO\Markup\Node\{Keep, Node, Paragraph, Quote, Style, StyleName, Text};
use AO\Markup\Widget\{AsWidget, ExpansionContext, Widget};

/**
 * A step of a recipe that is done several times, one new item each time
 *
 * `<step-repeat times="4" item="Bracelet Circuitry"><section title="Step 3">…</section></step-repeat>`
 * is the line "Do this 4 times, each time with a new Bracelet Circuitry:" with the
 * step set off below it in a quote, both kept on one page.
 */
#[AsWidget('step-repeat', void: false, block: true)]
final class StepRepeat implements Widget {
	/**
	 * @param int    $times How often the step is done, 2 or more
	 * @param string $item  The name of the item that is new each time
	 */
	public function __construct(
		public readonly int $times,
		public readonly string $item,
	) {
	}

	public function fallback(ExpansionContext $ctx, Node ...$children): Node {
		return new Keep(
			new Paragraph(
				new Text('Do this '),
				new Style(StyleName::Strong, new Text("{$this->times} times")),
				new Text(", each time with a new {$this->item}:"),
			),
			new Quote(...$children),
		);
	}

	/** The step $content, done $times times with a new $item each time */
	public static function of(int $times, string $item, Content ...$content): WidgetBuilder {
		return B::widget(new StepRepeat($times, $item), ...$content);
	}
}
