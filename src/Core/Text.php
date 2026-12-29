<?php declare(strict_types=1);

namespace Nadybot\Core;

use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	Modules\COLORS\ColorsController,
};

/** Helper functions to deal with text */
#[NCA\Instance]
class Text {
	#[NCA\Inject]
	private ColorsController $colors;

	/**
	 * Get an associative array of all supported color tags and their HTML font tag
	 * e.g. `['<header>' => '<font color=#123456>']`
	 *
	 * @return array<string,string>
	 */
	public function getColors(): array {
		return [
			'<header>' => str_replace("'", '', $this->colors->defaultHeaderColor),
			'<header2>' => str_replace("'", '', $this->colors->defaultHeader2Color),
			'<highlight>' => str_replace("'", '', $this->colors->defaultHighlightColor),
			'<on>' => str_replace("'", '', $this->colors->defaultEnabledColor),
			'<off>' => str_replace("'", '', $this->colors->defaultDisabledColor),
			'<black>' => '<font color=#000000>',
			'<white>' => '<font color=#FFFFFF>',
			'<yellow>' => '<font color=#FFFF00>',
			'<blue>' => '<font color=#8CB5FF>',
			'<green>' => '<font color=#00DE42>',
			'<red>' => '<font color=#FF0000>',
			'<orange>' => '<font color=#FCA712>',
			'<grey>' => '<font color=#C3C3C3>',
			'<cyan>' => '<font color=#00FFFF>',
			'<violet>' => '<font color=#8F00FF>',

			'<neutral>' => $this->colors->defaultNeutColor,
			'<omni>' => $this->colors->defaultOmniColor,
			'<clan>' => $this->colors->defaultClanColor,
			'<unknown>' => $this->colors->defaultUnknownColor,
		];
	}

	/**
	 * Convert a list of string into a "1, 2, 3, 4 and 5" enumeration
	 *
	 * @param string $words The words to enumerate
	 *
	 * @return string The enumerated string
	 *
	 * @throws InvalidArgumentException if called without arguments
	 */
	public static function enumerate(string ...$words): string {
		if (!count($words)) {
			throw new InvalidArgumentException(__CLASS__ . '::' . __FUNCTION__ . '() called without arguments');
		}
		$last = array_pop($words);
		if (count($words) === 0) {
			return $last;
		}
		$commas = implode(', ', $words);
		return implode(' and ', [$commas, $last]);
	}

	/**
	 * Convert a list of string into a "1, 2, 3, 4 or 5" enumeration
	 *
	 * @param string $words The words to enumerate
	 *
	 * @return string The enumerated string
	 *
	 * @throws InvalidArgumentException if called without arguments
	 */
	public static function enumerateOr(string ...$words): string {
		if (!count($words)) {
			throw new InvalidArgumentException(__CLASS__ . '::' . __FUNCTION__ . '() called without arguments');
		}
		$last = array_pop($words);
		if (count($words) === 0) {
			return $last;
		}
		$commas = implode(', ', $words);
		return implode(' or ', [$commas, $last]);
	}

	/**
	 * Run an sprintf format on an array of strings
	 *
	 * @param string $format  The sprintf-style format
	 * @param string $strings The words to change
	 *
	 * @return list<string> The formatted array
	 */
	public static function arraySprintf(string $format, string ...$strings): array {
		return array_map(
			static function (string $text) use ($format): string {
				return sprintf($format, $text);
			},
			array_values($strings)
		);
	}

	/** Return the pluralized version of $word if $amount is not 1 */
	public static function pluralize(string $word, int $amount): string {
		if ($amount === 1) {
			return $word;
		}
		$exceptions = [
			'tomato' => 'tomatoes',
			'potato' => 'potatoes',
			'veto' => 'vetoes',
			'echo' => 'echoes',
			'hero' => 'heroes',
			'cargo' => 'cargoes',
			'man' => 'men',
			'woman' => 'women',
			'person' => 'people',
			'child' => 'children',
			'mouse' => 'mice',
			'tooth' => 'teeth',
			'goose' => 'geese',
			'foot' => 'feet',
			'ox' => 'oxen',
			'die' => 'dice',
			'phenomenon' => 'phenomena',
			'criterion' => 'criteria',
			'thief' => 'thieves',
			'wife' => 'wives',
			'knife' => 'knives',
			'shelf' => 'shelves',
			'leaf' => 'leaves',
			'sheep' => 'sheep',
			'deer' => 'deer',
			'fish' => 'fish',
			'species' => 'species',
		];
		if (isset($exceptions[strtolower($word)])) {
			$plural = $exceptions[strtolower($word)];
			return substr($word, 0, 1) . substr($plural, 1);
		}
		$plural = 's';
		if (Safe::pregMatches('/[^aeiou]y$/', $word)) {
			$word = substr($word, 0, strlen($word) -1);
			$plural = 'ies';
		} elseif (Safe::pregMatches('/[ei]x$/', $word)) {
			$word = substr($word, 0, strlen($word) -2);
			$plural = 'ices';
		} elseif (str_ends_with($word, 'is')) {
			$word = substr($word, 0, strlen($word) -1);
			$plural = 'es';
		} elseif (str_ends_with($word, 'us')) {
			$word = substr($word, 0, strlen($word) -2);
			$plural = 'i';
		} elseif (str_ends_with($word, 'fe')) {
			$word = substr($word, 0, strlen($word) -1);
			$plural = 'ves';
		} elseif (Safe::pregMatches('/([cs]h|[sxz])$/', $word)) {
			$plural = 'es';
		}
		return $word . $plural;
	}

	/**
	 * Render {token}, {?token:} and {!token} placeholder-based text
	 *
	 * @param string                        $text   The text containing placeholders
	 * @param array<string,null|string|int> $tokens All possibly usable tokens
	 *
	 * @return string The rendered text
	 */
	public static function renderPlaceholders(string $text, array $tokens): string {
		// First, we try to replace {?token:<whatever>} and
		// {!token:<whatever>} with either an empty string or <whatever>
		// If the token isn't found, don't touch the text
		do {
			$lastText = $text;
			$text = Safe::pregReplaceCallback(
				'/\{(?<tag>[a-zA-Z-]+|[!?][a-zA-Z-]+:((?:[^{}]|(?R)))+)\}/',
				/** @param string[] $matches */
				static function (array $matches) use ($tokens): string {
					$action = substr($matches['tag'], 0, 1);
					if ($action !== '?' && $action !== '!') {
						return (string)($tokens[$matches[1]] ?? '');
					}
					$parts = explode(':', substr($matches['tag'], 1), 2);
					if (count($parts) !== 2) {
						return $matches[0];
					}
					if (isset($tokens[$parts[0]]) === ($action === '?')) {
						return $parts[1];
					}
					return '';
				},
				$text
			);
		} while (str_contains($text, '{') && $lastText !== $text);

		return $text;
	}

	/** Convert a camel case name to snake case */
	public static function toSnakeCase(string $name): string {
		return strtolower(
			Safe::pregReplace(
				'/([A-Z][a-z])/',
				'_$1',
				Safe::pregReplace(
					'/([A-Z]{2,})(?=[A-Z][a-z]|$)/',
					'_$1',
					Safe::pregReplace(
						"/(\d+)$/",
						'_$1',
						$name
					)
				)
			)
		);
	}

	/** Extract the human-readable text from a doc block comment */
	public static function cleanDocComment(string $comment): string {
		$cleanComment = trim(Safe::pregReplace("|^/\*\*(.*)\*/|s", '$1', $comment));
		$cleanComment = Safe::pregReplace("/^[ \t]*\*[ \t]*/m", '', $cleanComment);
		$cleanComment = trim(Safe::pregReplace('/^@.*/m', '', $cleanComment));
		return $cleanComment;
	}

	/** Ann "a" or "an" to a given word */
	public static function addArticle(string $word): string {
		return in_array(substr($word, 0, 1), ['a', 'e', 'i', 'o', 'u'], true)
			? "an {$word}"
			: "a {$word}";
	}
}
