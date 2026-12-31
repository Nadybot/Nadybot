<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Format\{MetaRecipeDefinition, RecipeDefinition, RecipeParser};
use Nadybot\Modules\RECIPE_MODULE\{RecipeController, RecipeItemIndex, RecipeItemRole, RecipeTerm};
use PHPUnit\Framework\Attributes\{CoversClass, Test, TestDox};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeController::class)]
#[CoversClass(RecipeDefinition::class)]
class RecipeIndexTest extends TestCase {
	#[Test]
	#[TestDox('S7 A number that follows the last word in a name belongs to the name')]
	public function s7NumberOfAName(): void {
		$this->assertTrue(RecipeController::isNumberOfName('mti aleph', 99, ['MTI Aleph 99']));
		$this->assertTrue(RecipeController::isNumberOfName('carbine type', 12, ["Kyr'Ozch Carbine - Type 12"]));
		$this->assertTrue(RecipeController::isNumberOfName('shell ql', 75, ['Source Excavator Shell (QL 75)']));
	}

	#[Test]
	#[TestDox('S7 Any other number is a QL')]
	public function s7NumberIsAQl(): void {
		$this->assertFalse(RecipeController::isNumberOfName('jealousy augmented', 20, []));
		$this->assertFalse(RecipeController::isNumberOfName('mti aleph 99', 50, ['MTI Aleph 99']));
		$this->assertFalse(RecipeController::isNumberOfName('carbine', 12, ["Kyr'Ozch Carbine - Type 12"]));
		$this->assertFalse(RecipeController::isNumberOfName('type', 1, ['Type 12']), 'only the whole number');
		$this->assertFalse(RecipeController::isNumberOfName('ype', 12, ['Type 12']), 'only the whole word');
		$this->assertFalse(RecipeController::isNumberOfName('a.b', 12, ['axb 12']), 'the word is no regular expression');
	}

	#[Test]
	#[TestDox('S9 A hit that cannot be made in the QL has its range')]
	public function s9QlLimit(): void {
		$recipe = self::recipe('102.json');
		$this->assertNull(RecipeController::qlLimit($recipe, 20));
		$this->assertNull(RecipeController::qlLimit($recipe, 50));
		$this->assertSame(' (only QL 20-50)', RecipeController::qlLimit($recipe, 19));
		$this->assertSame(' (only QL 20-50)', RecipeController::qlLimit($recipe, 51));
	}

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
	public function theIndexHasOneRowPerItemWithItsLowIdAndQlRange(): void {
		$this->assertSame(
			[
				'102 136624 needed 1-200',
				'102 136622 needed 1-200',
				'102 205738 needed 20-20',
				'102 161699 needed 1-1',
				'102 164952 needed 1-200',
				'102 164557 needed 1-200',
				'102 205741 intermediate 20-20',
				'102 164953 intermediate 1-200',
				'102 164955 intermediate 1-200',
				'102 205742 result 20-50',
			],
			self::rows(RecipeController::indexRows(102, self::recipe('102.json'))),
		);
	}

	#[Test]
	public function aliasesOfOneItemWithTheSameRoleShareOneRowOverAllTheirQls(): void {
		$recipe = (new RecipeParser())->parse(<<<'JSON'
			{"name": "Twice", "items": {
				"low": {"lowId": 1, "highId": 2, "minQl": 10, "maxQl": 20},
				"high": {"lowId": 1, "highId": 2, "ql": 150},
				"tool": {"lowId": 3, "highId": 3, "ql": 1},
				"result": {"lowId": 4, "highId": 4, "ql": 1}
			}, "steps": [
				{"result": {"item": "result"}, "ways": [
					{"source": {"item": "tool", "consumed": false}, "target": {"item": "low", "consumed": true}},
					{"source": {"item": "tool", "consumed": false}, "target": {"item": "high", "consumed": true}}
				]}
			]}
			JSON);
		$this->assertSame(
			['7 1 needed 10-150', '7 3 needed 1-1', '7 4 result 1-1'],
			self::rows(RecipeController::indexRows(7, $recipe)),
		);
	}

	#[Test]
	public function theItemsOfAMetaRecipeAreRelated(): void {
		$meta = (new RecipeParser())->parse(<<<'JSON'
			{"name": "Ofab Weapons", "items": {
				"bio": {"lowId": 265321, "highId": 265322, "minQl": 1, "maxQl": 300},
				"shark": {"lowId": 265068, "highId": 265068, "ql": 300}
			}}
			JSON);
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$this->assertSame(
			['591 265321 related 1-300', '591 265068 related 300-300'],
			self::rows(RecipeController::indexRows(591, $meta)),
		);
	}

	#[Test]
	public function objectsAndNpcsAreTermsAndNotIndexed(): void {
		$recipe = self::recipe('world.json');
		$this->assertCount(5, RecipeController::indexRows(1, $recipe), 'only the five items');
		$this->assertSame(
			['Control Tower', 'Defender of the Three', 'Chimera Monitor', 'Altar'],
			array_map(static fn (RecipeTerm $term): string => $term->term, RecipeController::terms(1, $recipe)),
		);
	}

	#[Test]
	public function aNameIsATermOnlyOnce(): void {
		$recipe = (new RecipeParser())->parse('{"name": "Two Altars", "items": {"one": {"object": "Altar"}, "two": {"object": "Altar"}}}');
		$this->assertCount(1, RecipeController::terms(1, $recipe));
	}

	#[Test]
	#[TestDox('S3: a QL within one of the ranges gets no QL-NOTE')]
	public function s3QlWithinARange(): void {
		$this->assertNull(RecipeController::qlNote(150, [self::row(1, 19), self::row(120, 200)], 200));
	}

	#[Test]
	#[TestDox('S3: a QL outside every range gets one')]
	public function s3QlOutsideTheRanges(): void {
		$this->assertSame(' (needs QL 120-150)', RecipeController::qlNote(10, [self::row(120, 150)], 200));
	}

	#[Test]
	#[TestDox('S3: rows with the role result give no range')]
	public function s3ResultRowsGiveNoRange(): void {
		$this->assertNull(RecipeController::qlNote(10, [self::row(120, 200, RecipeItemRole::Result)], 200));
		$this->assertSame(
			' (needs QL 50)',
			RecipeController::qlNote(10, [self::row(120, 200, RecipeItemRole::Result), self::row(50, 50)], 200),
		);
	}

	#[Test]
	#[TestDox('S3: rows of a meta recipe give their range')]
	public function s3RelatedRowsGiveTheirRange(): void {
		$this->assertSame(' (needs QL 300)', RecipeController::qlNote(10, [self::row(300, 300, RecipeItemRole::Related)], 300));
	}

	#[Test]
	#[TestDox('S4: one QL is {ql}')]
	public function s4OneQl(): void {
		$this->assertSame(' (needs QL 17)', RecipeController::qlNote(10, [self::row(17, 17)], 200));
	}

	#[Test]
	#[TestDox('S4: a range up to the top QL is {min}+ (F16.2, F16.3)')]
	public function s4UpToTheTopQl(): void {
		$this->assertSame(' (needs QL 120+)', RecipeController::qlNote(10, [self::row(120, 200)], 200));
		$this->assertSame(' (needs QL 120-200)', RecipeController::qlNote(10, [self::row(120, 200)], null), 'without a top QL');
	}

	#[Test]
	#[TestDox('S4: two ranges are joined with " or ", in ascending order, without doubles')]
	public function s4TwoRanges(): void {
		$this->assertSame(
			' (needs QL 1-19 or 200)',
			RecipeController::qlNote(150, [self::row(200, 200), self::row(1, 19), self::row(200, 200, RecipeItemRole::Intermediate)], 300),
		);
	}

	#[Test]
	#[TestDox('S4: more ranges are joined with ", ", the last one with ", or "')]
	public function s4MoreRanges(): void {
		$this->assertSame(
			' (needs QL 1-19, 50-60, or 200)',
			RecipeController::qlNote(150, [self::row(200, 200), self::row(50, 60), self::row(1, 19)], 300),
		);
	}

	/**
	 * @param list<RecipeItemIndex> $rows
	 *
	 * @return list<string>
	 */
	private static function rows(array $rows): array {
		return array_map(
			static fn (RecipeItemIndex $row): string => "{$row->recipe_id} {$row->item_id} {$row->role->value} {$row->min_ql}-{$row->max_ql}",
			$rows,
		);
	}

	private static function row(int $min, int $max, RecipeItemRole $role=RecipeItemRole::Needed): RecipeItemIndex {
		return new RecipeItemIndex(recipe_id: 1, item_id: 1, role: $role, min_ql: $min, max_ql: $max);
	}

	private static function recipe(string $fixture): RecipeDefinition {
		$json = file_get_contents(__DIR__ . "/fixtures/{$fixture}");
		self::assertIsString($json);
		return (new RecipeParser())->parseRecipe($json);
	}
}
