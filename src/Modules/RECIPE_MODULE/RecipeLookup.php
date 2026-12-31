<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Format\ItemSources;

/** What the recipe renderer looks up about items: the item database, item sources and other recipes */
interface RecipeLookup {
	/** The item with this low and high ID, null if it is not in the item database */
	public function item(int $lowId, int $highId): ?AODBEntry;

	/**
	 * All items of the family of the item with this low ID, in the order of their
	 * QLs; empty if the item is in no family
	 *
	 * @return list<AODBEntry>
	 */
	public function family(int $lowId): array;

	/** The name of the family of the item with this low ID, null if it has none */
	public function groupName(int $lowId): ?string;

	/** Where to get the item with this low ID, null if the item sources do not say */
	public function sources(int $lowId): ?ItemSources;

	/**
	 * The IDs of the recipes that make the item with this low ID, in ascending order
	 *
	 * @return list<int>
	 */
	public function makers(int $lowId): array;
}
