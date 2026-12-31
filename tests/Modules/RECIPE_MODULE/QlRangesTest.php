<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, QlRanges, RecipeDefinition, RecipeParser};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(QlRanges::class)]
class QlRangesTest extends TestCase {
	/** The steps of recipe 1: ncu = disconnected, recompiler = reconfigured, reconfigured + disconnected = accelerated */
	public const NCU = <<<'JSON'
		{
			"name": "Accelerated NCU Memory",
			"items": {
				"lock-pick": { "lowId": 95577, "highId": 95577, "ql": 1 },
				"ncu": { "lowId": 95520, "highId": 95520, "minQl": 120, "maxQl": 200 },
				"npi": { "lowId": 161699, "highId": 161699, "ql": 1 },
				"recompiler": { "lowId": 95518, "highId": 95519, "minQl": 108, "maxQl": 200 },
				"disconnected": { "lowId": 164602, "highId": 164601, "minQl": 1, "maxQl": 200 },
				"reconfigured": { "lowId": 164599, "highId": 164600, "minQl": 1, "maxQl": 200 },
				"accelerated": { "lowId": 164607, "highId": 164608, "minQl": 1, "maxQl": 250 }
			},
			"steps": [
				{
					"result": { "item": "disconnected", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "lock-pick", "consumed": false },
							"target": { "item": "ncu", "consumed": true }
						}
					]
				},
				{
					"result": { "item": "reconfigured", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "npi", "consumed": false },
							"target": { "item": "recompiler", "consumed": true, "maxQl": 150 }
						}
					]
				},
				{
					"result": { "item": "accelerated", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "reconfigured", "consumed": true, "minQl": { "factor": 0.9, "of": "target" } },
							"target": { "item": "disconnected", "consumed": true }
						}
					]
				}
			]
		}
		JSON;

	#[Test]
	public function aResultGetsTheRangeOfItsSide(): void {
		$items = QlRanges::narrow(self::recipe())->items;
		$this->assertEquals(new ItemRef(164_602, 164_601, minQl: 120, maxQl: 200), $items['disconnected']);
	}

	#[Test]
	public function absoluteLimitsOfTheSideCount(): void {
		$items = QlRanges::narrow(self::recipe())->items;
		$this->assertEquals(new ItemRef(164_599, 164_600, minQl: 108, maxQl: 150), $items['reconfigured']);
	}

	#[Test]
	public function theRangeGoesOnThroughTheSteps(): void {
		$items = QlRanges::narrow(self::recipe())->items;
		$this->assertEquals(new ItemRef(164_607, 164_608, minQl: 120, maxQl: 200), $items['accelerated']);
	}

	#[Test]
	public function itemsThatAreNoResultStayAsTheyAre(): void {
		$recipe = self::recipe();
		$items = QlRanges::narrow($recipe)->items;
		foreach (['lock-pick', 'ncu', 'npi', 'recompiler'] as $alias) {
			$this->assertSame($recipe->items[$alias], $items[$alias], $alias);
		}
	}

	#[Test]
	public function aRangeOutsideTheOwnOneIsIgnored(): void {
		$recipe = self::recipe(str_replace('"minQl": 120, "maxQl": 200 },', '"minQl": 220, "maxQl": 250 },', self::NCU));
		$this->assertSame($recipe->items['disconnected'], QlRanges::narrow($recipe)->items['disconnected']);
	}

	#[Test]
	public function withoutSameAsNothingChanges(): void {
		$recipe = self::recipe(str_replace(', "ql": { "sameAs": "target" }', '', self::NCU));
		$this->assertSame($recipe, QlRanges::narrow($recipe));
	}

	#[Test]
	public function theRestOfTheRecipeIsKept(): void {
		$recipe = self::recipe();
		$narrowed = QlRanges::narrow($recipe);
		$this->assertSame($recipe->name, $narrowed->name);
		$this->assertSame($recipe->steps, $narrowed->steps);
	}

	private static function recipe(string $json=self::NCU): RecipeDefinition {
		return (new RecipeParser())->parseRecipe($json);
	}
}
