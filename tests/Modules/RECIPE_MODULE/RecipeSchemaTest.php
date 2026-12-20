<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use JsonSchema\Validator;
use Nadybot\Core\Types\{Playfield, Skill};
use PHPUnit\Framework\Attributes\{CoversNothing, DataProvider, Test};
use PHPUnit\Framework\TestCase;

/** The JSON schemas for editors have to agree with the parser */
#[CoversNothing]
class RecipeSchemaTest extends TestCase {
	private const MODULE = __DIR__ . '/../../../src/Modules/RECIPE_MODULE';

	/** @return iterable<string,array{string,string}> */
	public static function examples(): iterable {
		yield 'recipe 779' => [__DIR__ . '/fixtures/779.json', 'recipe.schema.json'];
		yield 'recipe 102' => [__DIR__ . '/fixtures/102.json', 'recipe.schema.json'];
		yield 'objects and NPCs' => [__DIR__ . '/fixtures/world.json', 'recipe.schema.json'];
		yield 'a used item' => [__DIR__ . '/fixtures/use.json', 'recipe.schema.json'];
		yield 'several results' => [__DIR__ . '/fixtures/results.json', 'recipe.schema.json'];
		yield 'item sources' => [__DIR__ . '/fixtures/item_sources.json', 'item_sources.schema.json'];
		yield 'item_sources.json' => [self::MODULE . '/item_sources.json', 'item_sources.schema.json'];
		foreach (glob(self::MODULE . '/recipes/*.json') ?: [] as $file) {
			yield 'recipes/' . basename($file) => [$file, 'recipe.schema.json'];
		}
	}

	#[Test]
	#[DataProvider('examples')]
	public function theExamplesFollowTheSchema(string $file, string $schema): void {
		$validator = new Validator();
		$data = json_decode((string)file_get_contents($file), false, 512, \JSON_THROW_ON_ERROR);
		$validator->validate($data, (object)['$ref' => 'file://' . realpath(self::MODULE . "/{$schema}")]);
		$this->assertTrue($validator->isValid(), json_encode($validator->getErrors(), \JSON_THROW_ON_ERROR));
	}

	#[Test]
	public function theSchemaRefusesAnyQlWithQlLimits(): void {
		$recipe = json_decode(QlResolverTest::ANALYZER, false, 512, \JSON_THROW_ON_ERROR);
		$schema = (object)['$ref' => 'file://' . realpath(self::MODULE . '/recipe.schema.json')];
		$validator = new Validator();
		$validator->validate($recipe, $schema);
		$this->assertTrue($validator->isValid(), json_encode($validator->getErrors(), \JSON_THROW_ON_ERROR));
		$recipe->steps[1]->ways[0]->target->minQl = 10;
		$validator = new Validator();
		$validator->validate($recipe, $schema);
		$this->assertFalse($validator->isValid());
	}

	#[Test]
	public function theSchemaKnowsExactlyTheSkillIds(): void {
		$schema = json_decode((string)file_get_contents(self::MODULE . '/recipe.schema.json'), true, 512, \JSON_THROW_ON_ERROR);
		$this->assertIsArray($schema);
		$ids = $schema['definitions']['skill']['properties']['skillId']['enum'] ?? null;
		$this->assertIsArray($ids);
		$expected = array_map(static fn (Skill $skill): int => $skill->value, Skill::cases());
		sort($expected);
		$this->assertSame($expected, $ids);
	}

	#[Test]
	public function theSchemasKnowExactlyThePlayfieldIds(): void {
		$expected = array_map(static fn (Playfield $pf): int => $pf->value, Playfield::cases());
		sort($expected);
		foreach (['recipe.schema.json', 'item_sources.schema.json'] as $file) {
			$schema = json_decode((string)file_get_contents(self::MODULE . "/{$file}"), true, 512, \JSON_THROW_ON_ERROR);
			$this->assertIsArray($schema);
			$ids = $schema['definitions']['location']['oneOf'][1]['properties']['pfId']['enum'] ?? null;
			$this->assertSame($expected, $ids, $file);
		}
	}
}
