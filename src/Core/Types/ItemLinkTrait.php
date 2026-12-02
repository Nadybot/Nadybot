<?php declare(strict_types=1);

namespace Nadybot\Core\Types;

use AO\Markup\{Build as B, InlineContent};

/**
 * The link to an item, for classes that implement AOItemSpec
 *
 * Without a QL, an item links at its own QL, an item spec at its lowest QL.
 *
 * @phpstan-require-implements AOItemSpec
 */
trait ItemLinkTrait {
	public function itemLink(?int $ql=null, null|string|InlineContent $label=null): InlineContent {
		$ql ??= self::defaultQL($this);
		return B::item($this->getLowID(), $this->getHighID(), $ql, $label ?? $this->getName());
	}

	private static function defaultQL(AOItemSpec $item): int {
		return ($item instanceof AOItem) ? $item->getQL() : $item->getLowQL();
	}
}
