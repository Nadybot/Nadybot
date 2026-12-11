<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, RecipeDefinition, RecipeParser};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeDefinition::class)]
class RecipeDefinitionTest extends TestCase {
	#[Test]
	public function theResultLimitsTheQl(): void {
		$recipe = (new RecipeParser())->parseRecipe(QlResolverTest::CHAIN);
		$this->assertSame([164_955], self::lowIds($recipe->resultQlItems()));
	}

	#[Test]
	public function aTextResultIsLimitedByTheItemItHasTheQlOf(): void {
		$recipe = (new RecipeParser())->parseRecipe(QlResolverTest::TEXT_RESULT);
		$this->assertSame([224_040], self::lowIds($recipe->resultQlItems()));
	}

	#[Test]
	public function aTextResultWithoutQlLimitsNothing(): void {
		$recipe = (new RecipeParser())->parseRecipe(str_replace(', "ql": { "sameAs": "use" }', '', QlResolverTest::TEXT_RESULT));
		$this->assertSame([], $recipe->resultQlItems());
	}

	/**
	 * @param list<ItemRef> $refs
	 *
	 * @return list<int>
	 */
	private static function lowIds(array $refs): array {
		return array_map(static fn (ItemRef $ref): int => $ref->lowId, $refs);
	}
}
