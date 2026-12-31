<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\Context\{DefaultTheme, Theme};
use AO\Markup\Node\StyleName;
use Nadybot\Core\Modules\COLORS\ColorsController;
use Nadybot\Core\Safe;

/**
 * The colours of Nadybot, from its `default_*_color` settings
 *
 * The settings store colour tags like `<font color='#89D2E8'>`; only their
 * first `#RRGGBB` is used, and anything else falls back to Nadybot's defaults.
 */
final class SettingTheme implements Theme {
	/**
	 * @param ColorsController $colors    The bot's colour settings
	 * @param bool             $colorless Set to `true` to style all semantic styles without
	 *                                    a colour, like "render colors off" did
	 * @param Theme            $default   The fallback for colours without a setting
	 */
	public function __construct(
		private ColorsController $colors,
		private bool $colorless=false,
		private Theme $default=new DefaultTheme(),
	) {
	}

	/** Colour (#RRGGBB) of a style, or null if the style is not a colour (u, i) */
	public function colorOf(StyleName $style): ?string {
		if ($this->colorless) {
			return null;
		}
		$color = match ($style) {
			StyleName::Header => $this->hex($this->colors->defaultHeaderColor),
			StyleName::Header2 => $this->hex($this->colors->defaultHeader2Color),
			// No colour of its own: StyleName::colorOf() then falls back to Strong
			StyleName::Header3 => null,
			StyleName::Strong, StyleName::Syntax, StyleName::Kbd, StyleName::Code => $this->hex($this->colors->defaultHighlightColor),
			StyleName::On => $this->hex($this->colors->defaultEnabledColor),
			StyleName::Off => $this->hex($this->colors->defaultDisabledColor),
			StyleName::Neutral => $this->hex($this->colors->defaultNeutColor),
			StyleName::Omni => $this->hex($this->colors->defaultOmniColor),
			StyleName::Clan => $this->hex($this->colors->defaultClanColor),
			StyleName::Unknown => $this->hex($this->colors->defaultUnknownColor),
			StyleName::Underline, StyleName::Italic, StyleName::Error, StyleName::Success => null,
			StyleName::Match, StyleName::Selected,
			StyleName::Black, StyleName::White, StyleName::Yellow, StyleName::Blue,
			StyleName::Green, StyleName::Red, StyleName::Orange, StyleName::Grey,
			StyleName::Cyan, StyleName::Violet,
			StyleName::AiColor, StyleName::SlColor => $this->default->colorOf($style),
		};
		return $color ?? $this->default->colorOf($style);
	}

	/** Default text colour of windows */
	public function windowColor(): string {
		return $this->hex($this->colors->defaultWindowColor)
			?? $this->default->windowColor();
	}

	/** Colour of links in targets that colour them themselves (ANSI, HTML) */
	public function linkColor(): string {
		return $this->default->linkColor();
	}

	/** Colour of the bar in front of every line of a <quote> (game, ANSI) */
	public function quoteColor(): string {
		return $this->default->quoteColor();
	}

	/** The `#RRGGBB` of the first colour in $setting, or `null` */
	private function hex(?string $setting): ?string {
		if (!isset($setting) || !count($matches = Safe::pregMatch('/#([A-Fa-f0-9]{6})/', $setting))) {
			return null;
		}
		return '#' . strtoupper($matches[1]);
	}
}
