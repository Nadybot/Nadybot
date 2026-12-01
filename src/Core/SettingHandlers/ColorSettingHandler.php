<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{Attributes as NCA, Registry, Safe};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\Modules\COLORS\ColorsController;

/**
 * Class to represent a setting with a color value for NadyBot
 */
#[NCA\SettingHandler('color')]
class ColorSettingHandler extends SettingHandler {
	/** Get a displayable representation of the setting */
	public function displayValue(string $sender): InlineContent {
		$hex = self::hexOf($this->row->value ?? '');
		if ($hex === null) {
			return self::emptyValue();
		}
		return B::color($hex, $hex);
	}

	/** Describe the valid values for this setting */
	public function getDescription(): Content {
		$list = B::ul();
		foreach (static::getExampleColors() as $color => $name) {
			$list->addItem(B::format(
				'[{save}] {example} ({name})',
				save: B::cmd("settings save {$this->row->name} {$color}", 'Save it'),
				example: B::color($color, 'Example Text'),
				name: $name,
			));
		}
		return B::document(
			B::aoxml(
				"For this setting you can set any Color in the HTML Hexadecimal Color Format.\n".
				"You can change it manually with the command:\n\n{syntax}\n\n".
				'Or you can choose one of the following Colors',
				syntax: $this->saveSyntax('HTML-Color'),
			),
			$list,
		);
	}

	/** @return array<string,string> ['#CODE' => 'Name'] */
	public static function getExampleColors(): array {
		$examples = [
			'#FF0000' => 'Red',
			'#FF6666' => 'Light Red',
			'#FFCCCC' => 'Rose',
			'#FFFFFF' => 'White',
			'#808080' => 'Grey',
			'#DDDDDD' => 'Light Grey',
			'#9CC6E7' => 'Dark Grey',
			'#000000' => 'Black',
			'#FFFF00' => 'Yellow',
			'#8CB5FF' => 'Blue',
			'#00BFFF' => 'Deep Sky Blue',
			'#005F6A' => 'Petrol',
			'#00DE42' => 'Green',
			'#00F700' => 'Org Green',
			'#63AD63' => 'Pale Green',
			'#FCA712' => 'Orange',
			'#FFD700' => 'Gold',
			'#FF1493' => 'Deep Pink',
			'#EE82EE' => 'Violet',
			'#8B7355' => 'Brown',
			'#00FFFF' => 'Cyan',
			'#000080' => 'Navy Blue',
			'#FF8C00' => 'Dark Orange',
		];
		$colors = Registry::getInstance(ColorsController::class);
		$themeColors = [
			$colors->defaultHeaderColor => 'Theme Header Color',
			$colors->defaultHeader2Color => 'Theme Sub-header Color',
			$colors->defaultRoutedSysColor => 'Theme System Color',
			$colors->defaultWindowColor => 'Theme Default Color',
			$colors->defaultHighlightColor => 'Theme Highlight Color',
		];
		foreach ($themeColors as $color => $name) {
			if (!count($matches = Safe::pregMatch('/(#[a-f0-9]{6})/i', $color))) {
				continue;
			}
			$color = strtoupper($matches[1]);
			if (isset($examples[$color])) {
				continue;
			}
			$examples[$color] = $name;
		}
		return $examples;
	}

	/**
	 * Change this setting
	 *
	 * @throws UserException when the string is not a valid HTML color
	 */
	public function save(string $newValue): string {
		if (Safe::pregMatches('/^#([0-9a-f]{6})$/i', $newValue)) {
			return "<font color='{$newValue}'>";
		} elseif (Safe::pregMatches("/^<font color='#[0-9a-f]{6}'>$/i", $newValue)) {
			return $newValue;
		}
		throw new UserException(B::format(
			'<kbd>{value}</kbd> is not a valid HTML-Color (example: <i>#FF33DD</i>).',
			value: $newValue,
		));
	}

	/** The hex code of a colour setting's value (`<font color='#FFFFFF'>` or `#FFFFFF`), or null */
	public static function hexOf(string $value): ?string {
		$matches = Safe::pregMatch('/#([0-9a-f]{6})/i', $value);
		return isset($matches[1]) ? '#' . strtoupper($matches[1]) : null;
	}
}
