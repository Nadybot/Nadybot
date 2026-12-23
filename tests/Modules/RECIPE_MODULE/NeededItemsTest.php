<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Format\{NeededItem, NeededItems, RecipeDefinition, RecipeParser};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(NeededItems::class)]
class NeededItemsTest extends TestCase {
	#[Test]
	public function aChainNeedsEverythingThatIsNoResult(): void {
		$needed = NeededItems::of((new RecipeParser())->parseRecipe(self::fixture('779.json')));
		$this->assertSame(
			['1 iapu', '1 pistol', '1 screwdriver (kept)'],
			self::describe($needed->required),
		);
		$this->assertSame([], $needed->alternatives);
	}

	#[Test]
	public function aTextResultNeedsItsUseOnce(): void {
		$recipe = (new RecipeParser())->parseRecipe(QlResolverTest::TEXT_RESULT);
		$this->assertSame([0 => 1, 1 => 1], NeededItems::runs($recipe));
		$this->assertSame(['1 comminutor', '1 head'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function waysWithDifferentItemsAreAlternatives(): void {
		$needed = NeededItems::of((new RecipeParser())->parseRecipe(self::fixture('102.json')));
		$this->assertSame(
			['1 tool (kept)', '1 salesman', '1 interface (kept)', '1 inactive'],
			self::describe($needed->required),
		);
		$this->assertCount(1, $needed->alternatives);
		$this->assertSame(2, $needed->alternatives[0]->step);
		$this->assertSame(
			[['1 fragment'], ['1 chip']],
			array_map(self::describe(...), $needed->alternatives[0]->ways),
		);
	}

	#[Test]
	public function anItemInEveryWayIsRequired(): void {
		$needed = NeededItems::of(self::recipe(
			ways: [
				['source' => ['item' => 'kit', 'consumed' => false], 'target' => ['item' => 'a', 'consumed' => true]],
				['source' => ['item' => 'kit', 'consumed' => false], 'target' => ['item' => 'b', 'consumed' => true]],
			],
		));
		$this->assertSame(['1 kit (kept)'], self::describe($needed->required));
		$this->assertSame(
			[['1 a'], ['1 b']],
			array_map(self::describe(...), $needed->alternatives[0]->ways),
		);
	}

	#[Test]
	public function consumedUsesAddUp(): void {
		$recipe = (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'pylon' => ['lowId' => 2, 'highId' => 2, 'ql' => 1],
				'base' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'half' => ['lowId' => 4, 'highId' => 4, 'ql' => 1],
				'done' => ['lowId' => 5, 'highId' => 5, 'ql' => 1],
			],
			'steps' => [
				['result' => ['item' => 'half'], 'ways' => [[
					'source' => ['item' => 'pylon', 'consumed' => true],
					'target' => ['item' => 'base', 'consumed' => true],
				]]],
				['result' => ['item' => 'done'], 'ways' => [[
					'source' => ['item' => 'pylon', 'consumed' => true],
					'target' => ['item' => 'half', 'consumed' => true],
				]]],
			],
		], \JSON_THROW_ON_ERROR));
		$this->assertSame(['2 pylon', '1 base'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function aToolUsedInSeveralStepsIsNeededOnce(): void {
		$recipe = (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'tool' => ['lowId' => 1, 'highId' => 1, 'ql' => 1],
				'base' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'half' => ['lowId' => 4, 'highId' => 4, 'ql' => 1],
				'done' => ['lowId' => 5, 'highId' => 5, 'ql' => 1],
			],
			'steps' => [
				['result' => ['item' => 'half'], 'ways' => [[
					'source' => ['item' => 'tool', 'consumed' => false],
					'target' => ['item' => 'base', 'consumed' => true],
				]]],
				['result' => ['item' => 'done'], 'ways' => [[
					'source' => ['item' => 'tool', 'consumed' => false],
					'target' => ['item' => 'half', 'consumed' => true],
				]]],
			],
		], \JSON_THROW_ON_ERROR));
		$this->assertSame(['1 tool (kept)', '1 base'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function aRepeatedStepUsesItsSourceThatOften(): void {
		$recipe = (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'acid' => ['lowId' => 1, 'highId' => 1, 'ql' => 1],
				'flesh' => ['lowId' => 2, 'highId' => 2, 'ql' => 1],
				'tanned' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'helmet' => ['lowId' => 4, 'highId' => 4, 'ql' => 1],
				'lotion' => ['lowId' => 5, 'highId' => 5, 'ql' => 1],
				'simple' => ['lowId' => 6, 'highId' => 6, 'ql' => 1],
				'excellent' => ['lowId' => 7, 'highId' => 7, 'ql' => 1],
			],
			'steps' => [
				['result' => ['item' => 'tanned'], 'ways' => [[
					'source' => ['item' => 'acid', 'consumed' => true],
					'target' => ['item' => 'flesh', 'consumed' => true],
				]]],
				['result' => ['item' => 'simple'], 'ways' => [[
					'source' => ['item' => 'lotion', 'consumed' => true],
					'target' => ['item' => 'helmet', 'consumed' => true],
				]]],
				['result' => ['item' => 'excellent'], 'times' => 9, 'ways' => [[
					'source' => ['item' => 'tanned', 'consumed' => true],
					'target' => ['item' => 'simple', 'consumed' => true],
				]]],
			],
		], \JSON_THROW_ON_ERROR));
		$this->assertSame([9, 1, 1], array_values(NeededItems::runs($recipe)));
		$this->assertSame(['9 acid', '9 flesh', '1 lotion', '1 helmet'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function aStepCanRepeatItsTarget(): void {
		$recipe = (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'interface' => ['lowId' => 1, 'highId' => 1, 'ql' => 1],
				'inactive' => ['lowId' => 2, 'highId' => 2, 'ql' => 1],
				'activated' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'armor' => ['lowId' => 4, 'highId' => 4, 'ql' => 1],
				'maximum' => ['lowId' => 5, 'highId' => 5, 'ql' => 1],
			],
			'steps' => [
				['result' => ['item' => 'activated'], 'ways' => [[
					'source' => ['item' => 'inactive', 'consumed' => true],
					'target' => ['item' => 'interface', 'consumed' => false],
				]]],
				['result' => ['item' => 'maximum'], 'times' => 9, 'repeats' => 'target', 'ways' => [[
					'source' => ['item' => 'armor', 'consumed' => true],
					'target' => ['item' => 'activated', 'consumed' => true],
				]]],
			],
		], \JSON_THROW_ON_ERROR));
		$this->assertSame([9, 1], array_values(NeededItems::runs($recipe)));
		$this->assertSame(['9 inactive', '1 interface (kept)', '1 armor'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function aToolKeptAfterItsLastUseUpIsAnotherPiece(): void {
		$recipe = (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'hacker' => ['lowId' => 1, 'highId' => 1, 'ql' => 1],
				'fqp' => ['lowId' => 2, 'highId' => 2, 'ql' => 1],
				'hacked' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'chamber' => ['lowId' => 4, 'highId' => 4, 'ql' => 1],
			],
			'steps' => [
				['result' => ['item' => 'hacked'], 'ways' => [[
					'source' => ['item' => 'hacker', 'consumed' => false],
					'target' => ['item' => 'fqp', 'consumed' => true],
				]]],
				['result' => ['item' => 'chamber'], 'ways' => [[
					'source' => ['item' => 'fqp', 'consumed' => false],
					'target' => ['item' => 'hacked', 'consumed' => true],
				]]],
			],
		], \JSON_THROW_ON_ERROR));
		$this->assertSame(['1 hacker (kept)', '2 fqp'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function aToolKeptBeforeItsUseUpIsTheSamePiece(): void {
		$recipe = (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'tool' => ['lowId' => 1, 'highId' => 1, 'ql' => 1],
				'a' => ['lowId' => 2, 'highId' => 2, 'ql' => 1],
				'b' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'c' => ['lowId' => 4, 'highId' => 4, 'ql' => 1],
			],
			'steps' => [
				['result' => ['item' => 'b'], 'ways' => [[
					'source' => ['item' => 'tool', 'consumed' => false],
					'target' => ['item' => 'a', 'consumed' => true],
				]]],
				['result' => ['item' => 'c'], 'ways' => [[
					'source' => ['item' => 'tool', 'consumed' => true],
					'target' => ['item' => 'b', 'consumed' => true],
				]]],
			],
		], \JSON_THROW_ON_ERROR));
		$this->assertSame(['1 tool', '1 a'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function objectsAndNpcsAreNeededApartFromTheItems(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/world.json');
		self::assertIsString($json);
		$needed = NeededItems::of((new RecipeParser())->parseRecipe($json));
		$this->assertSame(['1 empty'], self::describe($needed->required));
		$this->assertSame(['1 tower (kept)', '1 defender (kept)'], self::describe($needed->world));
		$this->assertCount(1, $needed->alternatives);
		$this->assertSame(
			[['1 monitor (kept)'], ['1 altar (kept)'], ['1 pattern']],
			array_map(self::describe(...), $needed->alternatives[0]->ways),
		);
	}

	#[Test]
	public function aUsedItemIsNeededLikeASource(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/use.json');
		self::assertIsString($json);
		$this->assertSame(['1 sealed', '1 device'], self::describe(NeededItems::of((new RecipeParser())->parseRecipe($json))->required));
	}

	#[Test]
	public function aStepWithSeveralResultsIsDoneOnceForAll(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/results.json');
		self::assertIsString($json);
		$recipe = (new RecipeParser())->parseRecipe($json);
		$this->assertSame([1, 1, 1, 1], array_values(NeededItems::runs($recipe)));
		$this->assertSame(['1 cloak', '1 ripper', '1 jester'], self::describe(NeededItems::of($recipe)->required));
	}

	#[Test]
	public function anIntermediateUsedUpTwiceIsMadeTwice(): void {
		$recipe = (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'device' => ['lowId' => 1, 'highId' => 1, 'ql' => 1],
				'inert' => ['lowId' => 2, 'highId' => 2, 'ql' => 1],
				'charged' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'boots' => ['lowId' => 4, 'highId' => 4, 'ql' => 1],
				'gloves' => ['lowId' => 5, 'highId' => 5, 'ql' => 1],
				'awakened-boots' => ['lowId' => 6, 'highId' => 6, 'ql' => 1],
				'awakened-gloves' => ['lowId' => 7, 'highId' => 7, 'ql' => 1],
			],
			'steps' => [
				['result' => ['item' => 'charged'], 'ways' => [[
					'source' => ['item' => 'device', 'consumed' => false],
					'target' => ['item' => 'inert', 'consumed' => true],
				]]],
				['result' => ['item' => 'awakened-boots'], 'ways' => [[
					'source' => ['item' => 'charged', 'consumed' => true],
					'target' => ['item' => 'boots', 'consumed' => true],
				]]],
				['result' => ['item' => 'awakened-gloves'], 'ways' => [[
					'source' => ['item' => 'charged', 'consumed' => true],
					'target' => ['item' => 'gloves', 'consumed' => true],
				]]],
			],
		], \JSON_THROW_ON_ERROR));
		$this->assertSame(
			['1 device (kept)', '2 inert', '1 boots', '1 gloves'],
			self::describe(NeededItems::of($recipe)->required),
		);
	}

	/** @param list<array<string,mixed>> $ways */
	private static function recipe(array $ways): RecipeDefinition {
		return (new RecipeParser())->parseRecipe(json_encode([
			'name' => 'Test',
			'items' => [
				'kit' => ['lowId' => 1, 'highId' => 1, 'ql' => 1],
				'a' => ['lowId' => 2, 'highId' => 2, 'ql' => 1],
				'b' => ['lowId' => 3, 'highId' => 3, 'ql' => 1],
				'done' => ['lowId' => 5, 'highId' => 5, 'ql' => 1],
			],
			'steps' => [['result' => ['item' => 'done'], 'ways' => $ways]],
		], \JSON_THROW_ON_ERROR));
	}

	/**
	 * @param list<NeededItem> $items
	 *
	 * @return list<string>
	 */
	private static function describe(array $items): array {
		return array_map(
			static fn (NeededItem $item): string => "{$item->amount} {$item->alias}" . ($item->consumed ? '' : ' (kept)'),
			$items,
		);
	}

	private static function fixture(string $name): string {
		$json = file_get_contents(__DIR__ . "/fixtures/{$name}");
		self::assertIsString($json);
		return $json;
	}
}
