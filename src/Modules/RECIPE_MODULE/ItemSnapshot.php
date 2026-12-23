<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Closure;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;

/**
 * Items and their families, looked up in the item database all at once
 *
 * Loading recipes checks the same items over and over: this answers the
 * lookups of RecipeItemChecker from memory, like ItemsController and
 * DbRecipeLookup would from the database.
 */
final class ItemSnapshot {
	/** @var array<int,AODBEntry> by lowid */
	private array $items = [];

	/**
	 * @param iterable<AODBEntry>     $items    The items, and all members of their families
	 * @param array<int,list<int>>    $groups   The groups of each item, by its lowid
	 * @param array<int,list<int>>    $members  The lowids of the members of each group, by group ID
	 * @param Closure(int):?AODBEntry $findById Looks up an ID that is no lowid of $items, e.g. ItemsController::findById(...)
	 */
	public function __construct(
		iterable $items,
		private array $groups,
		private array $members,
		private Closure $findById,
	) {
		foreach ($items as $item) {
			$this->items[$item->lowid] = $item;
		}
	}

	/** The item with exactly this low and high ID, like ItemsController::findByPair() */
	public function findByPair(int $lowId, int $highId): ?AODBEntry {
		$item = $this->items[$lowId] ?? null;
		return ($item?->highid === $highId) ? $item : null;
	}

	/** The item with this low ID, or else with this high ID, like ItemsController::findById() */
	public function findById(int $id): ?AODBEntry {
		return $this->items[$id] ?? ($this->findById)($id);
	}

	/**
	 * All items of the families of an item, in the order of their lowest QL,
	 * like DbRecipeLookup::family(); empty if it is in no family
	 *
	 * @return list<AODBEntry>
	 */
	public function family(int $lowId): array {
		$family = [];
		foreach ($this->groups[$lowId] ?? [] as $group) {
			foreach ($this->members[$group] ?? [] as $member) {
				if (isset($this->items[$member])) {
					$family[$member] = $this->items[$member];
				}
			}
		}
		usort($family, static fn (AODBEntry $a, AODBEntry $b): int => $a->lowql <=> $b->lowql);
		return $family;
	}
}
