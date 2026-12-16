<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Display\{ConsumedMark, ItemDisplay, MarkStyle, RecipeDisplay, SkillsDisplay, StepLayout};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeDisplay::class)]
#[CoversClass(ConsumedMark::class)]
class RecipeDisplayPreferencesTest extends TestCase {
	#[Test]
	public function withoutValuesEverythingIsTheDefault(): void {
		$this->assertEquals(new RecipeDisplay(), RecipeDisplay::from(static fn (string $name): ?string => null));
	}

	#[Test]
	public function theDefaultsAreTheDisplayOfToday(): void {
		$display = new RecipeDisplay();
		$this->assertSame(StepLayout::Horizontal, $display->layout);
		$this->assertSame(ItemDisplay::TextOnly, $display->steps);
		$this->assertSame(ItemDisplay::TextOnly, $display->ingredients);
		$this->assertTrue($display->limits);
		$this->assertSame(SkillsDisplay::Detailed, $display->skills);
		$this->assertSame(ConsumedMark::NotConsumed, $display->consumedMark);
		$this->assertSame(MarkStyle::SuffixText, $display->consumedStyle);
		$this->assertSame(MarkStyle::SuffixText, $display->notConsumedStyle);
	}

	#[Test]
	public function everyPreferenceIsRead(): void {
		$values = [
			RecipeDisplay::LAYOUT => 'vertical',
			RecipeDisplay::STEPS => 'icon-above',
			RecipeDisplay::INGREDIENTS => 'icon-only',
			RecipeDisplay::LIMITS => 'hide',
			RecipeDisplay::SKILLS => 'one-line',
			RecipeDisplay::CONSUMED_MARK => 'both',
			RecipeDisplay::CONSUMED_STYLE => 'prefix-symbol',
			RecipeDisplay::NOT_CONSUMED_STYLE => 'parentheses',
		];
		$this->assertSame(RecipeDisplay::PREFERENCES, array_keys($values));
		$this->assertEquals(
			new RecipeDisplay(
				layout: StepLayout::Vertical,
				steps: ItemDisplay::IconAbove,
				ingredients: ItemDisplay::IconOnly,
				limits: false,
				skills: SkillsDisplay::OneLine,
				consumedMark: ConsumedMark::Both,
				consumedStyle: MarkStyle::PrefixSymbol,
				notConsumedStyle: MarkStyle::Parentheses,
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
	public function theMarkDependsOnWhetherTheItemIsUsedUp(): void {
		$this->assertTrue(ConsumedMark::NotConsumed->marks(consumed: false));
		$this->assertFalse(ConsumedMark::NotConsumed->marks(consumed: true));
		$this->assertTrue(ConsumedMark::Consumed->marks(consumed: true));
		$this->assertFalse(ConsumedMark::Consumed->marks(consumed: false));
		$this->assertTrue(ConsumedMark::Both->marks(consumed: true));
		$this->assertTrue(ConsumedMark::Both->marks(consumed: false));
	}

	#[Test]
	public function eachKindHasItsStyle(): void {
		$display = new RecipeDisplay(consumedStyle: MarkStyle::PrefixSymbol, notConsumedStyle: MarkStyle::Parentheses);
		$this->assertSame(MarkStyle::PrefixSymbol, $display->style(consumed: true));
		$this->assertSame(MarkStyle::Parentheses, $display->style(consumed: false));
	}

	#[Test]
	public function bothKindsInTheSameStyleAreAmbiguous(): void {
		$this->assertTrue((new RecipeDisplay(consumedMark: ConsumedMark::Both))->marksAmbiguously());
		$this->assertFalse((new RecipeDisplay(consumedMark: ConsumedMark::Both, consumedStyle: MarkStyle::SuffixSymbol))->marksAmbiguously());
		$this->assertFalse((new RecipeDisplay())->marksAmbiguously());
	}
}
