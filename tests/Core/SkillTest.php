<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use Nadybot\Core\Types\Skill;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Skill::class)]
class SkillTest extends TestCase {
	#[Test]
	public function skillsHaveTheirUsualShortNames(): void {
		$this->assertSame('INT', Skill::Intelligence->abbreviation());
		$this->assertSame('PSY', Skill::Psychic->abbreviation());
		$this->assertSame('MC', Skill::MC->abbreviation());
		$this->assertSame('TS', Skill::TS->abbreviation());
		$this->assertSame('QFT', Skill::QuantumFT->abbreviation());
		$this->assertSame('B&E', Skill::BreakAndAntry->abbreviation());
	}

	#[Test]
	public function aSkillWithoutAShortNameUsesItsNameInTheGame(): void {
		$this->assertSame(Skill::Pistol->inGame(), Skill::Pistol->abbreviation());
	}

	#[Test]
	public function everySkillHasAShortName(): void {
		foreach (Skill::cases() as $skill) {
			$this->assertNotSame('', $skill->abbreviation(), $skill->name);
		}
	}
}
