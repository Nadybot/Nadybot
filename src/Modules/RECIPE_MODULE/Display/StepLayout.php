<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Display;

/** How the ways of a step are laid out (`recipe-layout`) */
enum StepLayout: string {
	/** "source + target = result" on one line */
	case Horizontal = 'horizontal';

	/** One line per use and result, "+" and "=" on lines between them */
	case Vertical = 'vertical';
}
