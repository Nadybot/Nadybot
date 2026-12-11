<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Nadybot\Modules\ITEMS_MODULE\AODBEntry;

/**
 * The items of a family that a QL range of a recipe item spans
 *
 * Many items are several rows of the item database, one per QL range, e.g. a weapon in
 * QL 100-199, 200-299 and 300, grouped as one family. An item reference of a recipe names
 * one of them, and its QL range may span the whole family.
 */
final class ItemFamily {
	/**
	 * The items that cover a QL range, in the order of their QLs, or null if they don't
	 *
	 * Only the item itself if its own QLs are enough; otherwise the items of its
	 * family, which must cover the range without a gap.
	 *
	 * @param list<AODBEntry> $family All items of the item's family, in any order; empty if it has none
	 *
	 * @return ?non-empty-list<AODBEntry>
	 */
	public static function cover(AODBEntry $item, array $family, int $minQl, int $maxQl): ?array {
		if ($minQl >= $item->lowql && $maxQl <= $item->highql) {
			return [$item];
		}
		usort($family, static fn (AODBEntry $a, AODBEntry $b): int => $a->lowql <=> $b->lowql);
		$rows = [];
		$next = $minQl;
		foreach ($family as $row) {
			if ($row->highql < $next) {
				continue;
			}
			if ($row->lowql > $next) {
				return null;
			}
			$rows[] = $row;
			$next = $row->highql + 1;
			if ($next > $maxQl) {
				return $rows;
			}
		}
		return null;
	}

	/**
	 * The item of the covering items that a QL falls into
	 *
	 * @param non-empty-list<AODBEntry> $rows
	 */
	public static function at(array $rows, int $ql): AODBEntry {
		foreach ($rows as $row) {
			if ($ql >= $row->lowql && $ql <= $row->highql) {
				return $row;
			}
		}
		return ($ql < $rows[0]->lowql) ? $rows[0] : $rows[count($rows) - 1];
	}

	/**
	 * The QLs to link for the covering items: the lowest and highest QL of each
	 * within the range, every QL once
	 *
	 * @param non-empty-list<AODBEntry> $rows
	 *
	 * @return list<int>
	 */
	public static function linkQls(array $rows, int $minQl, int $maxQl): array {
		$qls = [];
		foreach ($rows as $row) {
			$qls[] = max($minQl, $row->lowql);
			$qls[] = min($maxQl, $row->highql);
		}
		return array_values(array_unique($qls));
	}
}
