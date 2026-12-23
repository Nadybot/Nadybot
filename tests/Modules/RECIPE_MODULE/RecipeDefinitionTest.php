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

	#[Test]
	public function aResultWithARangeHasNoSingleQl(): void {
		$this->assertNull((new RecipeParser())->parseRecipe(QlResolverTest::CHAIN)->singleResultQl());
	}

	#[Test]
	public function aResultWithOneQlGivesItsQl(): void {
		$this->assertSame(179, self::results(['ql' => 179])->singleResultQl());
		$this->assertSame(200, self::results(['minQl' => 200, 'maxQl' => 200])->singleResultQl());
	}

	#[Test]
	public function resultsWithDifferentSingleQlsHaveNoSingleQl(): void {
		$this->assertSame(50, self::results(['ql' => 50], ['ql' => 50])->singleResultQl());
		$this->assertNull(self::results(['ql' => 50], ['ql' => 60])->singleResultQl());
		$this->assertNull(self::results(['ql' => 50], ['minQl' => 1, 'maxQl' => 300])->singleResultQl());
	}

	/** A recipe of one step whose results have these QLs */
	private static function results(array ...$qls): RecipeDefinition {
		$items = ['tool' => ['lowId' => 1, 'highId' => 1, 'ql' => 1], 'part' => ['lowId' => 2, 'highId' => 2, 'ql' => 1]];
		$results = [];
		foreach ($qls as $i => $ql) {
			$items["result{$i}"] = ['lowId' => 10 + $i, 'highId' => 10 + $i, ...$ql];
			$results[] = ['item' => "result{$i}"];
		}
		return (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Results',
			'items' => $items,
			'steps' => [[
				...((count($results) === 1) ? ['result' => $results[0]] : ['results' => $results]),
				'ways' => [['source' => ['item' => 'tool', 'consumed' => false], 'target' => ['item' => 'part', 'consumed' => true]]],
			]],
		], \JSON_THROW_ON_ERROR));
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
