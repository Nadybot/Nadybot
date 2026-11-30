<?php declare(strict_types=1);

namespace Nadybot\Core\Routing;

use Nadybot\Core\DBSchema\{RouteModifier, RouteModifierArgument};
use Nadybot\Core\{MessageRoute, Safe};

/**
 * Find route modifiers that depend on the formatting tags of a message
 *
 * Filters still see messages as BBML strings, so search patterns, replacements
 * and prefixes can refer to tags like <highlight> or entities like &lt;.
 * Once routing works on AoXml, filters will only see the plain text, and these
 * modifiers stop working as intended. This class finds them, so we can warn.
 */
final class MarkupDependentModifiers {
	/** Warning to show for routes with such modifiers, as BBML */
	public const string WARNING = 'This route uses modifiers that refer to formatting tags '.
		'(like &lt;highlight&gt;) or HTML entities (like &amp;lt;). '.
		'Message routing will soon work on AoXml, and filters will only see the plain '.
		'text of a message. These modifiers will then stop working as intended.';

	/** The arguments of each modifier that are matched against or added to the message */
	private const array TEXT_ARGUMENTS = [
		'if-matches' => ['text'],
		'if-has-prefix' => ['prefix'],
		'change-message' => ['search', 'replace', 'add-prefix'],
	];

	/**
	 * Formatting tags of BBML and AOML, or HTML entities
	 *
	 * The tags may be escaped with backslashes, as they are in regular expressions
	 */
	private const string MARKUP_PATTERN = '/\\\\?<\\\\?\\/?(?:'.
		'highlight|end|header2?|font|a|img|i|u|tab|center|div|br|pagebreak|'.
		'black|white|yellow|blue|green|red|orange|grey|cyan|violet|'.
		'neutral|omni|clan|unknown|on|off|myname|myguild|symbol|strong'.
		')\\b|&(?:lt|gt|amp|quot|#\\d+|#x[0-9a-f]+);/i';

	/**
	 * Get the arguments of a modifier that refer to formatting tags
	 *
	 * @return list<RouteModifierArgument>
	 */
	public static function argumentsOf(RouteModifier $modifier): array {
		$textArguments = self::TEXT_ARGUMENTS[strtolower($modifier->modifier)] ?? [];
		$result = [];
		foreach ($modifier->arguments as $argument) {
			if (!in_array($argument->name, $textArguments, true)) {
				continue;
			}
			if (Safe::pregMatches(self::MARKUP_PATTERN, $argument->value)) {
				$result []= $argument;
			}
		}
		return $result;
	}

	/**
	 * Get all modifiers that refer to formatting tags
	 *
	 * @param list<RouteModifier> $modifiers
	 *
	 * @return list<RouteModifier>
	 */
	public static function filter(array $modifiers): array {
		return array_values(array_filter(
			$modifiers,
			static fn (RouteModifier $modifier): bool => count(self::argumentsOf($modifier)) > 0
		));
	}

	/** Check if a route has any modifiers that refer to formatting tags */
	public static function affects(MessageRoute $route): bool {
		return count(self::filter($route->getRouteModifiers())) > 0;
	}
}
