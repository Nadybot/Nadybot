<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

/** What an item is for a recipe */
enum RecipeItemRole: string {
	/** A base item one needs: used by a step, but no step's result */
	case Needed = 'needed';

	/** The result of a step that a later step uses */
	case Intermediate = 'intermediate';

	/** The result of a step that no later step uses: what the recipe makes */
	case Result = 'result';

	/** An item of a meta recipe: what its group is about */
	case Related = 'related';
}
