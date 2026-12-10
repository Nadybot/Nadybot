<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** The QLs of a recipe's items for one QL of its result, see QlResolver */
final class ResolvedQls {
	/**
	 * @param int                $ql       The QL of the result
	 * @param array<string,int>  $qls      The QL of every item whose QL is known, by alias
	 * @param array<string,true> $minimums The items whose QL is the lowest that is enough, by alias
	 */
	public function __construct(
		public readonly int $ql,
		public readonly array $qls,
		public readonly array $minimums=[],
	) {
	}

	/** Whether the QL of an item is the lowest that is enough, so any higher QL works, too */
	public function isMinimum(string $alias): bool {
		return isset($this->minimums[$alias]);
	}

	/** The QL of an item, null if it is not known */
	public function of(string $alias): ?int {
		return $this->qls[$alias] ?? null;
	}

	/** The QL of the source or target of a way, null if it is not known or there is none */
	public function side(Way $way, Side $side): ?int {
		$use = $way->use($side);
		return isset($use) ? $this->of($use->item) : null;
	}
}
