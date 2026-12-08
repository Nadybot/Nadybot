<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** One of the two items of a combine: the one used, or the one it is used on */
enum Side: string {
	public function other(): self {
		return match ($this) {
			self::Source => self::Target,
			self::Target => self::Source,
		};
	}

	case Source = 'source';
	case Target = 'target';
}
