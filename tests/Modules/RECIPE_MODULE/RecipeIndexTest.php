<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\Format\{MetaRecipeDefinition, RecipeDefinition, RecipeParser};
use Nadybot\Modules\RECIPE_MODULE\{RecipeController, RecipeItemIndex, RecipeItemRole};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeController::class)]
#[CoversClass(RecipeDefinition::class)]
class RecipeIndexTest extends TestCase {
	#[Test]
	public function itemsAreNeededIntermediateOrResult(): void {
		$this->assertSame(
			[
				'fragment' => RecipeItemRole::Needed,
				'chip' => RecipeItemRole::Needed,
				'salesman' => RecipeItemRole::Needed,
				'interface' => RecipeItemRole::Needed,
				'inactive' => RecipeItemRole::Needed,
				'tool' => RecipeItemRole::Needed,
				'transformed' => RecipeItemRole::Intermediate,
				'activated' => RecipeItemRole::Intermediate,
				'stabilized' => RecipeItemRole::Intermediate,
				'repairman' => RecipeItemRole::Result,
			],
			self::recipe('102.json')->itemRoles(),
		);
	}

	#[Test]
	public function theIndexHasTheLowAndHighIdOfEveryItem(): void {
		$rows = array_map(
			static fn (RecipeItemIndex $row): string => "{$row->recipe_id} {$row->item_id} {$row->role->value}",
			RecipeController::indexRows(102, self::recipe('102.json')),
		);
		$this->assertContains('102 136624 needed', $rows);
		$this->assertContains('102 136625 needed', $rows);
		$this->assertContains('102 205742 result', $rows);
		$this->assertContains('102 205743 result', $rows);
		$this->assertContains('102 164953 intermediate', $rows);
		$this->assertContains('102 205738 needed', $rows);
		$this->assertSame(count(array_unique($rows)), count($rows), 'an item with lowId = highId is indexed once');
	}

	#[Test]
	public function theSearchTextHasTheNameAndAllItemNames(): void {
		$items = [
			150_922 => self::item(150_922, 150_922, 'Screwdriver'),
			257_109 => self::item(257_109, 257_109, 'Low Recoil Diamondine Kick Pistol'),
		];
		$text = RecipeController::searchText(self::recipe('779.json'), static fn (int $id): ?AODBEntry => $items[$id] ?? null);
		$this->assertSame("perfected diamondine kick pistol\nscrewdriver\nlow recoil diamondine kick pistol", $text);
	}

	#[Test]
	public function theItemsOfAMetaRecipeAreRelated(): void {
		$meta = (new RecipeParser())->parse('{"name": "Ofab Weapons", "items": {"bio": {"lowId": 265321, "highId": 265322, "minQl": 1, "maxQl": 300}, "shark": {"lowId": 265068, "highId": 265068, "ql": 300}}}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$rows = array_map(
			static fn (RecipeItemIndex $row): string => "{$row->recipe_id} {$row->item_id} {$row->role->value}",
			RecipeController::indexRows(591, $meta),
		);
		$this->assertSame(['591 265321 related', '591 265322 related', '591 265068 related'], $rows);
		$items = [265_068 => self::item(265_068, 265_068, 'Ofab Shark Mk 1')];
		$this->assertSame(
			"ofab weapons\nofab shark mk 1",
			RecipeController::searchText($meta, static fn (int $id): ?AODBEntry => $items[$id] ?? null),
		);
	}

	#[Test]
	public function objectsAndNpcsAreSearchedByNameButNotIndexed(): void {
		$recipe = self::recipe('world.json');
		$rows = array_map(
			static fn (RecipeItemIndex $row): int => $row->item_id,
			RecipeController::indexRows(1, $recipe),
		);
		$this->assertNotContains(0, $rows);
		$this->assertCount(9, $rows, 'only the five items, with their low and high IDs');
		$text = RecipeController::searchText($recipe, static fn (int $id): ?AODBEntry => null);
		$this->assertSame("crystal filled by the source\ncontrol tower\ndefender of the three\nchimera monitor\naltar", $text);
	}

	private static function recipe(string $fixture): RecipeDefinition {
		$json = file_get_contents(__DIR__ . "/fixtures/{$fixture}");
		self::assertIsString($json);
		return (new RecipeParser())->parseRecipe($json);
	}

	private static function item(int $lowId, int $highId, string $name): AODBEntry {
		return new AODBEntry(
			lowid: $lowId,
			highid: $highId,
			lowql: 1,
			highql: 300,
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
