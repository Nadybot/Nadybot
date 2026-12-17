<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use InvalidArgumentException;
use Nadybot\Modules\RECIPE_MODULE\ArulSaba\{ArulSabaRecipe, BraceletSide};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, NeededItems, QlRule, RecipeDefinition, Side, SkillRequirement};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(ArulSabaRecipe::class)]
#[CoversClass(BraceletSide::class)]
class ArulSabaRecipeTest extends TestCase {
	/** @return iterable<string,array{int,BraceletSide}> */
	public static function bracelets(): iterable {
		foreach (BraceletSide::cases() as $side) {
			for ($gems = 0; $gems <= ArulSabaRecipe::MAX_GEMS; $gems++) {
				yield "{$gems} {$side->value}" => [$gems, $side];
			}
		}
	}

	#[Test]
	#[DataProvider('bracelets')]
	public function everyBraceletGetsOneCircuitryAndOneGemPerGem(int $gems, BraceletSide $side): void {
		$recipe = self::recipe($gems, $side);
		$count = max(1, $gems);
		$this->assertCount(7 + $count + 1 + $count, $recipe->steps);
		$needed = self::amounts($recipe);
		$this->assertSame(1, $needed['adjuster']);
		$this->assertSame(1, $needed['blueprints']);
		$this->assertSame($count + 1, $needed['ingot']);
		$this->assertSame($count, $needed['wire']);
		$this->assertSame($count, $needed['sensor-wire']);
		$this->assertSame($count, $needed['junk']);
		$this->assertSame(1, $needed['furnace']);
		$this->assertSame(1, $needed['machine']);
		$this->assertSame(1, $needed['screwdriver']);
		for ($i = 1; $i <= $count; $i++) {
			$this->assertSame(1, $needed["gem-{$i}"]);
		}
		$this->assertCount(9 + $count, $needed);
	}

	#[Test]
	#[DataProvider('bracelets')]
	public function theBraceletKeepsTheQlOfItsBlueprints(int $gems, BraceletSide $side): void {
		$recipe = self::recipe($gems, $side);
		$ql = ArulSabaRecipe::BLUEPRINTS[$gems][2];
		foreach ($recipe->items as $alias => $ref) {
			if ($alias === 'balanced' || $alias === 'coated' || str_starts_with($alias, 'unfinished-')) {
				$this->assertInstanceOf(ItemRef::class, $ref);
				$this->assertSame($ql, $ref->ql, $alias);
				$this->assertSame($ref->lowId, $ref->highId, $alias);
			}
		}
	}

	#[Test]
	public function theStepsRunOncePerGemAndLiquidSilverOnceMore(): void {
		$runs = NeededItems::runs(self::recipe(5, BraceletSide::Left));
		$this->assertSame(1, $runs[0]);
		$this->assertSame(6, $runs[1]);
		for ($i = 2; $i < 7; $i++) {
			$this->assertSame(5, $runs[$i]);
		}
	}

	#[Test]
	public function eachSideHasItsOwnItems(): void {
		$left = self::recipe(5, BraceletSide::Left)->items;
		$right = self::recipe(5, BraceletSide::Right)->items;
		foreach (['adjuster', 'balanced', 'unfinished-5', 'coated'] as $alias) {
			$this->assertInstanceOf(ItemRef::class, $left[$alias]);
			$this->assertInstanceOf(ItemRef::class, $right[$alias]);
			$this->assertNotSame($left[$alias]->lowId, $right[$alias]->lowId, $alias);
		}
	}

	#[Test]
	public function theItemIdsAreTheOnesOfTheirWrist(): void {
		$this->assertEquals(new ItemRef(150_860, 150_860, ql: 80), self::recipe(1, BraceletSide::Left)->items['balanced']);
		$this->assertEquals(new ItemRef(150_862, 150_862, ql: 80), self::recipe(0, BraceletSide::Right)->items['balanced']);
		$this->assertEquals(new ItemRef(150_845, 150_845, ql: 200), self::recipe(5, BraceletSide::Left)->items['unfinished-5']);
		$this->assertEquals(new ItemRef(150_850, 150_850, ql: 200), self::recipe(5, BraceletSide::Right)->items['coated']);
	}

	#[Test]
	public function circuitryAndLiquidSilverNeed70PercentOfTheBracelet(): void {
		$recipe = self::recipe(3, BraceletSide::Left);
		$this->assertEquals(new QlRule(0.7, Side::Target), $recipe->steps[7]->ways[0]->source->minQl);
		$this->assertSame('circuitry', $recipe->steps[7]->ways[0]->source->item);
		$this->assertEquals(new QlRule(0.7, Side::Target), $recipe->steps[10]->ways[0]->source->minQl);
		$this->assertSame('liquid', $recipe->steps[10]->ways[0]->source->item);
	}

	#[Test]
	public function theGemsNeedTheSkillsOfTheirGrade(): void {
		$recipe = self::recipe(5, BraceletSide::Left);
		foreach (ArulSabaRecipe::GEM_SKILLS as $i => [$me, $ee]) {
			$skills = $recipe->steps[13 + $i]->ways[0]->skills ?? [];
			$this->assertSame([$me, $ee], array_map(static fn (SkillRequirement $skill): ?int => $skill->value, $skills));
		}
	}

	#[Test]
	public function aSixthGemIsAnError(): void {
		$this->expectException(InvalidArgumentException::class);
		self::recipe(6, BraceletSide::Left);
	}

	#[Test]
	public function aMissingGemIsAnError(): void {
		$this->expectException(InvalidArgumentException::class);
		ArulSabaRecipe::of('Test', 2, BraceletSide::Left, [new ItemRef(1, 1, ql: 80)], [new ItemRef(2, 2, ql: 80)]);
	}

	private static function recipe(int $gems, BraceletSide $side): RecipeDefinition {
		$count = max(1, $gems);
		$gemItems = [];
		$results = [];
		for ($i = 0; $i < $count; $i++) {
			$gemItems[] = new ItemRef(1_000 + $i, 1_000 + $i, ql: 80);
			$results[] = new ItemRef(2_000 + $i, 2_000 + $i, ql: 200);
		}
		return ArulSabaRecipe::of('Bracelet of Arul Saba (Test)', $gems, $side, $gemItems, $results);
	}

	/** @return array<string,int> the amount of each needed item by alias */
	private static function amounts(RecipeDefinition $recipe): array {
		$amounts = [];
		foreach (NeededItems::of($recipe)->required as $needed) {
			$amounts[$needed->alias] = $needed->amount;
		}
		return $amounts;
	}
}
