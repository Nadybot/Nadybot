<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\ItemSnapshot;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(ItemSnapshot::class)]
class ItemSnapshotTest extends TestCase {
	#[Test]
	public function aPairIsFoundOnlyWithItsHighId(): void {
		$items = self::snapshot();
		$this->assertSame('32 - 63 NCU Memory', $items->findByPair(36_781, 95_520)?->name);
		$this->assertNull($items->findByPair(36_781, 36_781));
		$this->assertNull($items->findByPair(1, 1));
	}

	#[Test]
	public function anIdIsALowIdFirstAndAsksTheDatabaseOtherwise(): void {
		$asked = [];
		$items = self::snapshot(static function (int $id) use (&$asked): ?AODBEntry {
			$asked[] = $id;
			return null;
		});
		$this->assertSame('64 NCU Memory', $items->findById(95_520)?->name, 'the lowid of the 64 NCU, not the highid of the 32 - 63 NCU');
		$this->assertSame([], $asked);
		$this->assertNull($items->findById(4_711));
		$this->assertSame([4_711], $asked);
	}

	#[Test]
	public function aFamilyHasAllMembersOfTheItemsGroupsInTheOrderOfTheirQls(): void {
		$names = array_map(static fn (AODBEntry $item): string => $item->name, self::snapshot()->family(95_520));
		$this->assertSame(['16 - 31 NCU Memory', '32 - 63 NCU Memory', '64 NCU Memory'], $names);
	}

	#[Test]
	public function anItemInNoGroupHasNoFamily(): void {
		$this->assertSame([], self::snapshot()->family(150_922));
	}

	/** @param ?\Closure(int):?AODBEntry $findById */
	private static function snapshot(?\Closure $findById=null): ItemSnapshot {
		return new ItemSnapshot(
			[
				self::item(95_520, 95_520, '64 NCU Memory', 200, 200),
				self::item(36_780, 36_781, '16 - 31 NCU Memory', 50, 119),
				self::item(36_781, 95_520, '32 - 63 NCU Memory', 120, 199),
				self::item(150_922, 150_922, 'Screwdriver', 1, 200),
			],
			[95_520 => [87], 36_780 => [87], 36_781 => [87]],
			[87 => [36_781, 95_520, 36_780]],
			$findById ?? static fn (int $id): ?AODBEntry => null,
		);
	}

	private static function item(int $lowId, int $highId, string $name, int $lowQl, int $highQl): AODBEntry {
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
