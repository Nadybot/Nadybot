<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Display\{ItemDisplay, MarkStyle, RecipeDisplay, SkillsDisplay, StepLayout};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeDisplay::class)]
class RecipeDisplayPreferencesTest extends TestCase {
	#[Test]
	public function withoutValuesEverythingIsTheDefault(): void {
		$this->assertEquals(new RecipeDisplay(), RecipeDisplay::from(static fn (string $name): ?string => null));
	}

	#[Test]
	public function theDefaultsAreTheOnesOfTheSettings(): void {
		$display = new RecipeDisplay();
		$this->assertSame(StepLayout::Horizontal, $display->layout);
		$this->assertSame(ItemDisplay::IconAbove, $display->steps);
		$this->assertSame(ItemDisplay::TextOnly, $display->ingredients);
		$this->assertTrue($display->limits);
		$this->assertSame(SkillsDisplay::Detailed, $display->skills);
		$this->assertSame(MarkStyle::None, $display->consumedStyle);
		$this->assertSame(MarkStyle::SuffixText, $display->notConsumedStyle);
		$this->assertFalse($display->searchResults);
	}

	#[Test]
	public function everyPreferenceIsRead(): void {
		$values = [
			RecipeDisplay::LAYOUT => 'vertical',
			RecipeDisplay::STEPS => 'icon-left',
			RecipeDisplay::INGREDIENTS => 'icon-only',
			RecipeDisplay::LIMITS => 'hide',
			RecipeDisplay::SKILLS => 'one-line',
			RecipeDisplay::CONSUMED_STYLE => 'prefix-symbol',
			RecipeDisplay::NOT_CONSUMED_STYLE => 'parentheses',
			RecipeDisplay::SEARCH_RESULTS => 'show',
		];
		$this->assertSame(RecipeDisplay::PREFERENCES, array_keys($values));
		$this->assertEquals(
			new RecipeDisplay(
				layout: StepLayout::Vertical,
				steps: ItemDisplay::IconLeft,
				ingredients: ItemDisplay::IconOnly,
				limits: false,
				skills: SkillsDisplay::OneLine,
				consumedStyle: MarkStyle::PrefixSymbol,
				notConsumedStyle: MarkStyle::Parentheses,
				searchResults: true,
			),
			RecipeDisplay::from(static fn (string $name): ?string => $values[$name] ?? null),
		);
	}

	#[Test]
	public function anInvalidValueKeepsTheDefault(): void {
		$display = RecipeDisplay::from(static fn (string $name): string => 'nonsense');
		$this->assertEquals(new RecipeDisplay(), $display);
	}

	#[Test]
	public function eachKindHasItsStyle(): void {
		$display = new RecipeDisplay(consumedStyle: MarkStyle::PrefixSymbol, notConsumedStyle: MarkStyle::Parentheses);
		$this->assertSame(MarkStyle::PrefixSymbol, $display->style(consumed: true));
		$this->assertSame(MarkStyle::Parentheses, $display->style(consumed: false));
	}
}
