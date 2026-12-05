<?php declare(strict_types=1);

namespace Nadybot\Core\Testing;

/** The format in which the replies of a test collection are rendered for the expectations */
enum TestFormat: string {
	/** BBML: the game-shaped markup with named style tags, like tests always used */
	case Bbml = 'bbml';

	/** AoXML: the lossless tree form, like the modules build it */
	case Aoxml = 'aoxml';
}
