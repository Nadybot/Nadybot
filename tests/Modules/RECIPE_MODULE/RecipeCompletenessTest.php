<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Format\{RecipeCompleteness, RecipeDefinition, RecipeParser};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeCompleteness::class)]
class RecipeCompletenessTest extends TestCase {
	#[Test]
	public function aRecipeWhoseQlsFollowFromItsResultIsComplete(): void {
		$this->assertTrue(RecipeCompleteness::of(self::recipe(QlResolverTest::CHAIN))->isComplete());
	}

	#[Test]
	public function withoutSameAsTheQlsBeforeAreMissing(): void {
		$recipe = self::recipe(str_replace('"result": { "item": "stable", "ql": { "sameAs": "target" } }', '"result": { "item": "stable" }', QlResolverTest::CHAIN));
		$open = RecipeCompleteness::of($recipe);
		$this->assertFalse($open->isComplete());
		$this->assertTrue($open->itemQlMissing('fragment'));
		$this->assertTrue($open->itemQlMissing('liquid'));
		$this->assertTrue($open->qlMissing($recipe->steps[1]->ways[0]->target ?? throw new \LogicException()));
		$this->assertFalse($open->itemQlMissing('chip'), 'its QL rule is relative to the liquid, which is the open one');
		$this->assertFalse($open->itemQlMissing('tool'), 'a fixed QL is known');
	}

	#[Test]
	public function anAbsoluteMinimumQlIsAQl(): void {
		$json = str_replace(
			['"result": { "item": "stable", "ql": { "sameAs": "target" } }', '"result": { "item": "liquid", "ql": { "sameAs": "source" } }', '"target": { "item": "liquid", "consumed": true }', '"source": { "item": "fragment", "consumed": true }'],
			['"result": { "item": "stable" }', '"result": { "item": "liquid" }', '"target": { "item": "liquid", "consumed": true, "minQl": 1 }', '"source": { "item": "fragment", "consumed": true, "minQl": 1 }'],
			QlResolverTest::CHAIN,
		);
		$this->assertTrue(RecipeCompleteness::of(self::recipe($json))->isComplete());
	}

	#[Test]
	public function anyQlIsAQl(): void {
		$recipe = self::recipe(QlResolverTest::ANALYZER);
		$open = RecipeCompleteness::of($recipe);
		$this->assertTrue($open->isComplete());
		$this->assertFalse($open->qlMissing($recipe->steps[1]->ways[0]->source ?? throw new \LogicException()));
	}

	#[Test]
	public function withoutAnyQlTheQlsBeforeAreMissing(): void {
		$recipe = self::recipe(str_replace('"source": { "item": "library", "consumed": true, "ql": "any" }', '"source": { "item": "library", "consumed": true }', QlResolverTest::ANALYZER));
		$open = RecipeCompleteness::of($recipe);
		$this->assertFalse($open->isComplete());
		$this->assertTrue($open->itemQlMissing('library'));
		$this->assertTrue($open->itemQlMissing('brain'));
		$this->assertFalse($open->itemQlMissing('computer'));
	}

	#[Test]
	public function anItemThatExistsInOneQlOnlyNeedsNoQl(): void {
		$this->assertTrue(RecipeCompleteness::of(self::recipe(self::single('"skills": []')))->isComplete());
	}

	#[Test]
	public function aWayWithoutSkillsIsIncomplete(): void {
		$recipe = self::recipe(self::single());
		$this->assertTrue(RecipeCompleteness::skillsMissing($recipe->steps[0]->ways[0]));
		$this->assertFalse(RecipeCompleteness::of($recipe)->isComplete());
	}

	#[Test]
	public function aSkillWithoutValueIsIncomplete(): void {
		$recipe = self::recipe(self::single('"skills": [{ "skillId": 128 }]'));
		$skill = $recipe->steps[0]->ways[0]->skills[0] ?? throw new \LogicException();
		$this->assertTrue(RecipeCompleteness::valueMissing($skill));
		$this->assertFalse(RecipeCompleteness::of($recipe)->isComplete());
	}

	#[Test]
	public function aTextResultPassesItsQlOn(): void {
		$this->assertTrue(RecipeCompleteness::of(self::recipe(str_replace(
			'"use": { "item": "sanctified", "consumed": true }',
			'"use": { "item": "sanctified", "consumed": true }, "skills": []',
			QlResolverTest::TEXT_RESULT,
		)))->isComplete());
	}

	/** A use of one item that exists in one QL, a ranged item that comes from it */
	private static function single(?string $skills=null): string {
		$skills = isset($skills) ? ", {$skills}" : '';
		return <<<JSON
			{
				"name": "Single",
				"items": {
					"box": { "lowId": 1, "highId": 1, "minQl": 1, "maxQl": 200 },
					"thing": { "lowId": 2, "highId": 3, "minQl": 1, "maxQl": 200 }
				},
				"steps": [{
					"result": { "item": "thing" },
					"ways": [{ "use": { "item": "box", "consumed": true }{$skills} }]
				}]
			}
			JSON;
	}

	private static function recipe(string $json): RecipeDefinition {
		return (new RecipeParser())->parseRecipe($json);
	}
}
