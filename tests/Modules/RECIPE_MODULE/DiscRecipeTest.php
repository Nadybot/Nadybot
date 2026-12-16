<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use function Amp\File\read;
use InvalidArgumentException;
use Nadybot\Modules\RECIPE_MODULE\Disc\DiscRecipe;
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, RecipeDefinition, RecipeParser};
use PHPUnit\Framework\Attributes\{CoversClass, Test};

use PHPUnit\Framework\TestCase;

#[CoversClass(DiscRecipe::class)]
class DiscRecipeTest extends TestCase {
	#[Test]
	public function theItemsOfTheDiscReplaceTheOnesOfTheTemplate(): void {
		$template = self::template();
		$recipe = DiscRecipe::of($template, 'Nano Crystal (Gnat\'s Wing)', self::items(), 'Can be uploaded');
		$this->assertSame('Nano Crystal (Gnat\'s Wing)', $recipe->name);
		$this->assertSame('Can be uploaded', $recipe->notes);
		$this->assertSame($template->author, $recipe->author);
		$this->assertNull($recipe->partOf);
		foreach (self::items() as $alias => $ref) {
			$this->assertEquals($ref, $recipe->items[$alias]);
		}
		$this->assertEquals($template->items['emitter'], $recipe->items['emitter']);
		$this->assertSame($template->steps, $recipe->steps);
		$this->assertSame(array_keys($template->items), array_values(array_intersect(array_keys($template->items), array_keys($recipe->items))));
	}

	#[Test]
	public function theNotesOfTheTemplateAreNotKept(): void {
		$this->assertNull(DiscRecipe::of(self::template(), 'Test', self::items())->notes);
	}

	#[Test]
	public function aMissingItemOfTheDiscIsAnError(): void {
		$items = self::items();
		unset($items['pattern']);
		assert($items !== []);
		$this->expectException(InvalidArgumentException::class);
		DiscRecipe::of(self::template(), 'Test', $items);
	}

	#[Test]
	public function aTemplateWithoutAnAliasIsAnError(): void {
		$template = self::template();
		$items = $template->items;
		unset($items['library']);
		assert($items !== []);
		$this->expectException(InvalidArgumentException::class);
		DiscRecipe::of(new RecipeDefinition($template->name, $items, $template->steps), 'Test', self::items());
	}

	#[Test]
	public function theRecipeIsMadeInTheQlOfTheNanoCrystal(): void {
		$this->assertSame(169, DiscRecipe::of(self::template(), 'Test', self::items())->singleResultQl());
	}

	#[Test]
	public function theAlternativeTemplateNeedsOnlyTheDiscThePreparedCrystalAndTheNano(): void {
		$template = self::template(DiscRecipe::ALTERNATIVE_TEMPLATE);
		$items = [
			'disc' => new ItemRef(297_362, 297_362, ql: 5),
			'prepared-crystal' => new ItemRef(297_358, 297_359, minQl: 1, maxQl: 255),
			'nano-crystal' => new ItemRef(297_333, 297_333, ql: 1),
		];
		$recipe = DiscRecipe::of($template, 'Nano Crystal (Spirit Siphon)', $items, aliases: DiscRecipe::ALTERNATIVE_ALIASES);
		foreach ($items as $alias => $ref) {
			$this->assertEquals($ref, $recipe->items[$alias]);
		}
		$this->assertArrayNotHasKey('library', $recipe->items);
		$this->assertArrayNotHasKey('pattern', $recipe->items);
		$this->assertSame($template->steps, $recipe->steps);
	}

	#[Test]
	public function theAlternativeTemplateHasAllItsAliases(): void {
		$template = self::template(DiscRecipe::ALTERNATIVE_TEMPLATE);
		foreach (DiscRecipe::ALTERNATIVE_ALIASES as $alias) {
			$this->assertArrayHasKey($alias, $template->items);
		}
	}

	#[Test]
	public function theAlternativeAliasesAreCheckedToo(): void {
		$this->expectException(InvalidArgumentException::class);
		DiscRecipe::of(
			self::template(DiscRecipe::ALTERNATIVE_TEMPLATE),
			'Test',
			['disc' => new ItemRef(297_362, 297_362, ql: 5), 'nano-crystal' => new ItemRef(297_333, 297_333, ql: 1)],
			aliases: DiscRecipe::ALTERNATIVE_ALIASES,
		);
	}

	private static function template(int $id=DiscRecipe::TEMPLATE): RecipeDefinition {
		return (new RecipeParser())->parseRecipe(read(__DIR__ . '/../../../src/Modules/RECIPE_MODULE/recipes/' . $id . '.json'));
	}

	/** @return non-empty-array<string,ItemRef> */
	private static function items(): array {
		return [
			'disc' => new ItemRef(160_855, 160_855, ql: 169),
			'library' => new ItemRef(144_797, 149_858, minQl: 1, maxQl: 255),
			'algorithm' => new ItemRef(1, 1, ql: 169),
			'programmed-emitter' => new ItemRef(2, 2, ql: 169),
			'pattern' => new ItemRef(144_779, 149_888, minQl: 1, maxQl: 255),
			'prepared-crystal' => new ItemRef(144_806, 144_805, minQl: 1, maxQl: 255),
			'nano-crystal' => new ItemRef(3, 3, ql: 169),
		];
	}
}
