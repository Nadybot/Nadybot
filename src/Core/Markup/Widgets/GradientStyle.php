<?php declare(strict_types=1);

namespace Nadybot\Core\Markup\Widgets;

/** Predefined colour sequences of a <gradient> */
enum GradientStyle: string {
	/**
	 * The colours of the style, in the form #RRGGBB
	 *
	 * @return non-empty-list<string>
	 */
	public function colors(): array {
		return match ($this) {
			self::Rainbow => ['#FF0000', '#FFA500', '#FFFF00', '#00BB00', '#6666FF', '#EE82EE'],
		};
	}

	/** What stands for the style where text has no colours, like in Discord */
	public function emoji(): string {
		return match ($this) {
			self::Rainbow => "\u{1F308}",
		};
	}

	/** Red, orange, yellow, green, blue and violet, over and over again */
	case Rainbow = 'rainbow';
}
