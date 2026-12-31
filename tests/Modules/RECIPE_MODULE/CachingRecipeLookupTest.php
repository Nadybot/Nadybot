<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\CachingRecipeLookup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CachingRecipeLookupTest extends TestCase {
	#[Test]
	public function anItemIsLookedUpOnce(): void {
		$inner = self::inner();
		$lookup = new CachingRecipeLookup($inner);
		$first = $lookup->item(1, 2);
		$this->assertSame($first, $lookup->item(1, 2));
		$this->assertSame(1, $inner->calls['item']);
	}

	#[Test]
	public function aMissingItemIsLookedUpOnce(): void {
		$inner = self::inner();
		$lookup = new CachingRecipeLookup($inner);
		$this->assertNull($lookup->item(9, 9));
		$this->assertNull($lookup->item(9, 9));
		$this->assertSame(1, $inner->calls['item']);
	}

	#[Test]
	public function itemsAreKeptApartByLowAndHighId(): void {
		$inner = self::inner();
		$lookup = new CachingRecipeLookup($inner);
		$this->assertNotNull($lookup->item(1, 2));
		$this->assertNull($lookup->item(1, 3));
		$this->assertSame(2, $inner->calls['item']);
	}

	#[Test]
	public function aFamilyIsLookedUpOnceAlsoWhenEmpty(): void {
		$inner = self::inner();
		$lookup = new CachingRecipeLookup($inner);
		$this->assertCount(1, $lookup->family(1));
		$this->assertCount(1, $lookup->family(1));
		$this->assertSame([], $lookup->family(9));
		$this->assertSame([], $lookup->family(9));
		$this->assertSame(2, $inner->calls['family']);
	}

	#[Test]
	public function aGroupNameIsLookedUpOnceAlsoWhenThereIsNone(): void {
		$inner = self::inner();
		$lookup = new CachingRecipeLookup($inner);
		$this->assertSame('Family', $lookup->groupName(1));
		$this->assertSame('Family', $lookup->groupName(1));
		$this->assertNull($lookup->groupName(9));
		$this->assertNull($lookup->groupName(9));
		$this->assertSame(2, $inner->calls['groupName']);
	}

	#[Test]
	public function sourcesAreLookedUpOnceAlsoWhenThereAreNone(): void {
		$inner = self::inner();
		$lookup = new CachingRecipeLookup($inner);
		$this->assertNull($lookup->sources(9));
		$this->assertNull($lookup->sources(9));
		$this->assertSame(1, $inner->calls['sources']);
	}

	#[Test]
	public function makersAreLookedUpOnceAlsoWhenThereAreNone(): void {
		$inner = self::inner();
		$lookup = new CachingRecipeLookup($inner);
		$this->assertSame([7, 8], $lookup->makers(1));
		$this->assertSame([7, 8], $lookup->makers(1));
		$this->assertSame([], $lookup->makers(9));
		$this->assertSame([], $lookup->makers(9));
		$this->assertSame(2, $inner->calls['makers']);
	}

	/** A lookup that knows item 1/2 in the family "Family", made by recipes 7 and 8, and counts the questions */
	private static function inner(): CountingRecipeLookup {
		return new CountingRecipeLookup(new AODBEntry(
			lowid: 1,
			highid: 2,
			lowql: 1,
			highql: 200,
			name: 'Thing',
			icon: 0,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Misc,
			froob_friendly: true,
			properties: 0,
		));
	}
}
