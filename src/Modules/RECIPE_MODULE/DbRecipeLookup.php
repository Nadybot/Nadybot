<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Core\DB;
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, ItemGroup, ItemGroupName, ItemsController};
use Nadybot\Modules\RECIPE_MODULE\Format\{InvalidRecipeException, ItemSources, RecipeParser};

/** What the recipe renderer looks up, from the bot's database */
final class DbRecipeLookup implements RecipeLookup {
	public function __construct(
		private DB $db,
		private ItemsController $itemsController,
	) {
	}

	public function item(int $lowId, int $highId): ?AODBEntry {
		return $this->itemsController->findByPair($lowId, $highId);
	}

	/** @return list<AODBEntry> */
	public function family(int $lowId): array {
		return $this->db->table(AODBEntry::getTable(), 'a')
			->join(ItemGroup::getTable(as: 'g'), 'g.item_id', 'a.lowid')
			->join(ItemGroup::getTable(as: 'm'), 'm.group_id', 'g.group_id')
			->where('m.item_id', $lowId)
			->orderBy('a.lowql')
			->select('a.*')
			->asObjArr(AODBEntry::class);
	}

	public function groupName(int $lowId): ?string {
		return $this->db->table(ItemGroupName::getTable(), 'n')
			->join(ItemGroup::getTable(as: 'g'), 'g.group_id', 'n.group_id')
			->where('g.item_id', $lowId)
			->select('n.*')
			->firstObj(ItemGroupName::class)
			?->iname;
	}

	public function sources(int $lowId): ?ItemSources {
		$row = $this->db->table(RecipeItemSources::getTable())
			->where('low_id', $lowId)
			->firstObj(RecipeItemSources::class);
		if ($row === null) {
			return null;
		}
		try {
			return (new RecipeParser())->parseItemSourcesEntry($row->sources);
		} catch (InvalidRecipeException) {
			return null;
		}
	}

	/** @return list<int> */
	public function makers(int $lowId): array {
		return $this->db->table(RecipeItemIndex::getTable())
			->where('item_id', $lowId)
			->where('role', RecipeItemRole::Result->value)
			->orderBy('recipe_id')
			->pluckInts('recipe_id')
			->toList();
	}
}
