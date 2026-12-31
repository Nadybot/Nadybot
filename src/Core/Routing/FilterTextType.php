<?php declare(strict_types=1);

namespace Nadybot\Core\Routing;

/** What the text of a route filter is */
enum FilterTextType {
	/** Text to find in a message */
	case Text;

	/** A regular expression to match against a message */
	case Regexp;

	/** Text that becomes part of a message */
	case Snippet;

	/** Like Snippet, with references to the groups of a regular expression */
	case RegexpReplacement;
}
