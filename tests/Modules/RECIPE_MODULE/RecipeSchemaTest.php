<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use JsonSchema\Validator;
use Nadybot\Core\Types\{Playfield, Skill};
use PHPUnit\Framework\Attributes\{CoversNothing, Test};
use PHPUnit\Framework\TestCase;

/**
 * The JSON schemas for editors, which live with the recipe data in Nadybot/Recipes,
 * have to agree with the parser
 */
#[CoversNothing]
class RecipeSchemaTest extends TestCase {
	#[Test]
	public function theSchemaRefusesAnyQlWithQlLimits(): void {
		RecipeFiles::require();
		$recipe = json_decode(QlResolverTest::ANALYZER, false, 512, \JSON_THROW_ON_ERROR);
		$schema = (object)['$ref' => 'file://' . realpath(RecipeFiles::schema('recipe.schema.json'))];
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
		RecipeFiles::require();
		$schema = json_decode((string)file_get_contents(RecipeFiles::schema('recipe.schema.json')), true, 512, \JSON_THROW_ON_ERROR);
		$this->assertIsArray($schema);
		$ids = $schema['definitions']['skill']['properties']['skillId']['enum'] ?? null;
		$this->assertIsArray($ids);
		$expected = array_map(static fn (Skill $skill): int => $skill->value, Skill::cases());
		sort($expected);
		$this->assertSame($expected, $ids);
	}

	#[Test]
	public function theSchemasKnowExactlyThePlayfieldIds(): void {
		RecipeFiles::require();
		$expected = array_map(static fn (Playfield $pf): int => $pf->value, Playfield::cases());
		sort($expected);
		foreach (['recipe.schema.json', 'item_sources.schema.json'] as $file) {
			$schema = json_decode((string)file_get_contents(RecipeFiles::schema($file)), true, 512, \JSON_THROW_ON_ERROR);
			$this->assertIsArray($schema);
			$ids = $schema['definitions']['location']['oneOf'][1]['properties']['pfId']['enum'] ?? null;
			$this->assertSame($expected, $ids, $file);
		}
	}
}
