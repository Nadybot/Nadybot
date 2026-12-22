<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Import;

/** How long an import took, next to what it gave */
final class RecipeImportRun {
	/**
	 * @param float $deflateSeconds The seconds spent decompressing the export
	 * @param float $parseSeconds   The seconds spent reading it: split, parse, check
	 * @param float $storeSeconds   The seconds spent storing it in one transaction
	 * @param int   $bytes          The size of the export, uncompressed
	 */
	public function __construct(
		public readonly RecipeImportResult $result,
		public readonly float $deflateSeconds,
		public readonly float $parseSeconds,
		public readonly float $storeSeconds,
		public readonly int $bytes,
	) {
	}
}
