<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\Node\StyleName;
use Nadybot\Core\Markup\SettingTheme;
use Nadybot\Core\Modules\COLORS\ColorsController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(SettingTheme::class)]
class SettingThemeTest extends TestCase {
	/** @return iterable<string,array{StyleName}> */
	public static function styles(): iterable {
		foreach (StyleName::cases() as $style) {
			yield $style->value => [$style];
		}
	}

	/** A style added to AOMarkup must not make the theme throw an UnhandledMatchError */
	#[Test]
	#[DataProvider('styles')]
	public function knowsEveryStyle(StyleName $style): void {
		$color = (new SettingTheme(new ColorsController()))->colorOf($style);
		$this->assertTrue($color === null || preg_match('/^#[0-9A-F]{6}$/i', $color) === 1);
	}

	#[Test]
	public function showsCodeLikeEmphasis(): void {
		$colors = new ColorsController();
		$colors->defaultHighlightColor = "<font color='#123456'>";
		$theme = new SettingTheme($colors);
		$this->assertSame('#123456', $theme->colorOf(StyleName::Code));
		$this->assertSame($theme->colorOf(StyleName::Strong), $theme->colorOf(StyleName::Code));
	}

	#[Test]
	public function theExpansionStylesUseTheLibraryDefaults(): void {
		$theme = new SettingTheme(new ColorsController());
		$this->assertSame('#00DE42', $theme->colorOf(StyleName::AiColor));
		$this->assertSame('#FF6666', $theme->colorOf(StyleName::SlColor));
	}
}
