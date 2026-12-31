<?php declare(strict_types=1);

namespace Nadybot\Core\Attributes\Hydrator;

use Attribute;
use EventSauce\ObjectHydrator\{ObjectMapper, PropertyCaster};

/** Read a switch as boolean: "on", "yes", "true" and 1 are true, everything else is false */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class ParseBool implements PropertyCaster {
	public function cast(mixed $value, ObjectMapper $hydrator): mixed {
		return $value === null ? null : self::parse($value);
	}

	public static function parse(mixed $value): bool {
		if (is_string($value)) {
			return in_array(strtolower(trim($value)), ['on', 'yes', 'true', '1'], true);
		}
		return $value === true || $value === 1;
	}
}
