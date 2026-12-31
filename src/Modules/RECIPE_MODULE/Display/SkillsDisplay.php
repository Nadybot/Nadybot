<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Display;

/** How the skills of a way are shown (`recipe-skills`) */
enum SkillsDisplay: string {
	/** Full names, several skills as a list with the rules as notes */
	case Detailed = 'detailed';

	/** Abbreviations on one line, separated with " | " */
	case OneLine = 'one-line';
}
