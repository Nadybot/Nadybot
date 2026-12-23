<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Core\Types\Skill;
use Nadybot\Modules\RECIPE_MODULE\Filigree\{Filigree, FiligreeMetal, FiligreeRecipe};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, QlResolver, QlRule, RecipeDefinition, Side};
use PHPUnit\Framework\Attributes\{CoversClass, Test, TestDox};
use PHPUnit\Framework\TestCase;

/** The ways of docs/RecipeDisplay.md, G1 */
#[CoversClass(FiligreeRecipe::class)]
class FiligreeRecipeTest extends TestCase {
	#[Test]
	#[TestDox('G1.1 The recipe has the ways cut, wire, ring and set, in this order')]
	public function theWaysAreCutWireRingAndSet(): void {
		$recipe = self::recipe(FiligreeMetal::Gold);
		$this->assertSame('Gold Filigree Ring set with a Perfectly Cut Black opal', $recipe->name);
		$combines = [];
		foreach ($recipe->steps as $step) {
			$way = $step->ways[0];
			$combines[] = "{$way->source->item}+{$way->target?->item}={$step->results[0]->item}";
		}
		$this->assertSame(['cutter+gem=cut', 'machine+liquid=wire', 'template+wire=ring', 'ring+cut=result'], $combines);
	}

	#[Test]
	#[TestDox('G1.1 Only the gem cutter and the wire drawing machine are not used up')]
	public function onlyTheCutterAndTheMachineAreKept(): void {
		$kept = [];
		foreach (self::recipe(FiligreeMetal::Silver)->steps as $step) {
			foreach ([$step->ways[0]->source, $step->ways[0]->target] as $use) {
				if (isset($use) && !$use->consumed) {
					$kept[] = $use->item;
				}
			}
		}
		$this->assertSame(['cutter', 'machine'], $kept);
	}

	#[Test]
	#[TestDox('G1.1 The machine needs 30% of the liquid metal, the gem 80% or 85% of the ring')]
	public function theLimitsOfTheMachineAndTheGem(): void {
		$recipe = self::recipe(FiligreeMetal::Platinum);
		$this->assertEquals(new QlRule(Filigree::MACHINE_SHARE, Side::Target), $recipe->steps[FiligreeRecipe::WIRE]->ways[0]->source->minQl);
		$this->assertEquals(new QlRule(0.85, Side::Source), $recipe->steps[FiligreeRecipe::SET]->ways[0]->target?->minQl);
		$this->assertEquals(new QlRule(0.8, Side::Source), self::recipe(FiligreeMetal::Gold)->steps[FiligreeRecipe::SET]->ways[0]->target?->minQl);
	}

	#[Test]
	#[TestDox('G1.2 The skills have the factors of the metal, of the target, and of the ring when setting the gem')]
	public function theSkillsHaveTheFactorsOfTheMetal(): void {
		$recipe = self::recipe(FiligreeMetal::Silver);
		$skills = [];
		foreach ($recipe->steps as $step) {
			$line = [];
			foreach ($step->ways[0]->skills ?? [] as $req) {
				$line[] = "{$req->skill->value}:{$req->factor}:{$req->of?->value}";
			}
			$skills[] = implode(',', $line);
		}
		$this->assertSame([
			Skill::MechEngi->value . ':5:target,' . Skill::Agility->value . ':1.9:target',
			Skill::MechEngi->value . ':4.5:target',
			Skill::MechEngi->value . ':4.1:target,' . Skill::Agility->value . ':1.5:target',
			Skill::MechEngi->value . ':4.65:source,' . Skill::Agility->value . ':1.72:source',
		], $skills);
	}

	#[Test]
	#[TestDox('G1.3 The QLs are computed back from the QL of the ring set with the gem')]
	public function theQlsAreComputedFromTheRing(): void {
		$qls = QlResolver::resolve(self::recipe(FiligreeMetal::Platinum), 250);
		$this->assertSame(250, $qls->of('ring'));
		$this->assertSame(250, $qls->of('liquid'));
		$this->assertSame(213, $qls->of(FiligreeRecipe::CUT_GEM));
		$this->assertSame(213, $qls->of('gem'));
		$this->assertSame(75, $qls->of('machine'));
		$this->assertSame(10, $qls->of('cutter'));
	}

	#[Test]
	#[TestDox('G1.4 The liquid metals, wires and rings have the QL range 1-250')]
	public function theMetalsHaveTheQlRangeOneToTwoFifty(): void {
		$recipe = self::recipe(FiligreeMetal::Gold);
		foreach (['liquid', 'wire', 'ring'] as $alias) {
			$ref = $recipe->items[$alias];
			$this->assertInstanceOf(ItemRef::class, $ref);
			$this->assertSame([1, Filigree::MAX_QL], [$ref->lowestQl(), $ref->highestQl()]);
		}
	}

	private static function recipe(FiligreeMetal $metal): RecipeDefinition {
		return FiligreeRecipe::of(
			$metal,
			'Black opal',
			new ItemRef(1, 2, minQl: 1, maxQl: 200),
			new ItemRef(3, 4, minQl: 1, maxQl: 200),
			new ItemRef(5, 6, minQl: 1, maxQl: Filigree::MAX_QL),
		);
	}
}
