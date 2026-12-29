<?php declare(strict_types=1);

namespace Nadybot\Core\Routing;

use function Safe\preg_match_all;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Import\BbmlImporter;
use Nadybot\Core\Safe;

/**
 * Converts the texts of route filters from BBML to AoXml
 *
 * The texts are no complete markup, but parts of a message or regular expressions, so
 * the tags are replaced one by one. The difficult one is `<end>`, because AoXml needs
 * the name of the tag that ends: that is the last one opened in the same text. Where
 * this is unknown, or AoXml is built in another way (tabs, headers, links in regular
 * expressions), there is no result, and someone has to look at the filter.
 */
final class FilterConverter {
	/** Tags of BBML with the same meaning in AoXml, and their names there */
	private const array TAGS = [
		'highlight' => 'strong',
		'on' => 'on',
		'off' => 'off',
		'neutral' => 'neutral',
		'omni' => 'omni',
		'clan' => 'clan',
		'unknown' => 'unknown',
		'white' => 'white',
		'yellow' => 'yellow',
		'blue' => 'blue',
		'green' => 'green',
		'red' => 'red',
		'orange' => 'orange',
		'grey' => 'grey',
		'cyan' => 'cyan',
		'violet' => 'violet',
		'i' => 'i',
		'u' => 'u',
	];

	/** The closing tag for a tag whose name is not known, in regular expressions */
	private const string ANY = '\w+';

	/**
	 * Convert the text arguments of a modifier
	 *
	 * @param string                     $modifier  The name of the modifier
	 * @param list<array{string,string}> $arguments The name and value of each argument
	 *
	 * @return ?list<array{string,string}> The arguments with converted values,
	 *                                     or null if at least one cannot be converted
	 */
	public static function convertArguments(string $modifier, array $arguments): ?array {
		$isRegexp = in_array(['regexp', 'true'], $arguments, true);
		$unclosed = [];
		foreach ($arguments as [$name, &$value]) {
			$kind = match (strtolower($modifier) . ".{$name}") {
				'if-matches.text', 'change-message.search' => $isRegexp ? FilterTextType::Regexp : FilterTextType::Text,
				'if-has-prefix.prefix' => FilterTextType::Text,
				'change-message.replace' => $isRegexp ? FilterTextType::RegexpReplacement : FilterTextType::Snippet,
				'change-message.add-prefix' => FilterTextType::Snippet,
				default => null,
			};
			if (!isset($kind)) {
				continue;
			}
			$converted = self::convert($value, $kind);
			if (!isset($converted)) {
				return null;
			}
			[$value, $unclosed[$name]] = $converted;
		}
		unset($value);
		// A replacement must leave the same tags open as the text it replaces
		if (($unclosed['search'] ?? []) !== ($unclosed['replace'] ?? [])) {
			return null;
		}
		return count($unclosed['add-prefix'] ?? []) ? null : $arguments;
	}

	/**
	 * Convert a single text
	 *
	 * @return ?array{string,list<string>} The text, and the names of the tags it leaves
	 *                                     open, or null if it cannot be converted
	 */
	public static function convert(string $text, FilterTextType $type): ?array {
		$isRegexp = $type === FilterTextType::Regexp;
		$isSnippet = $type === FilterTextType::Snippet || $type === FilterTextType::RegexpReplacement;
		preg_match_all(self::pattern($type), $text, $tokens, \PREG_SET_ORDER|\PREG_OFFSET_CAPTURE|\PREG_UNMATCHED_AS_NULL);
		$result = '';
		$position = 0;

		/** @var list<string> */
		$open = [];
		$lastWasOpening = false;

		/** @var list<non-empty-array<array-key,array{?string,int}>> $tokens */
		foreach ($tokens as $token) {
			[$raw, $offset] = $token[0] ?? ['', 0];
			$raw ??= '';
			$between = substr($text, $position, $offset - $position);
			$result .= $between;
			$position = $offset + strlen($raw);
			$get = static fn (string $name): ?string => $token[$name][0] ?? null;

			$opened = null;
			$written = null;
			if (($name = $get('tag')) !== null) {
				$opened = self::TAGS[strtolower($name)];
				$written = "<{$opened}>";
			} elseif (($names = $get('tags')) !== null) {
				$names = array_map(
					static fn (string $name): string => self::TAGS[strtolower($name)],
					explode('|', $names)
				);
				$opened = '(?:' . implode('|', $names) . ')';
				$written = '<(' . ($get('noncapturing') ?? '') . implode('|', $names) . ')>';
			} elseif (($color = $get('color')) !== null) {
				$opened = 'color';
				$written = '<color value="' . strtoupper($color) . '">';
			} elseif ($get('anycolor') !== null) {
				$opened = 'color';
				$written = '<color [^>]*>';
			} elseif ($get('any') !== null) {
				$opened = self::ANY;
				$written = $raw;
			} elseif (($reference = $get('reference')) !== null) {
				$opened = $reference;
				$written = $raw;
			}
			if (isset($opened, $written)) {
				if ($isRegexp && $lastWasOpening && Safe::pregMatches('/^\)*\|\(*(?:\?:)?$/', $between)) {
					// (<clan>|<omni>): only one of them is open
					$opened = '(?:' . trim(array_pop($open) ?? '', '(?:)') . '|' . trim($opened, '(?:)') . ')';
				} elseif ($isRegexp && count($open) && str_contains(Safe::pregReplace('/\([^()]*\)/', '', $between), '|')) {
					// The alternatives open different tags, <end> could close any of them
					return null;
				}
				$open []= $opened;
				$result .= $written;
				$lastWasOpening = true;
				continue;
			}
			$lastWasOpening = false;
			$close = $get('close');
			if ($close !== null) {
				$closed = array_pop($open);
				if (!isset($closed)) {
					$closed = match (true) {
						str_ends_with(strtolower($close), 'font') => 'color',
						strtolower($close) !== 'end' => strtolower(ltrim($close, '\\/')),
						$isRegexp => self::ANY,
						default => null,
					};
					if (!isset($closed) || $isSnippet) {
						return null;
					}
				}
				$result .= "</{$closed}>";
				continue;
			}
			$converted = match (true) {
				$get('link') !== null => self::convertLink($raw),
				$get('break') !== null => $isRegexp ? '\n' : "\n",
				($placeholder = $get('placeholder')) !== null => '<' . strtolower($placeholder) . '/>',
				$get('quote') !== null => '"',
				$get('apostrophe') !== null => "'",
				$get('ampersand') !== null => $isRegexp ? '(?:&amp;)' : '&amp;',
				$get('less') !== null => '&lt;',
				default => null,
			};
			if (!isset($converted)) {
				return null;
			}
			$result .= $converted;
		}
		return [$result . substr($text, $position), $open];
	}

	/** Everything that is different in AoXml; what is not in a named group has no equivalent */
	private static function pattern(FilterTextType $type): string {
		$isRegexp = $type === FilterTextType::Regexp;
		$names = implode('|', array_keys(self::TAGS));
		// In regular expressions, < and > may be escaped, and (?<name> is no tag
		$lt = $isRegexp ? '(?<!\(\?)(?<!\(\?P)\\\\?<' : '<';
		$gt = $isRegexp ? '\\\\?>' : '>';
		$slash = $isRegexp ? '\\\\?\/' : '\/';
		$quote = $isRegexp ? '(?:\[[\'"]+\]\??|[\'"]\??)?' : '[\'"]?';
		$parts = [
			"{$lt}(?<tag>{$names}){$gt}",
			"{$lt}(?<close>end|{$slash}(?:i|u|font)){$gt}",
			"{$lt}font\s+color\s*=\s*{$quote}(?<color>#[0-9a-f]{6}){$quote}{$gt}",
			"{$lt}(?<break>br\s*\/?){$gt}",
			"{$lt}(?<placeholder>myname|myguild|symbol){$gt}",
			'(?<quote>&quot;)',
			'(?<apostrophe>&#0?39;)',
			'(?<ampersand>&(?!(?:[a-z]+|#\d+|#x[0-9a-f]+);))',
		];
		if ($isRegexp) {
			array_push(
				$parts,
				"{$lt}\((?<noncapturing>\?:)?(?<tags>(?:{$names})(?:\|(?:{$names}))*)\){$gt}",
				"{$lt}(?<anycolor>font(?:\[\^>\]|\.)[*+]\??){$gt}",
				"{$lt}(?<any>(?:\.|\\\\w|\[[^\]]+\])[*+]\??){$gt}",
			);
		} else {
			// Before anything that could match in it
			array_unshift($parts, '(?<link><a\s[^>]*>.*?<\/a>)');
		}
		if ($type === FilterTextType::RegexpReplacement) {
			$parts []= '<(?<reference>\$\d|\\\\\d|\$\{\d\})>';
		}
		$parts []= "{$lt}(?:{$slash})?(?:header2?|tab|center|div|img|p|pagebreak|a|font|black)\b";
		if (!$isRegexp && $type !== FilterTextType::Text) {
			$parts []= '(?<less><)';
		}
		return '~' . implode('|', $parts) . '~is';
	}

	/** A complete link as AoXml, or null if it opens a popup */
	private static function convertLink(string $bbml): ?string {
		$document = (new BbmlImporter())->import($bbml);
		if (count($document->windows)) {
			return null;
		}
		$aoxml = trim((new AoXmlSerializer())->export(
			$document,
			new RenderContext(new ArrayPlaceholderProvider([]))
		));
		return Safe::pregMatches('/<a\s|&lt;a\s/', $aoxml) ? null : $aoxml;
	}
}
