<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Disc;

use InvalidArgumentException;
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, NpcRef, RecipeDefinition, WorldObjectRef};

/**
 * The recipe of building the Nano Crystal of one Instruction Disc
 *
 * Nanos are built in one of two ways, so the recipe is a template recipe with
 * the items of the disc put in: most like recipe TEMPLATE, with the items of the
 * school of their nano; a few, whose disc asks for a Prepared Program Crystal of
 * no school, like recipe ALTERNATIVE_TEMPLATE.
 */
final class DiscRecipe {
	/** The recipe most nanos are built like */
	public const int TEMPLATE = 45;

	/** The aliases of TEMPLATE that are replaced for each disc */
	public const array ALIASES = ['disc', 'library', 'algorithm', 'programmed-emitter', 'pattern', 'prepared-crystal', 'nano-crystal'];

	/** The recipe of the alternative process, without library and pattern */
	public const int ALTERNATIVE_TEMPLATE = 1_702;

	/** The aliases of ALTERNATIVE_TEMPLATE that are replaced for each disc */
	public const array ALTERNATIVE_ALIASES = ['disc', 'prepared-crystal', 'nano-crystal'];

	/**
	 * @param non-empty-array<string,ItemRef> $items   The items of the disc by alias of the template
	 * @param ?string                         $notes   AoXML, replacing the notes of the template
	 * @param list<string>                    $aliases The aliases of the template that $items must replace:
	 *                                                 ALIASES or ALTERNATIVE_ALIASES
	 *
	 * @throws InvalidArgumentException if the template does not have one of the aliases, or an item is missing
	 */
	public static function of(RecipeDefinition $template, string $name, array $items, ?string $notes=null, array $aliases=self::ALIASES): RecipeDefinition {
		foreach ($aliases as $alias) {
			if (!isset($template->items[$alias])) {
				throw new InvalidArgumentException("The template recipe has no item '{$alias}'");
			}
			if (!isset($items[$alias])) {
				throw new InvalidArgumentException("The item '{$alias}' of the disc is missing");
			}
		}

		/** @var non-empty-array<string,ItemRef|NpcRef|WorldObjectRef> */
		$merged = $items + $template->items;
		return new RecipeDefinition(
			name: $name,
			items: $merged,
			steps: $template->steps,
			author: $template->author,
			notes: $notes,
		);
	}
}
