<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Disc;

use InvalidArgumentException;
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, NpcRef, RecipeDefinition, WorldObjectRef};

/**
 * The recipe of building the Nano Crystal of one Instruction Disc
 *
 * Every nano is built the same way, so the recipe is a template recipe (the
 * one of recipe TEMPLATE) with the items of the disc and of the school of
 * its nano put in.
 */
final class DiscRecipe {
	/** The recipe every nano is built like */
	public const int TEMPLATE = 45;

	/** The aliases of the template that are replaced for each disc */
	public const array ALIASES = ['disc', 'library', 'algorithm', 'programmed-emitter', 'pattern', 'prepared-crystal', 'nano-crystal'];

	/**
	 * @param non-empty-array<string,ItemRef> $items The items of the disc by alias of the template: disc,
	 *                                               library, algorithm, programmed-emitter, pattern, prepared-crystal
	 *                                               and nano-crystal
	 * @param ?string                         $notes AoXML, replacing the notes of the template
	 *
	 * @throws InvalidArgumentException if the template does not have one of the aliases, or an item is missing
	 */
	public static function of(RecipeDefinition $template, string $name, array $items, ?string $notes=null): RecipeDefinition {
		foreach (self::ALIASES as $alias) {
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
