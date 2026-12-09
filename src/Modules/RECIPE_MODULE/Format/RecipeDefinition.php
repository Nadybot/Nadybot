<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Nadybot\Modules\RECIPE_MODULE\RecipeItemRole;

/** A recipe in the presentation-neutral format, see docs/RecipeFormat.md */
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
}
