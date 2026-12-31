<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * An item of a recipe: low ID, high ID and either one QL or a QL range
 *
 * Exactly one of $ql or ($minQl and $maxQl) is set.
 */
final class ItemRef {
	public function __construct(
		public readonly int $lowId,
		public readonly int $highId,
		public readonly ?int $ql=null,
		public readonly ?int $minQl=null,
		public readonly ?int $maxQl=null,
	) {
	}

	/** The lowest QL this reference allows */
	public function lowestQl(): int {
		return $this->ql ?? $this->minQl ?? 1;
	}

	/** The highest QL this reference allows */
	public function highestQl(): int {
		return $this->ql ?? $this->maxQl ?? $this->lowestQl();
	}

	/** Whether this reference allows $ql */
	public function existsIn(int $ql): bool {
		return $ql >= $this->lowestQl() && $ql <= $this->highestQl();
	}

	/** The QLs this reference allows: "{ql}" for a fixed QL, else "{min}-{max}" */
	public function qlRange(): string {
		return isset($this->ql) ? (string)$this->ql : "{$this->lowestQl()}-{$this->highestQl()}";
	}
}
