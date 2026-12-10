<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use function Safe\{json_decode, json_encode};
use InvalidArgumentException;

use stdClass;

/**
 * The layout of the recipe files: compact, so editing needs little scrolling
 *
 * - One key per line: the document, the `items` map, every step and way, and
 *   every object that holds a list of objects.
 * - A list of objects has one element per line; any other list is one line.
 * - Every other object is one line: `{ "item": "robot", "consumed": true }`.
 * - Indented with tabs, no escaped slashes or Unicode, a newline at the end.
 */
final class CompactJson {
	private const FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR;

	/** The lists whose objects have one key per line */
	private const MULTI_LINE_ELEMENTS = ['steps', 'ways'];

	/** Lay out a JSON document; throws \JsonException if it is no valid JSON */
	public static function format(string $json): string {
		return self::encode(json_decode($json, false, 512, \JSON_THROW_ON_ERROR));
	}

	/** Encode decoded JSON (objects as stdClass) in the layout */
	public static function encode(mixed $data): string {
		return self::value($data, '', true) . "\n";
	}

	/** @param bool $multiLine Whether an object gets one key per line */
	private static function value(mixed $value, string $indent, bool $multiLine, null|int|string $key=null): string {
		if (is_array($value)) {
			return self::list($value, $indent, in_array($key, self::MULTI_LINE_ELEMENTS, true));
		}
		if ($value instanceof stdClass) {
			return ($multiLine || self::holdsObjectList($value))
				? self::multiLineObject($value, $indent)
				: self::inlineObject($value);
		}
		if (is_object($value)) {
			throw new InvalidArgumentException('Only decoded JSON can be laid out');
		}
		return self::scalar($value);
	}

	/**
	 * @param array<mixed> $list
	 * @param bool         $multiLine Whether its objects get one key per line
	 */
	private static function list(array $list, string $indent, bool $multiLine): string {
		if (!count($list)) {
			return '[]';
		}
		if (!self::isObjectList($list)) {
			return '[' . implode(', ', array_map(static fn (mixed $element): string => self::value($element, $indent, false), $list)) . ']';
		}
		$inner = $indent . "\t";
		$lines = [];
		foreach ($list as $element) {
			$lines []= $inner . self::value($element, $inner, $multiLine);
		}
		return "[\n" . implode(",\n", $lines) . "\n{$indent}]";
	}

	private static function multiLineObject(stdClass $object, string $indent): string {
		$properties = get_object_vars($object);
		if (!count($properties)) {
			return '{}';
		}
		$inner = $indent . "\t";
		$lines = [];
		foreach ($properties as $key => $value) {
			$lines []= $inner . self::key($key) . self::value($value, $inner, $key === 'items', $key);
		}
		return "{\n" . implode(",\n", $lines) . "\n{$indent}}";
	}

	private static function inlineObject(stdClass $object): string {
		$properties = get_object_vars($object);
		if (!count($properties)) {
			return '{}';
		}
		$pairs = [];
		foreach ($properties as $key => $value) {
			$pairs []= self::key($key) . self::value($value, '', false);
		}
		return '{ ' . implode(', ', $pairs) . ' }';
	}

	/** @param array<mixed> $list */
	private static function isObjectList(array $list): bool {
		foreach ($list as $element) {
			if ($element instanceof stdClass) {
				return true;
			}
		}
		return false;
	}

	/** Whether an object holds a list of objects anywhere inside, which cannot be one line */
	private static function holdsObjectList(stdClass $object): bool {
		foreach (get_object_vars($object) as $value) {
			if (is_array($value) && self::isObjectList($value)) {
				return true;
			}
			if (($value instanceof stdClass) && self::holdsObjectList($value)) {
				return true;
			}
		}
		return false;
	}

	/** A key as JSON; a numeric key comes as an int from get_object_vars() */
	private static function key(int|string $key): string {
		return self::scalar((string)$key) . ': ';
	}

	/** A string, number, boolean or null as JSON */
	private static function scalar(mixed $value): string {
		return json_encode($value, self::FLAGS);
	}
}
