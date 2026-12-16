<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Display;

/** Which ingredients are marked (`recipe-consumed-mark`) */
enum ConsumedMark: string {
	/** Whether an ingredient that is used up or not is marked */
	public function marks(bool $consumed): bool {
		return match ($this) {
			self::Both => true,
			self::Consumed => $consumed,
			self::NotConsumed => !$consumed,
		};
	}

	case NotConsumed = 'not-consumed';
	case Consumed = 'consumed';
	case Both = 'both';
}
