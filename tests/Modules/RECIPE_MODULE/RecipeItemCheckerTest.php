<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\Format\{RecipeDefinition, RecipeItemChecker, RecipeParser};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeItemChecker::class)]
class RecipeItemCheckerTest extends TestCase {
	#[Test]
	public function acceptsItemsThatMatchTheDatabase(): void {
		$this->assertSame([], self::checker(
			self::item(1, 1, 1, 300, 'Tool'),
			self::item(2, 3, 1, 200, 'Base'),
			self::item(5, 6, 1, 200, 'Result'),
		)->problems(self::recipe()));
	}

	#[Test]
	public function reportsAMissingItem(): void {
		$this->assertSame(
			['items.base: there is no item with the low ID 2'],
			self::checker(self::item(1, 1, 1, 300, 'Tool'), self::item(5, 6, 1, 200, 'Result'))->problems(self::recipe()),
		);
	}

	#[Test]
	public function reportsAHighIdUsedAsLowId(): void {
		$recipe = self::recipe('{"lowId": 3, "highId": 3, "minQl": 1, "maxQl": 200}');
		$this->assertSame(
			['items.base: there is no item with the low ID 3'],
			self::checker(
				self::item(1, 1, 1, 300, 'Tool'),
				self::item(2, 3, 1, 200, 'Base'),
				self::item(5, 6, 1, 200, 'Result'),
			)->problems($recipe),
		);
	}

	#[Test]
	public function reportsAWrongHighId(): void {
		$this->assertSame(
			['items.base: the high ID of Base is 4, not 3'],
			self::checker(
				self::item(1, 1, 1, 300, 'Tool'),
				self::item(2, 4, 1, 200, 'Base'),
				self::item(5, 6, 1, 200, 'Result'),
			)->problems(self::recipe()),
		);
	}

	#[Test]
	public function reportsQlsTheItemDoesNotHave(): void {
		$this->assertSame(
			[
				'items.tool: Tool exists in QL 20-300, not in QL 10',
				'items.base: Base exists in QL 1-150, not in QL 1-200',
			],
			self::checker(
				self::item(1, 1, 20, 300, 'Tool'),
				self::item(2, 3, 1, 150, 'Base'),
				self::item(5, 6, 1, 200, 'Result'),
			)->problems(self::recipe()),
		);
	}

	private static function checker(AODBEntry ...$entries): RecipeItemChecker {
		$byId = [];
		foreach ($entries as $entry) {
			$byId[$entry->lowid] = $entry;
			$byId[$entry->highid] = $entry;
		}
		return new RecipeItemChecker(static fn (int $id): ?AODBEntry => $byId[$id] ?? null);
	}

	private static function recipe(string $base='{"lowId": 2, "highId": 3, "minQl": 1, "maxQl": 200}'): RecipeDefinition {
		return (new RecipeParser())->parseRecipe(<<<JSON
			{
				"name": "Test",
				"items": {
					"tool": {"lowId": 1, "highId": 1, "ql": 10},
					"base": {$base},
					"result": {"lowId": 5, "highId": 6, "minQl": 1, "maxQl": 200}
				},
				"steps": [{
					"result": {"item": "result"},
					"ways": [{
						"source": {"item": "tool", "consumed": false},
						"target": {"item": "base", "consumed": true}
					}]
				}]
			}
			JSON);
	}

	private static function item(int $lowId, int $highId, int $lowQl, int $highQl, string $name): AODBEntry {
		return new AODBEntry(
			lowid: $lowId,
			highid: $highId,
			lowql: $lowQl,
			highql: $highQl,
			name: $name,
			icon: 0,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Misc,
			froob_friendly: true,
			properties: 0,
		);
	}
}
