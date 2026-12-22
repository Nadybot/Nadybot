<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Core\Types\Skill;
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, ItemSources, RecipeDefinition, RecipeParser, SkillRequirement};
use PHPUnit\Framework\Attributes\{CoversNothing, DataProvider, Test};
use PHPUnit\Framework\TestCase;

/**
 * Facts of the shipped recipe data that were lost once when the recipe files
 * were merged by hand
 */
#[CoversNothing]
class RecipeDataTest extends TestCase {
	private const RECIPES = __DIR__ . '/../../../src/Modules/RECIPE_MODULE/recipes';

	/** @return iterable<string,array{int}> */
	public static function relocatingRobotRecipes(): iterable {
		yield 'recipe 54' => [54];
		yield 'recipe 1269' => [1_269];
		yield 'recipe 1270' => [1_270];
		yield 'recipe 1271' => [1_271];
		yield 'recipe 1858' => [1_858];
	}

	#[Test]
	#[DataProvider('relocatingRobotRecipes')]
	public function theBaseRobotOfARelocatingRobotRecipeIsSoldInTheTradeskillStores(int $id): void {
		$base = self::recipe($id)->items['base'] ?? null;
		$this->assertInstanceOf(ItemRef::class, $base, "recipe {$id} has no base robot");
		$this->assertContains(
			'RK Store - Tradeskill',
			array_map(static fn ($source): string => $source->name, self::sources($base->lowId)?->sources ?? []),
			"item_sources.json has no tradeskill store for the base robot {$base->lowId}/{$base->highId}",
		);
	}

	#[Test]
	public function theBrokenKatanaIsUpgradedWithARobotThatIsNotUsedUp(): void {
		$recipe = self::recipe(1_860);
		$this->assertSame('Improved Immortal Katana from a Broken Immortal Katana', $recipe->name);
		$this->assertSame(52, $recipe->partOf);
		$this->assertCount(1, $recipe->steps);
		$way = $recipe->steps[0]->ways[0] ?? null;
		$this->assertNotNull($way);
		$robot = $recipe->items[$way->source->item] ?? null;
		$this->assertInstanceOf(ItemRef::class, $robot);
		$this->assertSame([155_593, 155_594], [$robot->lowId, $robot->highId]);
		$this->assertFalse($way->source->consumed, 'the robot is used again');
		$katana = $recipe->items[$way->target?->item ?? ''] ?? null;
		$this->assertInstanceOf(ItemRef::class, $katana);
		$this->assertSame(154_907, $katana->lowId);
		$this->assertTrue($way->target->consumed);
		$this->assertEqualsCanonicalizing([
			new SkillRequirement(Skill::MechEngi, factor: 3.5),
			new SkillRequirement(Skill::WeaponSmt, factor: 4.5),
		], array_map(
			static fn (SkillRequirement $skill): SkillRequirement => new SkillRequirement($skill->skill, factor: $skill->factor),
			$way->skills ?? [],
		));
	}

	private static function recipe(int $id): RecipeDefinition {
		$recipe = (new RecipeParser())->parseRecipe((string)file_get_contents(self::RECIPES . "/{$id}.json"));
		return $recipe;
	}

	private static function sources(int $lowId): ?ItemSources {
		$parser = new RecipeParser();
		$entries = $parser->parseItemSources((string)file_get_contents(dirname(self::RECIPES) . '/item_sources.json'));
		foreach ($entries as $entry) {
			if ($entry->lowId === $lowId) {
				return $entry;
			}
		}
		return null;
	}
}
