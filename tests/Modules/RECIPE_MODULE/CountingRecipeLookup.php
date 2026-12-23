<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Format\ItemSources;
use Nadybot\Modules\RECIPE_MODULE\RecipeLookup;

/** A lookup that knows one item 1/2 in the family "Family", made by recipes 7 and 8, and counts the questions */
final class CountingRecipeLookup implements RecipeLookup {
	/** @var array<string,int> */
	public array $calls = ['item' => 0, 'family' => 0, 'groupName' => 0, 'sources' => 0, 'makers' => 0];

	public function __construct(
		private AODBEntry $entry,
	) {
	}

	public function item(int $lowId, int $highId): ?AODBEntry {
		$this->calls['item']++;
		return ($lowId === 1 && $highId === 2) ? clone $this->entry : null;
	}

	/** @return list<AODBEntry> */
	public function family(int $lowId): array {
		$this->calls['family']++;
		return ($lowId === 1) ? [$this->entry] : [];
	}

	public function groupName(int $lowId): ?string {
		$this->calls['groupName']++;
		return ($lowId === 1) ? 'Family' : null;
	}

	public function sources(int $lowId): ?ItemSources {
		$this->calls['sources']++;
		return null;
	}

	/** @return list<int> */
	public function makers(int $lowId): array {
		$this->calls['makers']++;
		return ($lowId === 1) ? [7, 8] : [];
	}
}
