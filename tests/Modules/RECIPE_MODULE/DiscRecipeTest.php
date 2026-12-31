<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Disc\DiscRecipe;
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, RecipeDefinition, Step};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};

use PHPUnit\Framework\TestCase;

#[CoversClass(DiscRecipe::class)]
class DiscRecipeTest extends TestCase {
	#[Test]
	public function theStandardProcessHasTheItemsOfTheDisc(): void {
		$recipe = self::standard('Can be uploaded');
		$this->assertSame("Nano Crystal (Gnat's Wing)", $recipe->name);
		$this->assertSame('Can be uploaded', $recipe->notes);
		$this->assertNull($recipe->partOf);
		$this->assertEquals(new ItemRef(160_855, 160_855, ql: 169), $recipe->items['disc']);
		$this->assertEquals(new ItemRef(144_792, 149_843, minQl: 1, maxQl: 255), $recipe->items['library']);
		$this->assertEquals(new ItemRef(1, 1, ql: 169), $recipe->items['algorithm']);
		$this->assertEquals(new ItemRef(2, 2, ql: 169), $recipe->items['programmed-emitter']);
		$this->assertEquals(new ItemRef(144_774, 149_873, minQl: 1, maxQl: 255), $recipe->items['pattern']);
		$this->assertEquals(new ItemRef(144_806, 149_827, minQl: 1, maxQl: 255), $recipe->items['prepared-crystal']);
		$this->assertEquals(new ItemRef(3, 3, ql: 169), $recipe->items['nano-crystal']);
	}

	#[Test]
	public function theStandardProcessBuildsTheNanoInSevenSteps(): void {
		$this->assertSame(
			['algorithm', 'programmed-emitter', 'ore', 'carbon-crystal', 'program-crystal', 'prepared-crystal', 'nano-crystal'],
			self::results(self::standard()),
		);
	}

	#[Test]
	public function theAlternativeProcessNeedsNoLibraryAndNoPattern(): void {
		$recipe = self::alternative();
		$this->assertSame(['ore', 'carbon-crystal', 'program-crystal', 'prepared-crystal', 'nano-crystal'], self::results($recipe));
		$this->assertArrayNotHasKey('library', $recipe->items);
		$this->assertArrayNotHasKey('pattern', $recipe->items);
	}

	#[Test]
	public function withoutNotesTheRecipeHasNone(): void {
		$this->assertNull(self::standard()->notes);
		$this->assertNull(self::alternative()->notes);
	}

	#[Test]
	public function theRecipeIsMadeInTheQlOfTheNanoCrystal(): void {
		$this->assertSame(169, self::standard()->singleResultQl());
		$this->assertSame(1, self::alternative()->singleResultQl());
	}

	/** @return array<string,array{RecipeDefinition}> */
	public static function recipes(): array {
		return ['standard' => [self::standard()], 'alternative' => [self::alternative()]];
	}

	#[Test]
	#[DataProvider('recipes')]
	public function everyItemIsUsedAndEveryUsedItemExists(RecipeDefinition $recipe): void {
		$used = [];
		foreach ($recipe->steps as $step) {
			foreach ($step->resultItems() as $alias) {
				$used[$alias] = true;
			}
			foreach ($step->ways as $way) {
				$used[$way->source->item] = true;
				if (isset($way->target)) {
					$used[$way->target->item] = true;
				}
			}
		}
		$this->assertEqualsCanonicalizing(array_keys($recipe->items), array_keys($used));
	}

	/** @return list<string> The results of the steps, in order */
	private static function results(RecipeDefinition $recipe): array {
		return array_merge(...array_map(static fn (Step $step): array => array_values($step->resultItems()), $recipe->steps));
	}

	private static function standard(?string $notes=null): RecipeDefinition {
		return DiscRecipe::standard(
			name: "Nano Crystal (Gnat's Wing)",
			disc: new ItemRef(160_855, 160_855, ql: 169),
			library: new ItemRef(144_792, 149_843, minQl: 1, maxQl: 255),
			algorithm: new ItemRef(1, 1, ql: 169),
			programmedEmitter: new ItemRef(2, 2, ql: 169),
			pattern: new ItemRef(144_774, 149_873, minQl: 1, maxQl: 255),
			preparedCrystal: new ItemRef(144_806, 149_827, minQl: 1, maxQl: 255),
			nanoCrystal: new ItemRef(3, 3, ql: 169),
			notes: $notes,
		);
	}

	private static function alternative(): RecipeDefinition {
		return DiscRecipe::alternative(
			name: 'Nano Crystal (Spirit Siphon)',
			disc: new ItemRef(297_362, 297_362, ql: 5),
			preparedCrystal: new ItemRef(297_358, 297_359, minQl: 1, maxQl: 255),
			nanoCrystal: new ItemRef(297_333, 297_333, ql: 1),
		);
	}
}
