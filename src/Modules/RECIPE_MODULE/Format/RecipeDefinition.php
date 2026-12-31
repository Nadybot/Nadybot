<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Nadybot\Modules\RECIPE_MODULE\RecipeItemRole;

/** A recipe in the presentation-neutral format, see docs/RecipeFormat.md of Nadybot/Recipes */
final class RecipeDefinition {
	/**
	 * @param non-empty-array<string,ItemRef|WorldObjectRef|NpcRef> $items  The recipe's items by alias
	 * @param non-empty-list<Step>                                  $steps  The steps, in order
	 * @param ?string                                               $author null if unknown
	 * @param ?string                                               $notes  AoXML
	 * @param ?int                                                  $partOf The ID of the meta recipe this one belongs to
	 */
	public function __construct(
		public readonly string $name,
		public readonly array $items,
		public readonly array $steps,
		public readonly ?string $author=null,
		public readonly ?string $notes=null,
		public readonly ?int $partOf=null,
	) {
	}

	/**
	 * The aliases of all items that a step produces
	 *
	 * @return array<string,true>
	 */
	public function resultAliases(): array {
		$results = [];
		foreach ($this->steps as $step) {
			foreach ($step->resultItems() as $alias) {
				$results[$alias] = true;
			}
		}
		return $results;
	}

	/**
	 * What each item is for the recipe: needed, an intermediate or a result
	 *
	 * Objects and NPCs have no role: they are no items.
	 *
	 * @return array<string,RecipeItemRole> by alias
	 */
	public function itemRoles(): array {
		$usedLater = [];
		foreach ($this->steps as $step) {
			foreach ($step->ways as $way) {
				$usedLater[$way->source->item] = true;
				if (isset($way->target)) {
					$usedLater[$way->target->item] = true;
				}
			}
		}
		$results = $this->resultAliases();
		$roles = [];
		foreach ($this->items as $alias => $ref) {
			if (!($ref instanceof ItemRef)) {
				continue;
			}
			$roles[$alias] = match (true) {
				!isset($results[$alias]) => RecipeItemRole::Needed,
				isset($usedLater[$alias]) => RecipeItemRole::Intermediate,
				default => RecipeItemRole::Result,
			};
		}
		return $roles;
	}

	/**
	 * The items that limit the QL a recipe can be made in: its results, and for
	 * a text result with the QL of a used item, that item
	 *
	 * @return list<ItemRef>
	 */
	public function resultQlItems(): array {
		$refs = [];
		foreach ($this->itemRoles() as $alias => $role) {
			$ref = $this->items[$alias];
			if ($role === RecipeItemRole::Result && ($ref instanceof ItemRef)) {
				$refs[] = $ref;
			}
		}
		foreach ($this->steps as $step) {
			foreach ($step->results as $result) {
				if (isset($result->item) || !isset($result->ql)) {
					continue;
				}
				foreach ($step->ways as $way) {
					$ref = $this->items[$way->use($result->ql->sameAs)->item ?? ''] ?? null;
					if ($ref instanceof ItemRef) {
						$refs[] = $ref;
					}
				}
			}
		}
		return $refs;
	}

	/** The first item that keeps the recipe from being made in $ql, null if it can be made in it */
	public function resultNotIn(int $ql): ?ItemRef {
		foreach ($this->resultQlItems() as $ref) {
			if (!$ref->existsIn($ql)) {
				return $ref;
			}
		}
		return null;
	}

	/**
	 * The one QL the recipe can be made in: the QL of its final results if they
	 * all have the same single QL (a ql, or minQl equal to maxQl), otherwise null
	 */
	public function singleResultQl(): ?int {
		$qls = [];
		foreach ($this->resultQlItems() as $ref) {
			if ($ref->lowestQl() !== $ref->highestQl()) {
				return null;
			}
			$qls[$ref->lowestQl()] = true;
		}
		return (count($qls) === 1) ? array_key_first($qls) : null;
	}
}
