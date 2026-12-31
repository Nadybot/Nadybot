<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use AO\Markup\{Build as B, InlineContent};

/** What the text of an AO-Universe guide looks like at one position */
class AOUStyle {
	/** Text of at least this size is a heading, normal text is about 10 */
	private const int HEADING_SIZE = 14;

	/** The colours that are elements of AoXML */
	private const array ELEMENTS = [
		'black', 'white', 'yellow', 'blue', 'green', 'red', 'orange', 'grey', 'cyan', 'violet',
	];

	/** Other names of HTML colours, black and other very dark ones are not readable in the game */
	private const array COLORS = [
		'aqua' => '#00FFFF',
		'brown' => '#A52A2A',
		'crimson' => '#DC143C',
		'darkgray' => '#A9A9A9',
		'darkgreen' => '#006400',
		'darkorange' => '#FF8C00',
		'darkred' => '#8B0000',
		'fuchsia' => '#FF00FF',
		'gold' => '#FFD700',
		'gray' => '#808080',
		'greenyellow' => '#ADFF2F',
		'khaki' => '#F0E68C',
		'lightblue' => '#ADD8E6',
		'lightgreen' => '#90EE90',
		'lightgrey' => '#D3D3D3',
		'lightyellow' => '#FFFFE0',
		'lime' => '#00FF00',
		'limegreen' => '#32CD32',
		'magenta' => '#FF00FF',
		'orangered' => '#FF4500',
		'pink' => '#FFC0CB',
		'purple' => '#800080',
		'silver' => '#C0C0C0',
		'skyblue' => '#87CEEB',
		'tan' => '#D2B48C',
		'tomato' => '#FF6347',
		'turquoise' => '#40E0D0',
		'yellowgreen' => '#9ACD32',
	];

	/** @param bool $plain Ignore everything else, for text that gets its look from what it is in */
	public function __construct(
		public readonly bool $bold=false,
		public readonly bool $italic=false,
		public readonly bool $underlined=false,
		public readonly ?string $color=null,
		public readonly int $size=0,
		public readonly bool $plain=false,
	) {
	}

	/** The style inside a tag; tags that are not about style don't change it */
	public function with(BBCodeNode $tag): self {
		$param = strtolower(trim($tag->param, " \"'"));
		return new self(
			bold: $this->bold || $tag->name === 'b',
			italic: $this->italic || $tag->name === 'i',
			underlined: $this->underlined || $tag->name === 'u',
			color: $tag->name === 'color' ? (self::color($param) ?? $this->color) : $this->color,
			size: $tag->name === 'size' ? (int)$param : $this->size,
			plain: $this->plain,
		);
	}

	public function isHeading(): bool {
		return $this->size >= self::HEADING_SIZE;
	}

	/** Put a piece of text into this style */
	public function apply(string|InlineContent $piece): InlineContent {
		$piece = B::text($piece);
		if ($this->plain) {
			return $piece;
		}
		if ($this->color !== null) {
			$piece = str_starts_with($this->color, '#')
				? B::color($this->color, $piece)
				: B::style($this->color, $piece);
		}
		if ($this->underlined) {
			$piece = B::u($piece);
		}
		if ($this->italic) {
			$piece = B::i($piece);
		}
		return $this->bold ? B::strong($piece) : $piece;
	}

	/** The element or #RRGGBB of a colour, or null if we don't know it */
	private static function color(string $color): ?string {
		if (in_array($color, self::ELEMENTS, true)) {
			return $color;
		}
		return self::COLORS[$color] ?? (str_starts_with($color, '#') ? $color : null);
	}
}
