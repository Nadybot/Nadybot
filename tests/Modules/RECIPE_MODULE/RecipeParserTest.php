<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Closure;
use Nadybot\Core\Types\{Playfield, Skill};
use Nadybot\Modules\RECIPE_MODULE\Format\{InvalidRecipeException, ItemSource, ItemSources, Location, MaxBumpRange, MetaRecipeDefinition, NpcRef, QlRule, RecipeParser, Side, SourceType, WorldObjectRef};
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
		$this->assertSame(Side::Target, $recipe->steps[2]->results[0]->ql?->sameAs);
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
	public function readsAnyQl(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['ql'] = 'any';
		})));
		$way = $recipe->steps[0]->ways[0];
		$this->assertTrue($way->target?->anyQl);
		$this->assertNull($way->target?->minQl);
		$this->assertFalse($way->source->anyQl);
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
	public function aFileWithoutStepsIsAMetaRecipe(): void {
		$meta = (new RecipeParser())->parse('{"name": "Crepuscule Armor", "author": "Nady", "partOf": 7, "notes": "Very <strong>nice</strong>."}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$this->assertSame('Crepuscule Armor', $meta->name);
		$this->assertSame('Nady', $meta->author);
		$this->assertSame(7, $meta->partOf);
		$this->assertSame([], $meta->items);
	}

	#[Test]
	public function aMetaRecipeCanHaveItems(): void {
		$meta = (new RecipeParser())->parse('{"name": "Ofab Weapons", "items": {"bio": {"lowId": 1, "highId": 2, "minQl": 1, "maxQl": 300}}}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$this->assertSame(['bio'], array_keys($meta->items));
		$this->assertSame(300, $meta->items['bio']->maxQl);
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
		$this->assertSame(Side::Source, $recipe->steps[0]->repeats);
		$this->assertSame(1, (new RecipeParser())->parseRecipe(self::encode(self::minimal()))->steps[0]->times);
	}

	#[Test]
	public function itemsCanBeObjectsAndNpcs(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/world.json');
		self::assertIsString($json);
		$recipe = (new RecipeParser())->parseRecipe($json);
		$this->assertEquals(new WorldObjectRef(name: 'Control Tower', minQl: 100, notes: 'Any side works.'), $recipe->items['tower']);
		$this->assertEquals(new NpcRef(name: 'Defender of the Three', minLevel: 50, location: 'Temple of the Three Winds'), $recipe->items['defender']);
		$this->assertEquals(new WorldObjectRef(name: 'Chimera Monitor', location: new Location(Playfield::BurningMarshes, 1_328, 583)), $recipe->items['monitor']);
		$this->assertEquals(new WorldObjectRef(name: 'Altar', location: new Location(Playfield::GreaterTirCounty)), $recipe->items['altar']);
		$this->assertArrayNotHasKey('tower', $recipe->itemRoles());
	}

	#[Test]
	public function aWayCanUseOneItemOnItsOwn(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/use.json');
		self::assertIsString($json);
		$step = (new RecipeParser())->parseRecipe($json)->steps[0];
		$way = $step->ways[0];
		$this->assertTrue($way->isUse());
		$this->assertSame('sealed', $way->source->item);
		$this->assertNull($way->target);
		$this->assertSame(Side::Source, $step->results[0]->ql?->sameAs);
		$this->assertSame(Side::Source, $way->skills[0]->of ?? null);
	}

	#[Test]
	public function aResultCanBeAText(): void {
		$recipe = (new RecipeParser())->parseRecipe(QlResolverTest::TEXT_RESULT);
		$result = $recipe->steps[1]->results[0];
		$this->assertNull($result->item);
		$this->assertSame('a random Brain, Eye or Ear implant', $result->text);
		$this->assertSame(Side::Source, $result->ql?->sameAs);
		$this->assertSame([], $recipe->steps[1]->resultItems());
		$this->assertSame('intermediate', $recipe->itemRoles()['sanctified']->value);
	}

	#[Test]
	public function aStepCanHaveSeveralResults(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/results.json');
		self::assertIsString($json);
		$recipe = (new RecipeParser())->parseRecipe($json);
		$this->assertSame(['soul', 'grey'], $recipe->steps[1]->resultItems());
		$this->assertSame(Side::Source, $recipe->steps[1]->results[1]->ql?->sameAs);
		$this->assertSame('intermediate', $recipe->itemRoles()['explosion']->value);
		$this->assertSame('intermediate', $recipe->itemRoles()['grey']->value);
	}

	#[Test]
	public function aStepCanRepeatItsTarget(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['times'] = 9;
			$r['steps'][0]['repeats'] = 'target';
		})));
		$this->assertSame(Side::Target, $recipe->steps[0]->repeats);
	}

	#[Test]
	public function aResultCanBump(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => [
				'skillId' => 160,
				'threshold' => ['factor' => 1.0, 'of' => 'target'],
				'every' => 100,
				'addQl' => 1,
				'maxBump' => [
					['minQl' => 1, 'maxQl' => 49, 'value' => 0],
					['minQl' => 50, 'maxQl' => 99, 'value' => 1],
					['minQl' => 100, 'maxQl' => 149, 'value' => 2],
				],
			]];
		})));
		$bump = $recipe->steps[0]->results[0]->ql?->bump;
		$this->assertNotNull($bump);
		$this->assertSame(Skill::NanoProgramming, $bump->skill);
		$this->assertEquals(new QlRule(1.0, Side::Target), $bump->threshold);
		$this->assertSame(100, $bump->every);
		$this->assertSame(1, $bump->addQl);
		$this->assertEquals(
			[new MaxBumpRange(1, 49, 0), new MaxBumpRange(50, 99, 1), new MaxBumpRange(100, 149, 2)],
			$bump->maxBump,
		);
	}

	#[Test]
	public function aBumpWithoutItsDetailsIsKnownToExist(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 160, 'threshold' => 200]];
		})));
		$bump = $recipe->steps[0]->results[0]->ql?->bump;
		$this->assertNotNull($bump);
		$this->assertSame(Skill::NanoProgramming, $bump->skill);
		$this->assertSame(200, $bump->threshold);
		$this->assertNull($bump->every);
		$this->assertNull($bump->addQl);
		$this->assertNull($bump->maxBump);
	}

	#[Test]
	public function theBumpOfAUsedItemFollowsTheUse(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			$r['steps'][0]['ways'][0] = ['use' => ['item' => 'base', 'consumed' => true]];
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'use', 'bump' => [
				'skillId' => 126,
				'threshold' => ['factor' => 2.5, 'of' => 'use'],
			]];
			unset($r['items']['tool']);
		})));
		$bump = $recipe->steps[0]->results[0]->ql?->bump;
		$this->assertEquals(new QlRule(2.5, Side::Source), $bump?->threshold);
	}

	#[Test]
	public function unknownFieldsAreIgnored(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::encode(self::minimal(static function (array &$r): void {
			// an unknown field at every level: the consumer reads what it knows
			$r['author2'] = 'Nady';
			$r['items']['tool']['name'] = 'Screwdriver';
			$r['steps'][0]['times4'] = 9;
			$r['steps'][0]['ways'][0]['source']['consumd'] = false;
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 125, 'value' => 1, 'percent' => 4.5]];
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => [
				'skillId' => 160,
				'maxBump' => [['minQl' => 1, 'maxQl' => 49, 'value' => 0, 'weight' => 2]],
				'weight' => 2,
			]];
		})));
		$this->assertNull($recipe->author);
		$this->assertSame(10, $recipe->items['tool']->ql);
		$this->assertSame(1, $recipe->steps[0]->times);
		$bump = $recipe->steps[0]->results[0]->ql?->bump;
		$this->assertNotNull($bump);
		$this->assertNull($bump->every);
		$this->assertNull($bump->addQl);
		$this->assertEquals([new MaxBumpRange(1, 49, 0)], $bump->maxBump, 'the unknown weight is ignored');
	}

	#[Test]
	public function unknownFieldsOfItemSourcesAreIgnored(): void {
		$entries = (new RecipeParser())->parseItemSources('[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "shop", "name": "X", "playfield": "ICC"}]}, {"item": {"lowId": 2, "highId": 2}, "sources": [{"type": "other", "text": "X", "location": "ICC"}]}]');
		$this->assertSame(SourceType::Shop, $entries[0]->sources[0]->type);
		$this->assertSame('X', $entries[0]->sources[0]->name);
		$this->assertNull($entries[0]->sources[0]->location);
		$this->assertNull($entries[1]->sources[0]->location);
	}

	#[Test]
	public function unknownFieldsOfMetaRecipesAreIgnored(): void {
		$meta = (new RecipeParser())->parse('{"name": "X", "parts": [1]}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$this->assertSame('X', $meta->name);
	}

	#[Test]
	public function readsTheItemSources(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/item_sources.json');
		self::assertIsString($json);
		$entries = (new RecipeParser())->parseItemSources($json);
		$this->assertCount(2, $entries);
		$this->assertEquals(
			new ItemSources(150_922, 150_922, [new ItemSource(SourceType::Shop, 'Basic Tradeskill Store', 1, 200)]),
			$entries[0],
		);
		$sources = $entries[1]->sources;
		$this->assertEquals(new ItemSource(SourceType::Drop, 'Many mobs'), $sources[0]);
		$this->assertEquals(new ItemSource(SourceType::Vendor, 'Antonio Stacklund', notes: 'Only for newbies.'), $sources[1]);
		$this->assertEquals(new ItemSource(SourceType::Quest, 'Guarding the Source', location: 'Inferno', notes: 'Ask <strong>Ergo</strong>.'), $sources[2]);
		$this->assertEquals(new Location(Playfield::GreaterTirCounty, 1_200, 3_000), $sources[3]->location);
		$this->assertEquals(new ItemSource(SourceType::Other, 'Get them from <cmd>recipe 102</cmd>.'), $sources[4]);
		$this->assertEquals(new ItemSource(SourceType::Location, 'CAV', location: new Location(Playfield::CentralArteryValley, 1_220, 1_000), notes: 'QL 1-250'), $sources[5]);
		$this->assertEquals($entries[1], (new RecipeParser())->parseItemSourcesEntry((string)json_encode(json_decode($json)[1])));
	}

	/** @return iterable<string,array{string,string}> */
	public static function brokenItemSources(): iterable {
		yield 'no list' => ['{}', 'must be a list'];
		yield 'no sources' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": []}]', '[0].sources: must not be empty'];
		yield 'unknown type' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "trader", "name": "X"}]}]', '[0].sources[0].type: must be one of'];
		yield 'mob missing' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "drop", "name": "X"}]}]', '[0].sources[0]: mob is missing'];
		yield 'vendor with a name' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "vendor", "name": "X"}]}]', '[0].sources[0]: npc is missing'];
		yield 'place without location' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "location", "name": "CAV"}]}]', '[0].sources[0]: location is missing'];
		yield 'bad notes' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "quest", "name": "X", "notes": "<foo>"}]}]', '[0].sources[0].notes: invalid AoXML'];
		yield 'QL range upside down' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "shop", "name": "X", "minQl": 9, "maxQl": 1}]}]', '[0].sources[0]: minQl 9 is higher than maxQl 1'];
		yield 'item twice' => ['[{"item": {"lowId": 1, "highId": 1}, "sources": [{"type": "shop", "name": "X"}]}, {"item": {"lowId": 1, "highId": 2}, "sources": [{"type": "shop", "name": "Y"}]}]', '[1].item.lowId: 1 is already in [0]'];
	}

	#[Test]
	#[DataProvider('brokenItemSources')]
	public function rejectsBrokenItemSources(string $json, string $error): void {
		$this->expectException(InvalidRecipeException::class);
		$this->expectExceptionMessage($error);
		(new RecipeParser())->parseItemSources($json);
	}

	/** @return iterable<string,array{string,string}> */
	public static function brokenMetaRecipes(): iterable {
		yield 'bad partOf' => ['{"name": "X", "partOf": "36"}', 'partOf: must be a recipe ID'];
		yield 'no name' => ['{"author": "X"}', 'name is missing'];
		yield 'empty items' => ['{"name": "X", "items": {}}', 'items: needs at least one item'];
		yield 'bad item' => ['{"name": "X", "items": {"bio": {"lowId": 1, "highId": 2}}}', 'items.bio'];
		yield 'steps without items' => ['{"name": "X", "steps": []}', 'items is missing'];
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
		yield 'result and results' => [static function (array &$r): void {
			$r['steps'][0]['results'] = [['item' => 'result'], ['item' => 'tool']];
		}, 'steps[0]: a step has either result, or results'];
		yield 'no result' => [static function (array &$r): void {
			unset($r['steps'][0]['result']);
		}, 'steps[0]: a step has either result, or results'];
		yield 'one of results' => [static function (array &$r): void {
			$r['steps'][0]['results'] = [$r['steps'][0]['result']];
			unset($r['steps'][0]['result']);
		}, 'steps[0].results: needs at least two results, use result for one'];
		yield 'a result twice in results' => [static function (array &$r): void {
			$r['steps'][0]['results'] = [$r['steps'][0]['result'], $r['steps'][0]['result']];
			unset($r['steps'][0]['result']);
		}, 'steps[0].results: lists an item twice'];
		yield 'a result of results used in its step' => [static function (array &$r): void {
			$r['steps'][0]['results'] = [$r['steps'][0]['result'], ['item' => 'base']];
			unset($r['steps'][0]['result']);
		}, "steps[0].ways[0].target.item: 'base' is the result of this step"];
		yield 'use with a target' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['use'] = ['item' => 'result', 'consumed' => true];
		}, "steps[0].ways[0].source.item: 'result' is the result of this step"];
		yield 'use with a QL rule' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0] = ['use' => ['item' => 'base', 'consumed' => true, 'minQl' => ['factor' => 1, 'of' => 'target']]];
		}, 'steps[0].ways[0].use.minQl: an item used on its own has no other item to take a QL from'];
		yield 'use with sameAs source' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0] = ['use' => ['item' => 'base', 'consumed' => true]];
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'source'];
			unset($r['items']['tool']);
		}, 'steps[0].result.ql.sameAs: must be "use" for an item used on its own'];
		yield 'combine with sameAs use' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'use'];
		}, 'steps[0].result.ql.sameAs: must be "source" or "target"'];
		yield 'skill of the target in a use' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0] = ['use' => ['item' => 'base', 'consumed' => true], 'skills' => [['skillId' => 161, 'factor' => 2, 'of' => 'target']]];
			unset($r['items']['tool']);
		}, 'steps[0].ways[0].skills[0].of: must be "use" for an item used on its own'];
		yield 'mixed ways with sameAs' => [static function (array &$r): void {
			$r['steps'][0]['ways'][] = ['use' => ['item' => 'base', 'consumed' => true]];
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target'];
		}, 'steps[0].result.ql: a step whose ways both combine and use items cannot take the QL of one of them'];
		yield 'repeated use' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0] = ['use' => ['item' => 'base', 'consumed' => true]];
			$r['steps'][0]['times'] = 2;
			unset($r['items']['tool']);
		}, 'steps[0].times: a step that uses an item on its own cannot be repeated'];
		yield 'using an object' => [static function (array &$r): void {
			$r['items']['base'] = ['object' => 'Altar'];
			$r['steps'][0]['ways'][0] = ['use' => ['item' => 'base', 'consumed' => false]];
			unset($r['items']['tool']);
		}, "steps[0].ways[0].use.item: 'base' is no item, only items can be used on their own"];
		yield 'object with an alias name' => [static function (array &$r): void {
			$r['items']['base'] = ['object' => ''];
		}, 'items.base.object: must be a non-empty text'];
		yield 'object QL range upside down' => [static function (array &$r): void {
			$r['items']['base'] = ['object' => 'Control Tower', 'minQl' => 200, 'maxQl' => 100];
		}, 'items.base: minQl 200 is higher than maxQl 100'];
		yield 'npc level range upside down' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob', 'minLevel' => 60, 'maxLevel' => 50];
		}, 'items.base: minLevel 60 is higher than maxLevel 50'];
		yield 'bad level' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob', 'minLevel' => 0];
		}, 'items.base.minLevel: must be a level of 1 or more'];
		yield 'unknown playfield' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob', 'location' => ['pfId' => 1]];
		}, 'items.base.location.pfId: is not a known playfield ID'];
		yield 'x without y' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob', 'location' => ['pfId' => 4_005, 'x' => 1]];
		}, 'items.base.location: x and y belong together'];
		yield 'empty location' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob', 'location' => ''];
		}, 'items.base.location: must be a non-empty text'];
		yield 'object as result' => [static function (array &$r): void {
			$r['items']['result'] = ['object' => 'Control Tower'];
		}, "steps[0].result.item: 'result' is no item, a result has to be one"];
		yield 'QL of an NPC result' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob'];
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target'];
		}, 'steps[0].result.ql.sameAs: the target of steps[0].ways[0] is an NPC, it has no QL'];
		yield 'QL limit on an NPC' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob'];
			$r['steps'][0]['ways'][0]['target']['minQl'] = 10;
		}, "steps[0].ways[0].target: 'base' is an NPC, it has no QL"];
		yield 'any QL of an NPC' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob'];
			$r['steps'][0]['ways'][0]['target']['ql'] = 'any';
		}, "steps[0].ways[0].target: 'base' is an NPC, it has no QL"];
		yield 'a QL of a use that is not any' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['ql'] = 100;
		}, 'steps[0].ways[0].target.ql: must be "any"'];
		yield 'any QL with a minimum QL' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['ql'] = 'any';
			$r['steps'][0]['ways'][0]['target']['minQl'] = 10;
		}, 'steps[0].ways[0].target: give either ql, or minQl and maxQl, not both'];
		yield 'any QL with a maximum QL' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['ql'] = 'any';
			$r['steps'][0]['ways'][0]['target']['maxQl'] = ['factor' => 2, 'of' => 'source'];
		}, 'steps[0].ways[0].target: give either ql, or minQl and maxQl, not both'];
		yield 'the result takes the QL of a side of any QL' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['ql'] = 'any';
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target'];
		}, 'steps[0].result.ql.sameAs: the target of steps[0].ways[0] has any QL, so it cannot give the result its QL'];
		yield 'QL rule of an NPC' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob'];
			$r['steps'][0]['ways'][0]['source']['minQl'] = ['factor' => 0.5, 'of' => 'target'];
		}, 'steps[0].ways[0].source: a QL rule refers to the target, which is an NPC'];
		yield 'skill factor of an NPC' => [static function (array &$r): void {
			$r['items']['base'] = ['npc' => 'Mob'];
			$r['steps'][0]['ways'][0]['skills'] = [['skillId' => 125, 'factor' => 2, 'of' => 'target']];
		}, 'steps[0].ways[0].skills[0].of: the target is an NPC, it has no QL'];
		yield 'a typo of a required field' => [static function (array &$r): void {
			unset($r['steps'][0]['ways'][0]['source']['consumed']);
			$r['steps'][0]['ways'][0]['source']['consumd'] = true;
		}, 'steps[0].ways[0].source: consumed is missing'];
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
		yield 'repeats without times' => [static function (array &$r): void {
			$r['steps'][0]['repeats'] = 'target';
		}, 'steps[0].repeats: only goes with times'];
		yield 'bad repeats' => [static function (array &$r): void {
			$r['steps'][0]['times'] = 2;
			$r['steps'][0]['repeats'] = 'both';
		}, 'steps[0].repeats: must be "source" or "target"'];
		yield 'a text result with an item' => [static function (array &$r): void {
			$r['steps'][0]['result']['text'] = 'a random implant';
		}, 'items.result: is not used in any step'];
		yield 'a text result in results' => [static function (array &$r): void {
			$r['steps'][0]['results'] = [$r['steps'][0]['result'], ['text' => 'a random implant']];
			unset($r['steps'][0]['result']);
		}, 'steps[0].results[1]: a text result can only be the single result of a step'];
		yield 'a text result that is no AoXML' => [static function (array &$r): void {
			$r['steps'][0]['result'] = ['text' => 42];
			unset($r['items']['result']);
		}, 'steps[0].result.text'];
		yield 'result QL with a bad field' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['same' => 'target'];
		}, 'steps[0].result.ql: sameAs is missing'];
		yield 'a bump without a skill' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['every' => 100, 'addQl' => 1]];
		}, 'steps[0].result.ql.bump: skillId is missing'];
		yield 'a bump with an unknown skill' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 99_999]];
		}, 'steps[0].result.ql.bump.skillId: 99999 is not a known skill ID'];
		yield 'a bump with a skill by name' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 'NP']];
		}, 'steps[0].result.ql.bump.skillId: must be a skill ID'];
		yield 'a bump with every and no addQl' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'every' => 100]];
		}, 'steps[0].result.ql.bump: every and addQl belong together'];
		yield 'a bump with addQl and no every' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'addQl' => 1]];
		}, 'steps[0].result.ql.bump: every and addQl belong together'];
		yield 'a bump with an every of 0' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'every' => 0, 'addQl' => 1]];
		}, 'steps[0].result.ql.bump.every: must be a whole number of 1 or more'];
		yield 'a bump with a negative addQl' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'every' => 100, 'addQl' => -1]];
		}, 'steps[0].result.ql.bump.addQl: must be a whole number of 1 or more'];
		yield 'a bump with a negative threshold' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'threshold' => -1]];
		}, 'steps[0].result.ql.bump.threshold: must be a whole number of 0 or more'];
		yield 'a bump with a threshold factor and no of' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'threshold' => ['factor' => 2.5]]];
		}, 'steps[0].result.ql.bump.threshold: of is missing'];
		yield 'a bump with a threshold of use' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'threshold' => ['factor' => 2.5, 'of' => 'use']]];
		}, 'steps[0].result.ql.bump.threshold.of: must be "source" or "target"'];
		yield 'a bump with a threshold of a bad side' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'threshold' => ['factor' => 2.5, 'of' => 'result']]];
		}, 'steps[0].result.ql.bump.threshold.of: must be "source" or "target"'];
		yield 'a bump with a threshold of an NPC' => [static function (array &$r): void {
			$r['items']['tool'] = ['npc' => 'Mob'];
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'threshold' => ['factor' => 2.5, 'of' => 'source']]];
		}, 'steps[0].result.ql.bump.threshold.of: the source of steps[0].ways[0] is an NPC, it has no QL'];
		yield 'a bump with a threshold of a side of any QL' => [static function (array &$r): void {
			$r['steps'][0]['ways'][0]['target']['ql'] = 'any';
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'source', 'bump' => ['skillId' => 147, 'threshold' => ['factor' => 2.5, 'of' => 'target']]];
		}, 'steps[0].result.ql.bump.threshold.of: the target of steps[0].ways[0] has any QL, so it cannot give the bump its QL'];
		yield 'a bump of an empty maxBump' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'maxBump' => []]];
		}, 'steps[0].result.ql.bump.maxBump: must not be empty'];
		yield 'a bump range upside down' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'maxBump' => [['minQl' => 50, 'maxQl' => 49, 'value' => 1]]]];
		}, 'steps[0].result.ql.bump.maxBump[0]: minQl 50 is higher than maxQl 49'];
		yield 'a bump range that overlaps the one before it' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'maxBump' => [
				['minQl' => 1, 'maxQl' => 49, 'value' => 0],
				['minQl' => 49, 'maxQl' => 99, 'value' => 1],
			]]];
		}, 'steps[0].result.ql.bump.maxBump[1]: overlaps the maxQl 49 of the range before it'];
		yield 'a bump range that is out of order' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'maxBump' => [
				['minQl' => 50, 'maxQl' => 99, 'value' => 1],
				['minQl' => 1, 'maxQl' => 49, 'value' => 0],
			]]];
		}, 'steps[0].result.ql.bump.maxBump[1]: overlaps the maxQl 99 of the range before it'];
		yield 'a bump range with a negative value' => [static function (array &$r): void {
			$r['steps'][0]['result']['ql'] = ['sameAs' => 'target', 'bump' => ['skillId' => 147, 'maxBump' => [['minQl' => 1, 'maxQl' => 49, 'value' => -1]]]];
		}, 'steps[0].result.ql.bump.maxBump[0].value: must be a whole number of 0 or more'];
	}

	/** @param Closure(array<string,mixed>&):void $break */
	#[Test]
	#[DataProvider('brokenRecipes')]
	public function rejectsBrokenRecipes(Closure $break, string $error): void {
		$this->expectException(InvalidRecipeException::class);
		$this->expectExceptionMessage($error);
		(new RecipeParser())->parseRecipe(self::encode(self::minimal($break)));
	}

	/** @return iterable<string,array{?string}> A recipe file, or null to skip the test without the data */
	public static function moduleRecipes(): iterable {
		foreach (RecipeFiles::recipes() as $name => $file) {
			yield $name => [$file];
		}
		if (RecipeFiles::dir() === null) {
			yield 'no recipe data' => [null];
		}
	}

	#[Test]
	#[DataProvider('moduleRecipes')]
	public function theRecipesOfTheDataParse(?string $file): void {
		RecipeFiles::require();
		$this->assertIsString($file);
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
