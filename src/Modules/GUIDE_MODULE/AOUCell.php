<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use AO\Markup\Node\Align;

/** A cell of a table in an AO-Universe guide */
class AOUCell {
	public readonly Align $align;

	/** @var int<1,max> */
	public readonly int $colspan;

	/**
	 * The parameters are optional words and up to 4 numbers: "middle,center,0,8,650,30" is
	 * the vertical and horizontal alignment, the rowspan, colspan, width and height
	 */
	public function __construct(
		public readonly BBCodeNode $node,
		public readonly AOUFlow $content,
	) {
		$params = array_map(trim(...), explode(',', strtolower($node->param)));
		$this->align = match (true) {
			in_array('right', $params, true) => Align::Right,
			in_array('center', $params, true) => Align::Center,
			default => Align::Left,
		};
		$numbers = array_values(array_filter($params, ctype_digit(...)));
		$this->colspan = max(1, min(20, (int)($numbers[1] ?? 1)));
	}
}
