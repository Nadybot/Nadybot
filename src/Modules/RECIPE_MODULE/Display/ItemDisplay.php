<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Display;

/** How an item is shown (`recipe-steps`, `recipe-ingredients`) */
enum ItemDisplay: string {
	/** The name as a link */
	case TextOnly = 'text-only';

	/** The icon left of the name */
	case IconLeft = 'icon-left';

	/** The icon above the name */
	case IconAbove = 'icon-above';

	/** The icon instead of the name */
	case IconOnly = 'icon-only';
}
