<?php declare(strict_types=1);

namespace Nadybot\Core\Routing;

use Nadybot\Core\DBSchema\{RouteModifier, RouteModifierArgument};
use Nadybot\Core\{MessageRoute, Safe};

/**
 * Finds route filters that were written for BBML and do not work as intended with AoXml
 *
 * Filters see messages as AoXml. The stored ones were converted (see FilterConverter),
 * but not all of them could be, and new ones may still be written the old way.
 */
final class BbmlFilters {
	/** Warning to show for routes with such filters, as plain text */
	public const string WARNING = 'This route uses filters with old formatting tags. '.
		'Filters see messages as AoXml now: <highlight>text<end> is <strong>text</strong>, '.
		'and every other tag is closed with its name as well, like <clan>text</clan>. '.
		'Use the modifier debug() to see what a message looks like.';

	/** The arguments of each modifier that are matched against or added to the message */
	private const array TEXT_ARGUMENTS = [
		'if-matches' => ['text'],
		'if-has-prefix' => ['prefix'],
		'change-message' => ['search', 'replace', 'add-prefix'],
	];

	/**
	 * Tags, or ways to write them, and entities that do not exist in AoXml
	 *
	 * The tags may be escaped with backslashes, as they are in regular expressions
	 */
	private const string BBML_PATTERN = '/\\\\?<\\\\?\/?(?:'.
		'(?:highlight|end|header2|font|a|tab|div|center|p)\b|'.
		'(?:myname|myguild|symbol)\\\\?>|img\s+src=.?(?:tdb|rdb):\/\/'.
		')|&(?:quot|#\d+|#x[0-9a-f]+);/i';

	/**
	 * Get the arguments of a modifier that are written for BBML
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
			if (Safe::pregMatches(self::BBML_PATTERN, $argument->value)
				|| ($argument->name === 'add-prefix' && !self::isBalanced($argument->value))
			) {
				$result []= $argument;
			}
		}
		return $result;
	}

	/**
	 * Get all modifiers that are written for BBML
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

	/** Check if a route has any filters that are written for BBML */
	public static function affects(MessageRoute $route): bool {
		return count(self::filter($route->getRouteModifiers())) > 0;
	}

	/** Check if every opened tag is closed again */
	private static function isBalanced(string $text): bool {
		$tags = Safe::pregMatchOrderedAll('/<(\/?)([a-z][a-z0-9-]*)[^>]*?(\/?)>/i', $text);
		$open = [];
		foreach ($tags as $tag) {
			if ($tag[3] === '/' || $tag[2] === 'br') {
				continue;
			}
			if ($tag[1] === '') {
				$open []= $tag[2];
			} elseif (array_pop($open) !== $tag[2]) {
				return false;
			}
		}
		return count($open) === 0;
	}
}
