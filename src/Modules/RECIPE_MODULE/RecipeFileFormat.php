<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

/** In which format a recipe is stored */
enum RecipeFileFormat: string {
	/** The old text format with Budabot markup */
	case Text = 'text';

	/** The presentation-neutral JSON format, see docs/RecipeFormat.md */
	case Json = 'json';

	/** A JSON meta recipe that only groups the recipes that are part of it */
	case Meta = 'meta';
}
