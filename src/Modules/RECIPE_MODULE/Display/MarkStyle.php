<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Display;

/** How an ingredient is marked (`recipe-consumed-style`, `recipe-not-consumed-style`) */
enum MarkStyle: string {
	/** No mark */
	case None = 'none';

	/** " (used up)" or " (not used up)" after the item */
	case SuffixText = 'suffix-text';

	/** The item in parentheses */
	case Parentheses = 'parentheses';

	/** A green ✓ or red ✗ before the item */
	case PrefixSymbol = 'prefix-symbol';

	/** A green ✓ or red ✗ after the item */
	case SuffixSymbol = 'suffix-symbol';
}
