<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use function Safe\file_get_contents;

use Generator;
use Nadybot\Modules\ITEMS_MODULE\Import\ItemRowSink;
use Nadybot\Modules\RECIPE_MODULE\Exceptions\RecipeImportException;
use Nadybot\Modules\RECIPE_MODULE\Format\RecipeItemChecker;
use Nadybot\Modules\RECIPE_MODULE\Import\RecipeImport;
use Nadybot\Modules\RECIPE_MODULE\{Recipe, RecipeItemIndex, RecipeItemSources, RecipeTerm};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\{LoggerInterface, NullLogger};

#[CoversClass(RecipeImport::class)]
class RecipeImportTest extends TestCase {
	private const string SOURCE = '{"item":{"lowId":150922,"highId":150922},"sources":[{"type":"shop","name":"Basic Tradeskill Store"}]}';

	#[Test]
	public function theExportIsWrittenToTheSinkWhileItIsRead(): void {
		$recipe = rtrim(file_get_contents(__DIR__ . '/fixtures/102.json'));
		$this->assertStringEndsWith('}', $recipe);
		$sink = new CapturingSink();
		$result = RecipeImport::read(self::export(['102' => $recipe, '52' => '{"name":"Immortal Katana"}'], [self::SOURCE]), self::checker(), $sink, new NullLogger());

		$this->assertSame('v1', $result->version);
		$this->assertSame(1, $result->recipes);
		$this->assertSame(1, $result->metaRecipes);
		$this->assertSame(1, $result->itemSources);
		$this->assertSame([], $result->unreadable);

		$recipes = $sink->rows[Recipe::class];
		$this->assertCount(2, $recipes);
		$this->assertSame(102, $recipes[0]['id']);
		$this->assertIsInt($recipes[0]['complete'], 'the completeness is stored as the database wants it, an int');
		$this->assertSame($recipe, $recipes[0]['definition'], 'the recipe is stored as it is in the export');
		$this->assertSame(['id' => 52, 'name' => 'Immortal Katana', 'author' => '', 'meta' => 1, 'complete' => 1, 'part_of' => null, 'definition' => '{"name":"Immortal Katana"}'], $recipes[1]);

		$index = $sink->rows[RecipeItemIndex::class];
		$this->assertContains(['recipe_id' => 102, 'item_id' => 136_624, 'role' => 'needed', 'min_ql' => 1, 'max_ql' => 200], $index);
		$this->assertSame([], $sink->rows[RecipeTerm::class] ?? []);
		$this->assertSame([['low_id' => 150_922, 'high_id' => 150_922, 'sources' => self::SOURCE]], $sink->rows[RecipeItemSources::class]);
	}

	#[Test]
	public function aRecipeThatDoesNotFollowTheFormatIsLeftOut(): void {
		$sink = new CapturingSink();
		$result = RecipeImport::read(
			self::export(['1' => file_get_contents(__DIR__ . '/fixtures/102.json'), '2' => '{"name":"Broken","items":{"a":{"lowId":1,"highId":1}},"steps":[]}']),
			self::checker(),
			$sink,
			new NullLogger(),
		);
		$this->assertCount(1, $sink->rows[Recipe::class]);
		$this->assertSame("Repairman's Hat", $sink->rows[Recipe::class][0]['name']);
		$this->assertCount(1, $result->unreadable);
		$this->assertStringStartsWith('recipe 2:', $result->unreadable[0]);
		$this->assertSame(1, $result->stored());
	}

	#[Test]
	public function theExportIsReadInChunksWithoutBeingWhole(): void {
		$body = self::export(['102' => file_get_contents(__DIR__ . '/fixtures/102.json')], [self::SOURCE]);
		$chunks = static function (string $body): Generator {
			for ($offset = 0, $length = strlen($body); $offset < $length; $offset += 100) {
				yield substr($body, $offset, 100);
			}
		};
		$sink = new CapturingSink();
		$result = RecipeImport::read($chunks($body), self::checker(), $sink, new NullLogger());
		$this->assertSame('v1', $result->version);
		$this->assertCount(1, $sink->rows[Recipe::class]);
		$this->assertSame(1, $result->itemSources);
	}

	#[Test]
	public function aMetaRecipeLeftByItsPartsIsAnError(): void {
		$logger = new RecordingLogger();
		$sink = new CapturingSink();
		RecipeImport::read(self::export(['10' => '{"name":"Group"}'], []), self::checker(), $sink, $logger);
		$this->assertSame(
			['Meta recipe 10 of the recipe data has no parts'],
			$logger->messages[\Psr\Log\LogLevel::ERROR] ?? [],
		);
	}

	#[Test]
	public function aRecipeCannotBePartOfItself(): void {
		$logger = new RecordingLogger();
		RecipeImport::read(self::export(['10' => '{"name":"Loop","partOf":10,"items":{"a":{"lowId":1,"highId":1,"ql":1},"b":{"lowId":2,"highId":2,"ql":2}},"steps":[{"result":{"item":"b"},"ways":[{"use":{"item":"a","consumed":true}}],"notes":"See <cmd>recipe 10</cmd>."}]}'], []), self::checker(), new CapturingSink(), $logger);
		$this->assertStringStartsWith('Recipe 10 of the recipe data is part of itself', $logger->messages[\Psr\Log\LogLevel::ERROR][0] ?? '');
	}

	#[Test]
	public function anItemSourceThatIsBrokenOrTwiceIsLeftOut(): void {
		$broken = '{"item":"no item"}';
		$sink = new CapturingSink();
		$result = RecipeImport::read(self::export(['1' => '{"name":"Group"}'], [self::SOURCE, $broken, self::SOURCE]), self::checker(), $sink, new NullLogger());
		$this->assertSame([['low_id' => 150_922, 'high_id' => 150_922, 'sources' => self::SOURCE]], $sink->rows[RecipeItemSources::class]);
		$this->assertCount(2, $result->unreadable);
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
	}

	#[Test]
	public function aSectionOfTheExportItDoesNotKnowIsIgnored(): void {
		$body = '{"format":1,"version":"v1","recipes":{"52":{"name":"Immortal Katana"}},"item_sources":[],"other":{"a":1}}';
		$sink = new CapturingSink();
		$result = RecipeImport::read($body, self::checker(), $sink, new NullLogger());
		$this->assertSame(1, $result->metaRecipes);
		$this->assertSame('Immortal Katana', $sink->rows[Recipe::class][0]['name']);
	}

	#[Test]
	public function aRecipeWithUnknownFieldsIsStored(): void {
		$body = '{"format":1,"version":"v1","recipes":{"1":{"name":"A","items":{"a":{"lowId":1,"highId":1,"ql":1},"b":{"lowId":2,"highId":2,"ql":1},"r":{"lowId":3,"highId":3,"ql":1}},"steps":[{"result":{"item":"r","ql":{"sameAs":"target"}},"ways":[{"source":{"item":"a","consumed":false,"typo":true},"target":{"item":"b","consumed":true}}],"times2":4}]}}}';
		$sink = new CapturingSink();
		RecipeImport::read($body, self::checker(), $sink, new NullLogger());
		$this->assertSame('A', $sink->rows[Recipe::class][0]['name']);
	}

	#[Test]
	#[DataProvider('unreadableExports')]
	public function anExportThisBotCannotReadIsRefused(string $body, string $error): void {
		$this->expectException(RecipeImportException::class);
		$this->expectExceptionMessage($error);
		RecipeImport::read($body, self::checker(), new CapturingSink(), new NullLogger());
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

/** A sink that keeps what it was given, in the order it got it */
final class CapturingSink implements ItemRowSink {
	/** @var array<string, list<array<string,mixed>>> by table class name */
	public array $rows = [];
	public int $flushes = 0;

	/** {@inheritDoc} */
	public function add(string $table, array $row): void {
		$this->rows[$table][] = $row;
	}

	/** {@inheritDoc} */
	public function flush(): void {
		$this->flushes++;
	}
}

/** A logger that groups its entries by level, for asserting what was logged */
final class RecordingLogger implements LoggerInterface {
	/** @var array<string, list<string>> */
	public array $messages = [];

	public function emergency(string|\Stringable $message, array $context=[]): void {
	}

	public function alert(string|\Stringable $message, array $context=[]): void {
	}

	public function critical(string|\Stringable $message, array $context=[]): void {
	}

	public function error(string|\Stringable $message, array $context=[]): void {
		$this->messages[\Psr\Log\LogLevel::ERROR] ??= $this->messages[\Psr\Log\LogLevel::ERROR] ?? [];
		$this->messages[\Psr\Log\LogLevel::ERROR] []= $this->line($message, $context);
	}

	public function warning(string|\Stringable $message, array $context=[]): void {
		$this->messages[\Psr\Log\LogLevel::WARNING] ??= $this->messages[\Psr\Log\LogLevel::WARNING] ?? [];
		$this->messages[\Psr\Log\LogLevel::WARNING] []= $this->line($message, $context);
	}

	public function notice(string|\Stringable $message, array $context=[]): void {
	}

	public function info(string|\Stringable $message, array $context=[]): void {
	}

	public function debug(string|\Stringable $message, array $context=[]): void {
	}

	public function log(mixed $level, string|\Stringable $message, array $context=[]): void {
	}

	/** @param array<string,mixed> $context */
	private function line(string|\Stringable $message, array $context): string {
		return (string)preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => (string)($context[$m[1]] ?? $m[0]), (string)$message);
	}
}
