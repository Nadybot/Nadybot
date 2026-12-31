<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Import;

use Nadybot\Modules\ITEMS_MODULE\Import\ItemRowSink;

/** Times what an item row sink really spends, for the phases of the import log */
final class TimingSink implements ItemRowSink {
	private float $seconds = 0.0;

	public function __construct(
		private ItemRowSink $inner,
	) {
	}

	/** {@inheritDoc} */
	public function add(string $table, array $row): void {
		$start = microtime(true);
		$this->inner->add($table, $row);
		$this->seconds += microtime(true) - $start;
	}

	/** {@inheritDoc} */
	public function flush(): void {
		$start = microtime(true);
		$this->inner->flush();
		$this->seconds += microtime(true) - $start;
	}

	/** The seconds the inner sink spent on writing what was added */
	public function seconds(): float {
		return $this->seconds;
	}
}
