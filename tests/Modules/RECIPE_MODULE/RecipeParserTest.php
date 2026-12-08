<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Closure;
use Nadybot\Core\Types\Skill;
use Nadybot\Modules\RECIPE_MODULE\Format\{InvalidRecipeException, MetaRecipeDefinition, QlRule, RecipeParser, Side};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeParser::class)]
class RecipeParserTest extends TestCase {
	#[Test]
	public function readsARecipeWithAllFields(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::fixture('779.json'));
		$this->assertSame('Perfected Diamondine Kick Pistol', $recipe->name);
		$this->assertSame('Illork', $recipe->author);
		$this->assertSame(['pistol', 'iapu', 'screwdriver', 'lowrecoil', 'perfected'], array_keys($recipe->items));
		$this->assertSame(250, $recipe->items['iapu']->ql);
		$this->assertCount(2, $recipe->steps);
		$this->assertNull($recipe->steps[0]->ways[0]->skills, 'no skills key means unknown');

		$way = $recipe->steps[1]->ways[0];
		$this->assertSame('screwdriver', $way->source->item);
		$this->assertFalse($way->source->consumed);
		$this->assertTrue($way->target->consumed);
		$this->assertNotNull($way->skills);
		$this->assertSame(Skill::WeaponSmt, $way->skills[0]->skill);
		$this->assertSame(2_250, $way->skills[0]->value);
	}

	#[Test]
	public function readsAlternativesAndQlRanges(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::fixture('102.json'));
		$this->assertNull($recipe->author);
		$this->assertSame('You can right-click the hat to upgrade it up to QL 50.', $recipe->notes);
		$this->assertSame(20, $recipe->items['repairman']->minQl);
		$this->assertSame(50, $recipe->items['repairman']->maxQl);
		$this->assertCount(2, $recipe->steps[2]->ways);
		$this->assertSame(Side::Target, $recipe->steps[2]->result->ql?->sameAs);
	}

	#[Test]
	public function readsRelativeQlsAndSkillFactors(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['ways'][0]['source']['minQl'] = ['factor' => 0.6, 'of' => 'target'];
			$r['steps'][0]['ways'][0]['source']['maxQl'] = 200;
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 125, 'factor' => 4.5, 'of' => 'target']];
		})));
		$way = $recipe->steps[0]->ways[0];
		$this->assertEquals(new QlRule(0.6, Side::Target), $way->source->minQl);
		$this->assertSame(200, $way->source->maxQl);
		$this->assertNotNull($way->skills);
		$this->assertSame(Skill::MechEngi, $way->skills[0]->skill);
		$this->assertSame(4.5, $way->skills[0]->factor);
		$this->assertSame(Side::Target, $way->skills[0]->of);
	}

	#[Test]
	public function anEmptySkillListMeansNoSkillIsNeeded(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['ways'][0]['skills'] = [];
		})));
		$this->assertSame([], $recipe->steps[0]->ways[0]->skills);
	}

	#[Test]
	public function aSkillWithoutValueIsNeededButNotHowMuch(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 160], ['skillId' => 163, 'value' => 500]];
		})));
		$skills = $recipe->steps[0]->ways[0]->skills;
		$this->assertNotNull($skills);
		$this->assertSame(Skill::NanoProgramming, $skills[0]->skill);
		$this->assertFalse($skills[0]->isKnown());
		$this->assertTrue($skills[1]->isKnown());
	}

	#[Test]
	public function aFileWithoutItemsAndStepsIsAMetaRecipe(): void {
		$meta = (new RecipeParser())->parse('{"name": "Crepuscule Armor", "author": "Nady", "partOf": 7, "notes": "Very <strong>nice</strong>."}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$this->assertSame('Crepuscule Armor', $meta->name);
		$this->assertSame('Nady', $meta->author);
		$this->assertSame(7, $meta->partOf);
	}

	#[Test]
	public function aRecipeCanBePartOfAMetaRecipe(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['partOf'] = 36;
		})));
		$this->assertSame(36, $recipe->partOf);
	}

	#[Test]
	public function aStepCanBeRepeated(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['times'] = 9;
		})));
		$this->assertSame(9, $recipe->steps[0]->times);
		$this->assertSame(1, (new RecipeParser())->parseRecipe(self::encode(self::minimal()))->steps[0]->times);
	}

	/** @return iterable<string,array{string,string}> */
	public static function brokenMetaRecipes(): iterable {
		yield 'unknown field' => ['{"name": "X", "parts": [1]}', 'unknown field parts'];
		yield 'bad partOf' => ['{"name": "X", "partOf": "36"}', 'partOf: must be a recipe ID'];
		yield 'no name' => ['{"author": "X"}', 'name is missing'];
		yield 'items without steps' => ['{"name": "X", "items": {}}', 'steps is missing'];
	}

	#[Test]
	#[DataProvider('brokenMetaRecipes')]
	public function rejectsBrokenMetaRecipes(string $json, string $error): void {
		$this->expectException(InvalidRecipeException::class);
		$this->expectExceptionMessage($error);
		(new RecipeParser())->parse($json);
	}

	#[Test]
	public function parseRecipeRejectsMetaRecipes(): void {
		$this->expectException(InvalidRecipeException::class);
		(new RecipeParser())->parseRecipe('{"name": "Crepuscule Armor"}');
	}

	#[Test]
	public function acceptsAoXmlNotes(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['notes'] = 'Use a <item id="150922" ql="10">Screwdriver</item>, see <cmd>recipe 51</cmd>.';
		})));
		$this->assertNotNull($recipe->notes);
	}

	/** @return iterable<string,array{Closure(array<string,mixed>&):void,string}> */
	public static function brokenRecipes(): iterable {
		yield 'no name' => [static function (array &$r): void {
			unset($r['name']);
		}, 'name is missing'];
		yield 'unknown field' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['source']['consumd'] = true;
		}, 'steps[0].ways[0].source: unknown field consumd'];
		yield 'consumed missing' => [static function (array &$r): void {
			unset($r['steps'][0]['ways'][0]['target']['consumed']);
		}, 'steps[0].ways[0].target: consumed is missing'];
		yield 'consumed not a boolean' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['consumed'] = 1;
		}, 'steps[0].ways[0].target.consumed: must be true or false'];
		yield 'unknown alias' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['source']['item'] = 'hammer';
		}, "steps[0].ways[0].source.item: 'hammer' is not an alias from items"];
		yield 'bad alias' => [static function (array &$r): void {
			$r['items']['a b'] = $r['items']['tool'];
		}, 'items.a b: an alias consists of letters, digits, _ and - only'];
		yield 'no QL' => [static function (array &$r): void {
			unset($r['items']['tool']['ql']);
		}, 'items.tool: an item needs either ql, or minQl and maxQl'];
		yield 'QL and QL range' => [static function (array &$r): void {
			$r['items']['tool']['minQl'] = 1;
		}, 'items.tool: give either ql, or minQl and maxQl, not both'];
		yield 'half a QL range' => [static function (array &$r): void {
			unset($r['items']['tool']['ql']);
			$r['items']['tool']['minQl'] = 1;
		}, 'items.tool: an item needs either ql, or minQl and maxQl'];
		yield 'QL range upside down' => [static function (array &$r): void {
			unset($r['items']['tool']['ql']);
			$r['items']['tool']['minQl'] = 200;
			$r['items']['tool']['maxQl'] = 100;
		}, 'items.tool: minQl 200 is higher than maxQl 100'];
		yield 'QL 0' => [static function (array &$r): void {
			$r['items']['tool']['ql'] = 0;
		}, 'items.tool.ql: must be a QL of 1 or more'];
		yield 'unknown skill' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 99_999, 'value' => 1]];
		}, 'steps[0].ways[0].skills[0].skillId: 99999 is not a known skill ID'];
		yield 'skill by name' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 'ME', 'value' => 1]];
		}, 'steps[0].ways[0].skills[0].skillId: must be a skill ID'];
		yield 'skill with value and factor' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 125, 'value' => 1, 'factor' => 2, 'of' => 'target']];
		}, 'steps[0].ways[0].skills[0]: a skill has either value, or factor and of, not both'];
		yield 'skill factor without of' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 125, 'factor' => 2]];
		}, 'steps[0].ways[0].skills[0]: factor and of belong together'];
		yield 'QL rule on itself' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['source']['minQl'] = ['factor' => 0.6, 'of' => 'source'];
		}, 'steps[0].ways[0].source.minQl.of: a QL rule of the source must refer to the target'];
		yield 'QL rule with a bad side' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['maxQl'] = ['factor' => 2, 'of' => 'result'];
		}, 'steps[0].ways[0].target.maxQl.of: must be "source" or "target"'];
		yield 'use QL limits upside down' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['minQl'] = 100;
			$r['steps'][0]['ways'][0]['target']['maxQl'] = 50;
		}, 'steps[0].ways[0].target: minQl 100 is higher than maxQl 50'];
		yield 'no ways' => [static function (array &$r): void {
			$r['steps'][0]['ways'] = [];
		}, 'steps[0].ways: must not be empty'];
		yield 'no steps' => [static function (array &$r): void {
			$r['steps'] = [];
		}, 'steps: must not be empty'];
		yield 'result used in its own step' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['item'] = 'result';
		}, "steps[0].ways[0].target.item: 'result' is the result of this step"];
		yield 'result used before it is made' => [static function (array &$r): void {
			$r['items']['final'] = ['lowId' => 4, 'highId' => 4, 'ql' => 1];
			$r['steps'][] = $r['steps'][0];
			$r['steps'][0]['result']['item'] = 'final';
			$r['steps'][0]['ways'][0]['target']['item'] = 'result';
			$r['steps'][1]['ways'][0]['target']['item'] = 'base';
		}, "steps[0].ways[0].target.item: 'result' is only made in steps[1]"];
		yield 'two steps with the same result' => [static function (array &$r): void {
			$r['steps'][] = $r['steps'][0];
		}, "steps[1].result.item: 'result' is already the result of steps[0]"];
		yield 'unused item' => [static function (array &$r): void {
			$r['items']['spare'] = ['lowId' => 4, 'highId' => 4, 'ql' => 1];
		}, 'items.spare: is not used in any step'];
		yield 'broken AoXML notes' => [static function (array &$r): void {
			$r['steps'][0]['notes'] = 'Use a <item>Screwdriver</item>';
		}, 'steps[0].notes: invalid AoXML'];
		yield 'times of 1' => [static function (array &$r): void {
			$r['steps'][0]['times'] = 1;
		}, 'steps[0].times: must be a whole number of 2 or more'];
		yield 'result QL with a bad field' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['same' => 'target'];
		}, 'steps[0].result.ql: sameAs is missing'];
	}

	/** @param Closure(array<string,mixed>&):void $break */
	#[Test]
	#[DataProvider('brokenRecipes')]
	public function rejectsBrokenRecipes(Closure $break, string $error): void {
		$this->expectException(InvalidRecipeException::class);
		$this->expectExceptionMessage($error);
		(new RecipeParser())->parseRecipe(self::encode(self::minimal($break)));
	}

	/** @return iterable<string,array{string}> */
	public static function moduleRecipes(): iterable {
		foreach (glob(__DIR__ . '/../../../src/Modules/RECIPE_MODULE/recipes/*.json') ?: [] as $file) {
			yield basename($file) => [$file];
		}
	}

	#[Test]
	#[DataProvider('moduleRecipes')]
	public function theModulesRecipesParse(string $file): void {
		$json = file_get_contents($file);
		$this->assertIsString($json);
		$this->assertNotSame('', (new RecipeParser())->parse($json)->name);
	}

	#[Test]
	public function rejectsInvalidJson(): void {
		$this->expectException(InvalidRecipeException::class);
		$this->expectExceptionMessage('invalid JSON');
		(new RecipeParser())->parseRecipe('{"name": ');
	}

	/**
	 * A valid recipe of one step, changed by $change
	 *
	 * @param null|Closure(array<string,mixed>&):void $change
	 *
	 * @return array<string,mixed>
	 */
	private static function minimal(?Closure $change=null): array {
		$recipe = [
			'name' => 'Test',
			'items' => [
				'tool' => ['lowId' => 1, 'highId' => 1, 'ql' => 10],
				'base' => ['lowId' => 2, 'highId' => 3, 'minQl' => 1, 'maxQl' => 200],
				'result' => ['lowId' => 5, 'highId' => 6, 'minQl' => 1, 'maxQl' => 200],
			],
			'steps' => [[
				'result' => ['item' => 'result'],
				'ways' => [[
					'source' => ['item' => 'tool', 'consumed' => false],
					'target' => ['item' => 'base', 'consumed' => true],
				]],
			]],
		];
		if (isset($change)) {
			$change($recipe);
		}
		return $recipe;
	}

	/** @param array<string,mixed> $recipe */
	private static function encode(array $recipe): string {
		return json_encode($recipe, \JSON_THROW_ON_ERROR);
	}

	private static function fixture(string $name): string {
		$json = file_get_contents(__DIR__ . "/fixtures/{$name}");
		self::assertIsString($json);
		return $json;
	}
}
