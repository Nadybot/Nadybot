<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use function Safe\file_get_contents;

use Generator;
use Nadybot\Modules\RECIPE_MODULE\Exceptions\RecipeImportException;
use Nadybot\Modules\RECIPE_MODULE\Format\RecipeItemChecker;
use Nadybot\Modules\RECIPE_MODULE\Import\RecipeImport;
use Nadybot\Modules\RECIPE_MODULE\{Recipe, RecipeItemIndex, RecipeItemSources, RecipeTerm};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(RecipeImport::class)]
class RecipeImportTest extends TestCase {
	private const string SOURCE = '{"item":{"lowId":150922,"highId":150922},"sources":[{"type":"shop","name":"Basic Tradeskill Store"}]}';

	#[Test]
	public function theExportBecomesTheRowsOfTheRecipeTables(): void {
		$recipe = rtrim(file_get_contents(__DIR__ . '/fixtures/102.json'));
		$this->assertStringEndsWith('}', $recipe);
		$import = RecipeImport::read(self::export(['102' => $recipe, '52' => '{"name":"Immortal Katana"}'], [self::SOURCE]), self::checker(), new NullLogger());

		$this->assertSame('v1', $import->result->version);
		$this->assertSame(1, $import->result->recipes);
		$this->assertSame(1, $import->result->metaRecipes);
		$this->assertSame(1, $import->result->itemSources);
		$this->assertSame([], $import->result->unreadable);

		$recipes = $import->rows()[Recipe::class];
		$this->assertCount(2, $recipes);
		$this->assertSame(102, $recipes[0]['id']);
		$this->assertIsBool($recipes[0]['complete']);
		$this->assertSame($recipe, $recipes[0]['definition'], 'the recipe is stored as it is in the export');
		$this->assertSame(['id' => 52, 'name' => 'Immortal Katana', 'author' => '', 'meta' => true, 'complete' => true, 'part_of' => null, 'definition' => '{"name":"Immortal Katana"}'], $recipes[1]);

		$index = $import->rows()[RecipeItemIndex::class];
		$this->assertContains(['recipe_id' => 102, 'item_id' => 136_624, 'role' => 'needed', 'min_ql' => 1, 'max_ql' => 200], $index);
		$this->assertSame([], $import->rows()[RecipeTerm::class]);
		$this->assertSame([['low_id' => 150_922, 'high_id' => 150_922, 'sources' => self::SOURCE]], $import->rows()[RecipeItemSources::class]);
	}

	#[Test]
	public function aRecipeThatDoesNotFollowTheFormatIsLeftOut(): void {
		$import = RecipeImport::read(
			self::export(['1' => file_get_contents(__DIR__ . '/fixtures/102.json'), '2' => '{"name":"Broken","items":{"a":{"lowId":1,"highId":1}},"steps":[]}']),
			self::checker(),
			new NullLogger(),
		);
		$this->assertCount(1, $import->rows()[Recipe::class]);
		$this->assertSame("Repairman's Hat", $import->rows()[Recipe::class][0]['name']);
		$this->assertCount(1, $import->result->unreadable);
		$this->assertStringStartsWith('recipe 2:', $import->result->unreadable[0]);
		$this->assertSame(1, $import->result->stored());
	}

	#[Test]
	public function theExportIsReadInChunksWithoutBeingWhole(): void {
		$body = self::export(['102' => file_get_contents(__DIR__ . '/fixtures/102.json')], [self::SOURCE]);
		$chunks = static function (string $body): Generator {
			for ($offset = 0, $length = strlen($body); $offset < $length; $offset += 100) {
				yield substr($body, $offset, 100);
			}
		};
		$import = RecipeImport::read($chunks($body), self::checker(), new NullLogger());
		$this->assertSame('v1', $import->result->version);
		$this->assertCount(1, $import->rows()[Recipe::class]);
		$this->assertSame(1, $import->result->itemSources);
	}

	#[Test]
	public function anItemSourceThatIsBrokenOrTwiceIsLeftOut(): void {
		$broken = '{"item":"no item"}';
		$import = RecipeImport::read(self::export(['1' => '{"name":"Group"}'], [self::SOURCE, $broken, self::SOURCE]), self::checker(), new NullLogger());
		$this->assertSame([['low_id' => 150_922, 'high_id' => 150_922, 'sources' => self::SOURCE]], $import->rows()[RecipeItemSources::class]);
		$this->assertCount(2, $import->result->unreadable);
	}

	/** @return iterable<string,array{string,string}> */
	public static function unreadableExports(): iterable {
		yield 'no JSON' => ['{', 'not a JSON document'];
		yield 'unknown format' => ['{"format":2,"version":"v1","recipes":{}}', 'has format 2, this bot reads format 1'];
		yield 'no format' => ['{"version":"v1","recipes":{}}', 'has format none'];
		yield 'no version' => ['{"format":1,"recipes":{"1":{"name":"A"}}}', 'has no "version"'];
		yield 'an empty version' => ['{"format":1,"version":"","recipes":{"1":{"name":"A"}}}', 'no version this bot can read'];
		yield 'no recipes' => ['{"format":1,"version":"v1"}', 'has no "recipes"'];
		yield 'recipes as a list' => ['{"format":1,"version":"v1","recipes":[{"name":"A"}]}', 'has to be an object by recipe ID'];
		yield 'a recipe twice' => ['{"format":1,"version":"v1","recipes":{"1":{"name":"A"},"1":{"name":"B"}}}', 'has recipe 1 twice'];
		yield 'a section this bot does not know' => ['{"format":1,"version":"v1","recipes":{},"other":1}', 'has the section "other"'];
	}

	#[Test]
	#[DataProvider('unreadableExports')]
	public function anExportThisBotCannotReadIsRefused(string $body, string $error): void {
		$checker = self::checker();
		$this->expectException(RecipeImportException::class);
		$this->expectExceptionMessage($error);
		RecipeImport::read($body, $checker, new NullLogger());
	}

	/** @param array<string,string> $recipes */
	private static function export(array $recipes, array $sources=[], int $format=1, string $version='v1'): string {
		$entries = [];
		foreach ($recipes as $id => $json) {
			$entries[] = json_encode((string)$id, \JSON_THROW_ON_ERROR) . ':' . $json;
		}
		$sources = array_map(static fn (string $json): string => $json, $sources);
		return '{"format":' . $format . ',"version":' . json_encode($version, \JSON_THROW_ON_ERROR)
			. ',"recipes":{' . implode(',', $entries) . '},"item_sources":[' . implode(',', $sources) . ']}';
	}

	private static function checker(): RecipeItemChecker {
		return new RecipeItemChecker(static fn (): null => null, static fn (): null => null, null);
	}
}
