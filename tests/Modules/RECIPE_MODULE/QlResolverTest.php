<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Format\{QlResolver, RecipeDefinition, RecipeParser, ResolvedQls, Side};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(QlResolver::class)]
#[CoversClass(ResolvedQls::class)]
class QlResolverTest extends TestCase {
	/**
	 * fragment + tool = liquid (same QL as the fragment),
	 * chip (at least half the liquid's QL) + liquid = stable (same QL as the liquid)
	 */
	public const CHAIN = <<<'JSON'
		{
			"name": "Stabilized Nanobots",
			"items": {
				"tool": { "lowId": 150922, "highId": 150922, "ql": 10 },
				"fragment": { "lowId": 136624, "highId": 136625, "minQl": 1, "maxQl": 200 },
				"liquid": { "lowId": 164953, "highId": 164954, "minQl": 1, "maxQl": 200 },
				"chip": { "lowId": 136622, "highId": 136623, "minQl": 1, "maxQl": 200 },
				"stable": { "lowId": 164955, "highId": 164956, "minQl": 1, "maxQl": 200 }
			},
			"steps": [
				{
					"result": { "item": "liquid", "ql": { "sameAs": "source" } },
					"ways": [
						{
							"source": { "item": "fragment", "consumed": true },
							"target": { "item": "tool", "consumed": false },
							"skills": [
								{ "skillId": 163, "factor": 4, "of": "source" }
							]
						}
					]
				},
				{
					"result": { "item": "stable", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "chip", "consumed": true, "minQl": { "factor": 0.5, "of": "target" } },
							"target": { "item": "liquid", "consumed": true },
							"skills": [
								{ "skillId": 160, "factor": 4.5, "of": "target" },
								{ "skillId": 125, "factor": 2.5, "of": "source" }
							]
						}
					]
				}
			]
		}
		JSON;

	/**
	 * comminutor (at least 65% of the head's QL) + head = sanctified (same QL as the head),
	 * use sanctified = a random implant (same QL as the sanctified head)
	 */
	public const TEXT_RESULT = <<<'JSON'
		{
			"name": "Half Digested Human Head",
			"items": {
				"comminutor": { "lowId": 154331, "highId": 154332, "minQl": 1, "maxQl": 200 },
				"head": { "lowId": 223568, "highId": 223569, "minQl": 1, "maxQl": 300 },
				"sanctified": { "lowId": 224040, "highId": 224041, "minQl": 1, "maxQl": 300 }
			},
			"steps": [
				{
					"result": { "item": "sanctified", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "comminutor", "consumed": true, "minQl": { "factor": 0.65, "of": "target" } },
							"target": { "item": "head", "consumed": true },
							"skills": [
								{ "skillId": 128, "factor": 7, "of": "target" }
							]
						}
					]
				},
				{
					"result": { "text": "a random Brain, Eye or Ear implant", "ql": { "sameAs": "use" } },
					"ways": [
						{
							"use": { "item": "sanctified", "consumed": true }
						}
					]
				}
			]
		}
		JSON;

	#[Test]
	public function aTextResultPassesTheQlOn(): void {
		$qls = QlResolver::resolve(self::recipe(self::TEXT_RESULT), 200);
		$this->assertSame(200, $qls->of('sanctified'));
		$this->assertSame(200, $qls->of('head'));
		$this->assertSame(130, $qls->of('comminutor'));
		$this->assertTrue($qls->isMinimum('comminutor'));
	}

	#[Test]
	public function aTextResultWithoutSameAsStopsTheChain(): void {
		$qls = QlResolver::resolve(self::recipe(str_replace(', "ql": { "sameAs": "use" }', '', self::TEXT_RESULT)), 200);
		$this->assertNull($qls->of('sanctified'));
		$this->assertNull($qls->of('head'));
	}

	#[Test]
	public function theQlGoesBackThroughTheSteps(): void {
		$qls = QlResolver::resolve(self::recipe(), 121);
		$this->assertSame(121, $qls->ql);
		$this->assertSame(121, $qls->of('stable'));
		$this->assertSame(121, $qls->of('liquid'));
		$this->assertSame(121, $qls->of('fragment'));
	}

	#[Test]
	public function aRelativeMinimumQlIsRoundedUp(): void {
		$this->assertSame(61, QlResolver::resolve(self::recipe(), 121)->of('chip'));
	}

	#[Test]
	public function aQlFromAMinimumIsMarkedAsSuch(): void {
		$qls = QlResolver::resolve(self::recipe(), 121);
		$this->assertTrue($qls->isMinimum('chip'));
		$this->assertFalse($qls->isMinimum('liquid'));
		$this->assertFalse($qls->isMinimum('tool'));
	}

	#[Test]
	public function aFixedQlStays(): void {
		$this->assertSame(10, QlResolver::resolve(self::recipe(), 121)->of('tool'));
	}

	#[Test]
	public function withoutSameAsTheChainStops(): void {
		$qls = QlResolver::resolve(self::recipe(str_replace('"result": { "item": "stable", "ql": { "sameAs": "target" } }', '"result": { "item": "stable" }', self::CHAIN)), 121);
		$this->assertSame(121, $qls->of('stable'));
		$this->assertNull($qls->of('liquid'));
		$this->assertNull($qls->of('chip'));
		$this->assertNull($qls->of('fragment'));
	}

	#[Test]
	public function theQlOfASide(): void {
		$recipe = self::recipe();
		$qls = QlResolver::resolve($recipe, 121);
		$way = $recipe->steps[1]->ways[0];
		$this->assertSame(61, $qls->side($way, Side::Source));
		$this->assertSame(121, $qls->side($way, Side::Target));
	}

	#[Test]
	public function requirementsRoundUpAndLimitsDown(): void {
		$this->assertSame(545, QlResolver::atLeast(4.5 * 121));
		$this->assertSame(540, QlResolver::atLeast(4.5 * 120));
		$this->assertSame(21, QlResolver::atLeast(0.7 * 30));
		$this->assertSame(60, QlResolver::atMost(0.5 * 121));
	}

	private static function recipe(string $json=self::CHAIN): RecipeDefinition {
		return (new RecipeParser())->parseRecipe($json);
	}
}
