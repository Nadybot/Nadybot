<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Core\Types\Skill;
use Nadybot\Modules\RECIPE_MODULE\Format\{BumpRule, MaxBumpRange, QlRule, Side};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(BumpRule::class)]
class BumpRuleTest extends TestCase {
	/** The implant-cluster example of docs/RecipeFormat.md of Nadybot/Recipes */
	private static function clusters(): BumpRule {
		return new BumpRule(
			skill: Skill::NanoProgramming,
			threshold: new QlRule(1.0, Side::Source),
			every: 100,
			addQl: 1,
			maxBump: [
				new MaxBumpRange(1, 49, 0),
				new MaxBumpRange(50, 99, 1),
				new MaxBumpRange(100, 149, 2),
				new MaxBumpRange(150, 199, 3),
			],
		);
	}

	#[Test]
	public function theCapIsTheValueOfTheMaxBumpRangeTheBaseQlFallsInto(): void {
		$clusters = self::clusters();
		$this->assertSame(0, $clusters->cap(1));
		$this->assertSame(1, $clusters->cap(50));
		$this->assertSame(1, $clusters->cap(99));
		$this->assertSame(2, $clusters->cap(100));
		$this->assertSame(3, $clusters->cap(199));
	}

	#[Test]
	public function aBaseQlOutsideTheMaxBumpRangesIsUncapped(): void {
		$this->assertNull(self::clusters()->cap(200));
		$this->assertNull(self::clusters()->cap(299));
		$this->assertNull((new BumpRule(skill: Skill::NanoProgramming))->cap(10));
		$this->assertNull((new BumpRule(skill: Skill::NanoProgramming, maxBump: []))->cap(10));
	}

	#[Test]
	public function theCeilingIsTheBasePlusTheCap(): void {
		$this->assertSame(10, self::clusters()->ceiling(base: 10, idMax: 300));
		$this->assertSame(98, self::clusters()->ceiling(base: 97, idMax: 300));
		$this->assertSame(149, self::clusters()->ceiling(base: 147, idMax: 300));
		$this->assertSame(202, self::clusters()->ceiling(base: 199, idMax: 300));
	}

	#[Test]
	public function theCeilingNeverLeavesTheQlRangeOfThePairOfIds(): void {
		// the example of the maintainer: a pair that covers QL 1-200, a base of
		// 199 and a cap of 3 can make QL 200, never 202
		$this->assertSame(200, self::clusters()->ceiling(base: 199, idMax: 200));
		// a cap of 0 keeps the result where the combine is
		$this->assertSame(40, self::clusters()->ceiling(base: 40, idMax: 200));
		// cap 3 at 187
		$this->assertSame(190, self::clusters()->ceiling(base: 187, idMax: 200));
	}

	#[Test]
	public function theCeilingWithoutACapIsThePairOfIds(): void {
		// uncapped by maxBump, the highest QL of the pair is all that is known
		$uncapped = new BumpRule(skill: Skill::NanoProgramming, every: 100, addQl: 1);
		$this->assertSame(200, $uncapped->ceiling(base: 199, idMax: 200));
		$noTable = new BumpRule(skill: Skill::NanoProgramming, maxBump: [
			new MaxBumpRange(1, 99, 2),
		]);
		$this->assertSame(200, $noTable->ceiling(base: 199, idMax: 200), 'a QL without a range has no cap given');
	}

	#[Test]
	public function theCeilingIsUnknownWithoutAnyCap(): void {
		$this->assertNull((new BumpRule(skill: Skill::NanoProgramming))->ceiling(base: 199));
		$this->assertNull(self::clusters()->ceiling(base: 299));
	}
}
