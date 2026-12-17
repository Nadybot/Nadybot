<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use InvalidArgumentException;
use Nadybot\Modules\RECIPE_MODULE\ArulSaba\{ArulSabaRecipe, BraceletSide};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, NeededItems, QlRule, RecipeDefinition, RecipeParser, Side, SkillRequirement};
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
		$this->assertCount(1 + min(2, $count) + 1 + $count, $recipe->steps);
		$needed = self::amounts($recipe);
		$this->assertSame(1, $needed['adjuster']);
		$this->assertSame(1, $needed['blueprints']);
		$this->assertSame($count, $needed['circuitry']);
		$this->assertSame(1, $needed['liquid']);
		for ($i = 1; $i <= $count; $i++) {
			$this->assertSame(1, $needed["gem-{$i}"]);
		}
		$this->assertCount(4 + $count, $needed);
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
	public function everyStepRunsOnce(): void {
		$this->assertSame(array_fill(0, 9, 1), NeededItems::runs(self::recipe(5, BraceletSide::Left)));
	}

	/** @return iterable<string,array{int,string,int}> */
	public static function ingredientRecipes(): iterable {
		yield 'Bracelet Circuitry' => [ArulSabaRecipe::CIRCUITRY_RECIPE, 'circuitry', 150_928];
		yield 'Liquid Silver' => [1_337, 'liquid', 150_913];
	}

	#[Test]
	#[DataProvider('ingredientRecipes')]
	public function theRecipeOfAnIngredientMakesIt(int $id, string $alias, int $lowId): void {
		$recipe = (new RecipeParser())->parseRecipe(file_get_contents(__DIR__ . "/../../../src/Modules/RECIPE_MODULE/recipes/{$id}.json"));
		$made = $recipe->items[$recipe->steps[count($recipe->steps) - 1]->results[0]->item] ?? null;
		$this->assertInstanceOf(ItemRef::class, $made);
		$this->assertSame($lowId, $made->lowId);
		$needed = self::recipe(1, BraceletSide::Left)->items[$alias];
		$this->assertInstanceOf(ItemRef::class, $needed);
		$this->assertSame([$made->lowId, $made->highId], [$needed->lowId, $needed->highId]);
	}

	#[Test]
	public function eachSideHasItsOwnItems(): void {
		$left = self::recipe(5, BraceletSide::Left)->items;
		$right = self::recipe(5, BraceletSide::Right)->items;
		foreach (['adjuster', 'balanced', 'unfinished', 'coated'] as $alias) {
			$this->assertInstanceOf(ItemRef::class, $left[$alias]);
			$this->assertInstanceOf(ItemRef::class, $right[$alias]);
			$this->assertNotSame($left[$alias]->lowId, $right[$alias]->lowId, $alias);
		}
	}

	#[Test]
	public function theItemIdsAreTheOnesOfTheirWrist(): void {
		$this->assertEquals(new ItemRef(150_860, 150_860, ql: 80), self::recipe(1, BraceletSide::Left)->items['balanced']);
		$this->assertEquals(new ItemRef(150_862, 150_862, ql: 80), self::recipe(0, BraceletSide::Right)->items['balanced']);
		$this->assertEquals(new ItemRef(150_845, 150_845, ql: 200), self::recipe(5, BraceletSide::Left)->items['unfinished']);
		$this->assertEquals(new ItemRef(150_850, 150_850, ql: 200), self::recipe(5, BraceletSide::Right)->items['coated']);
	}

	#[Test]
	public function circuitryAndLiquidSilverNeed70PercentOfTheBracelet(): void {
		$recipe = self::recipe(3, BraceletSide::Left);
		$this->assertEquals(new QlRule(0.7, Side::Target), $recipe->steps[1]->ways[0]->source->minQl);
		$this->assertSame('circuitry', $recipe->steps[1]->ways[0]->source->item);
		$this->assertEquals(new QlRule(0.7, Side::Target), $recipe->steps[3]->ways[0]->source->minQl);
		$this->assertSame('liquid', $recipe->steps[3]->ways[0]->source->item);
	}

	#[Test]
	public function theGemsNeedTheSkillsOfTheirGrade(): void {
		$recipe = self::recipe(5, BraceletSide::Left);
		foreach (ArulSabaRecipe::GEM_SKILLS as $i => [$me, $ee]) {
			$skills = $recipe->steps[4 + $i]->ways[0]->skills ?? [];
			$this->assertSame([$me, $ee], array_map(static fn (SkillRequirement $skill): ?int => $skill->value, $skills));
		}
	}

	#[Test]
	#[DataProvider('bracelets')]
	public function theFurtherCircuitriesAreOneStepDoneOncePerFurtherGem(int $gems, BraceletSide $side): void {
		$recipe = self::recipe($gems, $side);
		$count = max(1, $gems);
		$unfinished = ArulSabaRecipe::UNFINISHED[$side->value][$gems];
		$this->assertEquals(new ItemRef($unfinished[0], $unfinished[0], ql: ArulSabaRecipe::BLUEPRINTS[$gems][2]), $recipe->items['unfinished-1']);
		$this->assertSame('balanced', $recipe->steps[1]->ways[0]->target->item);
		if ($count === 1) {
			$this->assertArrayNotHasKey('unfinished', $recipe->items);
			return;
		}
		$step = $recipe->steps[2];
		$this->assertSame($count - 1, $step->times);
		$this->assertSame(Side::Source, $step->repeats);
		$this->assertSame('circuitry', $step->ways[0]->source->item);
		$this->assertSame('unfinished-1', $step->ways[0]->target->item);
		$this->assertSame('unfinished', $step->results[0]->item);
		$last = $recipe->items['unfinished'];
		$this->assertInstanceOf(ItemRef::class, $last);
		$this->assertSame($unfinished[$count - 1], $last->lowId);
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
