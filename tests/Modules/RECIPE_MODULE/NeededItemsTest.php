<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Format\{NeededItem, NeededItems, RecipeDefinition, RecipeParser};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(NeededItems::class)]
class NeededItemsTest extends TestCase {
	#[Test]
	public function aChainNeedsEverythingThatIsNoResult(): void {
		$needed = NeededItems::of((new RecipeParser())->parse(self::fixture('782.json')));
		$this->assertSame(
			['1 iapu', '1 pistol', '1 screwdriver (kept)'],
			self::describe($needed->required),
		);
		$this->assertSame([], $needed->alternatives);
	}

	#[Test]
	public function waysWithDifferentItemsAreAlternatives(): void {
		$needed = NeededItems::of((new RecipeParser())->parse(self::fixture('102.json')));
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
		$recipe = (new RecipeParser())->parse(json_encode([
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
		$recipe = (new RecipeParser())->parse(json_encode([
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

	/** @param list<array<string,mixed>> $ways */
	private static function recipe(array $ways): RecipeDefinition {
		return (new RecipeParser())->parse(json_encode([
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
