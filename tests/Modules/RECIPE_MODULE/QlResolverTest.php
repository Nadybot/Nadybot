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
	 * screwdriver + brain = library (same QL as the brain),
	 * library (any QL) + computer (any QL) = analyzer (always QL 40)
	 */
	public const ANALYZER = <<<'JSON'
		{
			"name": "Mechanical Analyzer",
			"items": {
				"screwdriver": { "lowId": 150922, "highId": 150922, "ql": 10 },
				"brain": { "lowId": 164537, "highId": 164538, "minQl": 1, "maxQl": 200 },
				"library": { "lowId": 164540, "highId": 164541, "minQl": 1, "maxQl": 200 },
				"computer": { "lowId": 156020, "highId": 156021, "minQl": 5, "maxQl": 200 },
				"analyzer": { "lowId": 164548, "highId": 164548, "ql": 40 }
			},
			"steps": [
				{
					"result": { "item": "library", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "screwdriver", "consumed": false },
							"target": { "item": "brain", "consumed": true },
							"skills": [
								{ "skillId": 126, "factor": 3.5, "of": "target" }
							]
						}
					]
				},
				{
					"result": { "item": "analyzer" },
					"ways": [
						{
							"source": { "item": "library", "consumed": true, "ql": "any" },
							"target": { "item": "computer", "consumed": true, "ql": "any" },
							"skills": [
								{ "skillId": 126, "factor": 3.5, "of": "target" }
							]
						}
					]
				}
			]
		}
		JSON;

	/** fragment + crystal = gem (same QL as the crystal), gem + fragment (a tool) = jewel (same QL as the gem) */
	public const ANY_TWICE = <<<'JSON'
		{
			"name": "Jewel",
			"items": {
				"fragment": { "lowId": 136624, "highId": 136625, "minQl": 1, "maxQl": 200 },
				"crystal": { "lowId": 136622, "highId": 136623, "minQl": 1, "maxQl": 200 },
				"gem": { "lowId": 164953, "highId": 164954, "minQl": 1, "maxQl": 200 },
				"jewel": { "lowId": 164955, "highId": 164956, "minQl": 1, "maxQl": 200 }
			},
			"steps": [
				{
					"result": { "item": "gem", "ql": { "sameAs": "source" } },
					"ways": [
						{
							"source": { "item": "fragment", "consumed": true },
							"target": { "item": "crystal", "consumed": true, "ql": "any" },
							"skills": []
						}
					]
				},
				{
					"result": { "item": "jewel", "ql": { "sameAs": "source" } },
					"ways": [
						{
							"source": { "item": "gem", "consumed": true },
							"target": { "item": "fragment", "consumed": false },
							"skills": []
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

	/**
	 * The end of building a nano (!discrecipe): rock + extractor = ore, ore + separator = carbon,
	 * carbon + displacer = program, pattern + program = prepared, disc + library = emitter,
	 * prepared (at least the emitter's QL) + emitter = nano, all in the QL of their target
	 */
	public const DISC = <<<'JSON'
		{
			"name": "Nano Crystal",
			"items": {
				"tool": { "lowId": 150281, "highId": 150276, "minQl": 1, "maxQl": 255 },
				"rock": { "lowId": 150274, "highId": 150273, "minQl": 1, "maxQl": 255 },
				"ore": { "lowId": 144770, "highId": 144767, "minQl": 1, "maxQl": 255 },
				"carbon": { "lowId": 144800, "highId": 144799, "minQl": 1, "maxQl": 255 },
				"program": { "lowId": 144801, "highId": 144802, "minQl": 1, "maxQl": 255 },
				"pattern": { "lowId": 144778, "highId": 149883, "minQl": 1, "maxQl": 255 },
				"prepared": { "lowId": 144809, "highId": 149831, "minQl": 1, "maxQl": 255 },
				"disc": { "lowId": 147348, "highId": 147348, "ql": 179 },
				"library": { "lowId": 144796, "highId": 149853, "minQl": 1, "maxQl": 255 },
				"emitter": { "lowId": 148848, "highId": 148848, "ql": 179 },
				"nano": { "lowId": 116804, "highId": 116804, "ql": 179 }
			},
			"steps": [
				{
					"result": { "item": "emitter", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "library", "consumed": false, "minQl": { "factor": 0.25, "of": "target" } },
							"target": { "item": "disc", "consumed": true }
						}
					]
				},
				{
					"result": { "item": "ore", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "tool", "consumed": false, "minQl": { "factor": 0.25, "of": "target" } },
							"target": { "item": "rock", "consumed": true }
						}
					]
				},
				{
					"result": { "item": "carbon", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "tool", "consumed": false },
							"target": { "item": "ore", "consumed": true }
						}
					]
				},
				{
					"result": { "item": "program", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "tool", "consumed": false },
							"target": { "item": "carbon", "consumed": true }
						}
					]
				},
				{
					"result": { "item": "prepared", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "pattern", "consumed": true, "minQl": { "factor": 0.25, "of": "target" } },
							"target": { "item": "program", "consumed": true }
						}
					]
				},
				{
					"result": { "item": "nano", "ql": { "sameAs": "target" } },
					"ways": [
						{
							"source": { "item": "prepared", "consumed": true, "minQl": { "factor": 1, "of": "target" } },
							"target": { "item": "emitter", "consumed": true }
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
	public function aRelativeMinimumQlIsRoundedDown(): void {
		$this->assertSame(60, QlResolver::resolve(self::recipe(), 121)->of('chip'));
	}

	#[Test]
	public function aQlFromAMinimumIsMarkedAsSuch(): void {
		$qls = QlResolver::resolve(self::recipe(), 121);
		$this->assertTrue($qls->isMinimum('chip'));
		$this->assertFalse($qls->isMinimum('liquid'));
		$this->assertFalse($qls->isMinimum('tool'));
	}

	#[Test]
	public function aMinimumIsPassedOnBySameAs(): void {
		$qls = QlResolver::resolve(self::recipe(self::DISC), 179);
		foreach (['prepared', 'program', 'carbon', 'ore', 'rock'] as $alias) {
			$this->assertSame(179, $qls->of($alias), $alias);
			$this->assertTrue($qls->isMinimum($alias), $alias);
		}
	}

	#[Test]
	public function anExactQlStaysExactThroughSameAs(): void {
		$qls = QlResolver::resolve(self::recipe(self::DISC), 179);
		$this->assertFalse($qls->isMinimum('nano'));
		$this->assertFalse($qls->isMinimum('emitter'));
		$this->assertFalse($qls->isMinimum('disc'));
	}

	#[Test]
	public function aMinimumIsNeverBelowTheQlRangeOfTheItem(): void {
		$json = str_replace('"chip": { "lowId": 136622, "highId": 136623, "minQl": 1,', '"chip": { "lowId": 136622, "highId": 136623, "minQl": 100,', self::CHAIN);
		$qls = QlResolver::resolve(self::recipe($json), 121);
		$this->assertSame(100, $qls->of('chip'));
		$this->assertTrue($qls->isMinimum('chip'));
	}

	#[Test]
	public function aUseOfAnyQlNeedsTheLowestQlOfTheItem(): void {
		$qls = QlResolver::resolve(self::recipe(self::ANALYZER), 40);
		$this->assertSame(5, $qls->of('computer'));
		$this->assertTrue($qls->isMinimum('computer'));
		$this->assertTrue($qls->isAny('computer'));
		$this->assertFalse($qls->isAny('screwdriver'));
	}

	#[Test]
	public function theLowestQlOfAnyQlIsPassedOnBySameAs(): void {
		$qls = QlResolver::resolve(self::recipe(self::ANALYZER), 40);
		foreach (['library', 'brain'] as $alias) {
			$this->assertSame(1, $qls->of($alias), $alias);
			$this->assertTrue($qls->isMinimum($alias), $alias);
			$this->assertTrue($qls->isAny($alias), $alias);
		}
	}

	#[Test]
	public function aRuleRelativeToAnyQlStartsFromItsLowestQl(): void {
		$json = str_replace('"source": { "item": "library", "consumed": true, "ql": "any" }', '"source": { "item": "library", "consumed": true, "minQl": { "factor": 2, "of": "target" } }', self::ANALYZER);
		$this->assertSame(10, QlResolver::resolve(self::recipe($json), 40)->of('library'));
	}

	#[Test]
	public function anyQlDoesNotReplaceAKnownQl(): void {
		$json = str_replace('"target": { "item": "fragment", "consumed": false }', '"target": { "item": "fragment", "consumed": false, "ql": "any" }', self::ANY_TWICE);
		$qls = QlResolver::resolve(self::recipe($json), 150);
		$this->assertSame(150, $qls->of('fragment'));
		$this->assertFalse($qls->isMinimum('fragment'));
		$this->assertFalse($qls->isAny('fragment'));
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
		$this->assertSame(60, $qls->side($way, Side::Source));
		$this->assertSame(121, $qls->side($way, Side::Target));
	}

	#[Test]
	public function skillsRoundUpAndQlLimitsDown(): void {
		$this->assertSame(545, QlResolver::atLeast(4.5 * 121));
		$this->assertSame(540, QlResolver::atLeast(4.5 * 120));
		$this->assertSame(21, QlResolver::atLeast(0.7 * 30));
		$this->assertSame(60, QlResolver::atMost(0.5 * 121));
		// The Symbol Library for the Instruction Disc (Feeble Guardbot) of QL 90
		$this->assertSame(22, QlResolver::minQl(0.25 * 90));
		$this->assertSame(21, QlResolver::minQl(0.7 * 30));
		$this->assertSame(1, QlResolver::minQl(0.25 * 1));
	}

	private static function recipe(string $json=self::CHAIN): RecipeDefinition {
		return (new RecipeParser())->parseRecipe($json);
	}
}
