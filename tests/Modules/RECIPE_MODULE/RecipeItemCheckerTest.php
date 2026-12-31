<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemSources, RecipeDefinition, RecipeItemChecker, RecipeParser};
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
	public function skipsObjectsAndNpcs(): void {
		$checker = self::checker(self::item(1, 1, 1, 300, 'Tool'), self::item(5, 6, 1, 200, 'Result'));
		$this->assertSame([], $checker->problems(self::recipe('{"object": "Control Tower", "minQl": 100}')));
		$this->assertSame([], $checker->problems(self::recipe('{"npc": "Jobe Researcher"}')));
	}

	#[Test]
	public function checksTheItemSources(): void {
		$checker = self::checker(self::item(1, 2, 1, 200, 'Tool'));
		$sources = static fn (int $lowId, int $highId, string $source): ItemSources => (new RecipeParser())->parseItemSourcesEntry(
			"{\"item\": {\"lowId\": {$lowId}, \"highId\": {$highId}}, \"sources\": [{$source}]}"
		);
		$this->assertSame([], $checker->sourceProblems($sources(1, 2, '{"type": "shop", "name": "X", "minQl": 1, "maxQl": 200}')));
		$this->assertSame([], $checker->sourceProblems($sources(1, 2, '{"type": "drop", "mob": "X"}')));
		$this->assertSame(['item: there is no item with the low ID 3'], $checker->sourceProblems($sources(3, 3, '{"type": "drop", "mob": "X"}')));
		$this->assertSame(['item: the high ID of Tool is 2, not 1'], $checker->sourceProblems($sources(1, 1, '{"type": "drop", "mob": "X"}')));
		$this->assertSame(
			['sources[0]: Tool exists in QL 1-200, not in QL 250'],
			$checker->sourceProblems($sources(1, 2, '{"type": "shop", "name": "X", "minQl": 250}')),
		);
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

	#[Test]
	public function acceptsAQlRangeThatSpansTheFamily(): void {
		$family = [self::item(2, 3, 1, 199, 'Base'), self::item(4, 4, 200, 300, 'Base')];
		$tool = self::item(1, 1, 1, 300, 'Tool');
		$result = self::item(5, 6, 1, 200, 'Result');
		$byLowId = [];
		$byPair = [];
		foreach ([$tool, ...$family, $result] as $entry) {
			$byLowId[$entry->lowid] = $entry;
			$byLowId[$entry->highid] = $entry;
			$byPair["{$entry->lowid}/{$entry->highid}"] = $entry;
		}
		$checker = new RecipeItemChecker(
			static fn (int $lowId, int $highId): ?AODBEntry => $byPair["{$lowId}/{$highId}"] ?? null,
			static fn (int $id): ?AODBEntry => $byLowId[$id] ?? null,
			static fn (int $lowId): array => ($lowId === 2) ? $family : [],
		);
		$this->assertSame([], $checker->problems(self::recipe('{"lowId": 2, "highId": 3, "minQl": 1, "maxQl": 300}')));
		$this->assertSame(
			['items.base: Base exists in QL 1-199, not in QL 1-301'],
			$checker->problems(self::recipe('{"lowId": 2, "highId": 3, "minQl": 1, "maxQl": 301}')),
		);
	}

	#[Test]
	public function acceptsAnItemThatIsTheHighIdOfAnotherSegment(): void {
		// "64 NCU Memory": the single-QL end of a stepped family, its own low and
		// high ID are equal. An unpredictable ID lookup would find the segment
		// before it, whose high ID it also is, and wrongly reject the reference
		$checker = self::checker(
			self::item(1, 1, 1, 300, 'Tool'),
			self::item(36_781, 95_520, 120, 199, 'Platform'),
			self::item(95_520, 95_520, 200, 200, '64 NCU Memory'),
			self::item(5, 6, 1, 200, 'Result'),
		);
		$this->assertSame([], $checker->problems(self::recipe('{"lowId": 95520, "highId": 95520, "ql": 200}')));
	}

	#[Test]
	public function acceptsAQlRangeThatSpansASteppedFamilyFromItsLastSegment(): void {
		$family = [
			self::item(36_778, 95_519, 1, 119, 'Platform'),
			self::item(95_519, 95_520, 120, 199, 'Platform'),
			self::item(95_520, 95_520, 200, 200, '64 NCU Memory'),
		];
		$tool = self::item(1, 1, 1, 300, 'Tool');
		$result = self::item(5, 6, 1, 200, 'Result');
		$byLowId = [];
		$byPair = [];
		foreach ([$tool, ...$family, $result] as $entry) {
			$byLowId[$entry->lowid] = $entry;
			$byLowId[$entry->highid] = $entry;
			$byPair["{$entry->lowid}/{$entry->highid}"] = $entry;
		}
		$checker = new RecipeItemChecker(
			static fn (int $lowId, int $highId): ?AODBEntry => $byPair["{$lowId}/{$highId}"] ?? null,
			static fn (int $id): ?AODBEntry => $byLowId[$id] ?? null,
			static fn (int $lowId): array => ($lowId === 95_520) ? $family : [],
		);
		$this->assertSame([], $checker->problems(self::recipe('{"lowId": 95520, "highId": 95520, "minQl": 1, "maxQl": 200}')));
	}

	private static function checker(AODBEntry ...$entries): RecipeItemChecker {
		$byLowId = [];
		$byPair = [];
		foreach ($entries as $entry) {
			$byLowId[$entry->lowid] = $entry;
			$byLowId[$entry->highid] = $entry;
			$byPair["{$entry->lowid}/{$entry->highid}"] = $entry;
		}
		return new RecipeItemChecker(
			static fn (int $lowId, int $highId): ?AODBEntry => $byPair["{$lowId}/{$highId}"] ?? null,
			static fn (int $id): ?AODBEntry => $byLowId[$id] ?? null,
		);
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
