<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\RECIPE_MODULE\Filigree\{Filigree, FiligreeMetal};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Filigree::class)]
#[CoversClass(FiligreeMetal::class)]
class FiligreeTest extends TestCase {
	#[Test]
	public function theGemNeedsEightyPercentOfTheRingAndEightyFiveForPlatinum(): void {
		$this->assertSame(200, Filigree::gemQl(FiligreeMetal::Silver, 250));
		$this->assertSame(200, Filigree::gemQl(FiligreeMetal::Gold, 250));
		$this->assertSame(213, Filigree::gemQl(FiligreeMetal::Platinum, 250));
		$this->assertSame(1, Filigree::gemQl(FiligreeMetal::Gold, 1));
	}

	#[Test]
	public function aGemLimitsTheQlOfTheRing(): void {
		$this->assertSame(187, Filigree::maxRingQl(FiligreeMetal::Gold, 150));
		$this->assertSame(176, Filigree::maxRingQl(FiligreeMetal::Platinum, 150));
		$this->assertSame(Filigree::MAX_QL, Filigree::maxRingQl(FiligreeMetal::Gold, 400));
		$this->assertSame(250, Filigree::maxRingQl(FiligreeMetal::Gold, Filigree::gemQl(FiligreeMetal::Gold, 250)));
	}

	#[Test]
	public function skillsAreRoundedUp(): void {
		$this->assertSame(1_000, Filigree::atLeast(Filigree::CUT_ME, 200));
		$this->assertSame(380, Filigree::atLeast(Filigree::CUT_AGI, 200));
		$this->assertSame(413, Filigree::atLeast(FiligreeMetal::Gold->ringAgi(), 250));
		$this->assertSame(1_163, Filigree::atLeast(FiligreeMetal::Silver->setMe(), 250));
		$this->assertSame(75, Filigree::atLeast(Filigree::MACHINE_SHARE, 250));
	}

	#[Test]
	public function theGemOfAnItemIsFoundInRingsAndGems(): void {
		$this->assertSame(['Black opal', true], Filigree::gemOf('Platinum Filigree Ring set with a Perfectly Cut Black opal'));
		$this->assertSame(['Ruby', true], Filigree::gemOf('Silver Filigree Ring set with a Ruby'));
		$this->assertSame(['Ruby Pearl', false], Filigree::gemOf('Perfectly Cut Ruby Pearl'));
		$this->assertSame(['Almandine', false], Filigree::gemOf('Almandine'));
	}

	#[Test]
	public function shadowlandsGemsAreToldApart(): void {
		$this->assertTrue(Filigree::isShadowlands('black opal'));
		$this->assertFalse(Filigree::isShadowlands('Pearl of Rubi-Ka'));
		$this->assertFalse(Filigree::isShadowlands('Ruby'));
	}
}
