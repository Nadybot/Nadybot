<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\Format\ItemFamily;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(ItemFamily::class)]
class ItemFamilyTest extends TestCase {
	#[Test]
	public function anItemCoversItsOwnQls(): void {
		$family = self::family();
		[$low] = $family;
		$this->assertSame([$low], ItemFamily::cover($low, [], 100, 199));
		$this->assertSame([$low], ItemFamily::cover($low, $family, 120, 150));
	}

	#[Test]
	public function theFamilyCoversARangeBeyondTheItem(): void {
		$family = self::family();
		[$low, $mid, $high] = $family;
		$this->assertSame([$low, $mid, $high], ItemFamily::cover($low, [$high, $low, $mid], 100, 300));
		$this->assertSame([$mid, $high], ItemFamily::cover($low, $family, 250, 300));
		$this->assertSame([$low, $mid], ItemFamily::cover($high, $family, 150, 250));
	}

	#[Test]
	public function aRangeOutsideTheFamilyOrOverAGapIsNotCovered(): void {
		$family = self::family();
		[$low, , $high] = $family;
		$this->assertNull(ItemFamily::cover($low, [], 100, 300));
		$this->assertNull(ItemFamily::cover($low, $family, 100, 301));
		$this->assertNull(ItemFamily::cover($low, $family, 50, 150));
		$this->assertNull(ItemFamily::cover($low, [$low, $high], 100, 300));
	}

	#[Test]
	public function aQlFallsIntoItsPart(): void {
		$family = self::family();
		[$low, $mid, $high] = $family;
		$this->assertSame($low, ItemFamily::at($family, 199));
		$this->assertSame($mid, ItemFamily::at($family, 200));
		$this->assertSame($high, ItemFamily::at($family, 300));
		$this->assertSame($low, ItemFamily::at($family, 1));
		$this->assertSame($high, ItemFamily::at($family, 400));
	}

	#[Test]
	public function theLinksAreTheEndsOfEachPartWithinTheRange(): void {
		$this->assertSame([100, 199, 200, 299, 300], ItemFamily::linkQls(self::family(), 100, 300));
		$this->assertSame([150, 199, 200, 250], ItemFamily::linkQls(array_slice(self::family(), 0, 2), 150, 250));
	}

	/** @return list<AODBEntry> */
	private static function family(): array {
		return [
			self::item(212_213, 212_214, 100, 199),
			self::item(212_215, 212_216, 200, 299),
			self::item(212_217, 212_217, 300, 300),
		];
	}

	private static function item(int $lowId, int $highId, int $lowQl, int $highQl): AODBEntry {
		return new AODBEntry(
			lowid: $lowId,
			highid: $highId,
			lowql: $lowQl,
			highql: $highQl,
			name: 'Inamorata Pistol',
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
