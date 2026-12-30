<?php declare(strict_types=1);

namespace Nadybot\Core;

use AO\Markup\InlineContent;
use Nadybot\Core\ParamClass\Base;
use Nadybot\Core\Types\EnumParameterInterface;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;

/**
 * Turns the matched parts of a command into the arguments of its handler
 *
 * The matched parts are still escaped like the game client sends them. What
 * becomes of them depends only on the type of the parameter:
 *  - `string` is readable text, an item in it becomes its name
 *  - `InlineContent` is text with items, everything else in it is text
 *  - `int`, `float` and `bool` are converted
 *  - classes and enums get the text as it came in and read it themselves
 */
final class CommandArguments {
	/**
	 * Check if a command handler can have a parameter of this type
	 *
	 * @phpstan-assert-if-true ReflectionNamedType $type
	 *
	 * @psalm-assert-if-true ReflectionNamedType $type
	 */
	public static function isValidType(?ReflectionType $type): bool {
		if (!($type instanceof ReflectionNamedType)) {
			return false;
		}
		return $type->isBuiltin()
			|| $type->getName() === InlineContent::class
			|| is_subclass_of($type->getName(), Base::class)
			|| is_subclass_of($type->getName(), EnumParameterInterface::class);
	}

	/**
	 * Build the arguments for all parameters after the `CmdContext`
	 *
	 * @param array<array-key,mixed> $matches What `CommandManager::checkMatches()` found
	 *
	 * @return list<mixed>
	 */
	public static function build(ReflectionMethod $method, array $matches): array {
		$args = [];
		foreach (array_slice($method->getParameters(), 1) as $param) {
			$match = $matches[$param->getName()] ?? null;
			if (!$param->hasType() || $match === null || ($match === '' && $param->allowsNull())) {
				if (!$param->isVariadic()) {
					$args []= null;
				}
				continue;
			}
			$type = $param->getType();
			if (!self::isValidType($type)) {
				$args []= null;
				continue;
			}

			/** @var list<string> */
			$values = (array)$match;
			if (!$param->isVariadic()) {
				$values = array_slice($values, 0, 1);
			}
			foreach ($values as $value) {
				$args []= self::convert($type->getName(), $value);
			}
		}
		return $args;
	}

	private static function convert(string $type, string $value): mixed {
		if (is_subclass_of($type, Base::class)) {
			/** @psalm-suppress UnsafeInstantiation */
			return new $type($value);
		}
		if (is_subclass_of($type, EnumParameterInterface::class)) {
			return $type::fromParam($value);
		}
		return match ($type) {
			'int' => (int)$value,
			'float' => (float)$value,
			'bool' => in_array(strtolower($value), ['yes', 'true', '1', 'on', 'enable', 'enabled'], true),
			'string' => CommandText::toPlain($value),
			InlineContent::class => CommandText::toContent($value),
			default => $value,
		};
	}
}
