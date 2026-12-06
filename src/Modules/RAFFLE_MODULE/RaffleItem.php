<?php declare(strict_types=1);

namespace Nadybot\Modules\RAFFLE_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{Registry, Safe};
use Nadybot\Modules\ITEMS_MODULE\ItemsController;
use Nadybot\Modules\SPIRITS_MODULE\SpiritsController;

class RaffleItem {
	public function __construct(
		public string $item,
		public int $amount=1,
	) {
	}

	public static function fromString(string $text): self {
		$amount = 1;
		if (count($matches = Safe::pregMatch("/^(?<count>\d+)x?\s*[^\/\d]/", $text))) {
			$amount = (int)$matches['count'];
			$text = Safe::pregReplace("/^(\d+)x?\s*/", '', $text);
		}

		/** @var string */
		$text = Safe::pregReplace("/['\"](itemref:\/\/\d+\/\d+\/\d+)['\"]/", '$1', $text);
		return new self(amount: $amount, item: $text);
	}

	/** The item as markup: `10x ` and every item link with its QL where it's not clear from the name */
	public function display(): InlineContent {
		$parts = [];
		if ($this->amount > 1) {
			$parts []= "{$this->amount}x ";
		}
		array_push($parts, ...$this->itemParts($this->item));
		return B::text(...$parts);
	}

	/** An item link by IDs, with its QL before it if that's not clear from the name */
	public static function displayFromIds(int $lowID, int $highID, int $ql, string $text): InlineContent {
		return B::text(
			self::qlVisible($lowID, $highID, $text) ? "QL{$ql} " : '',
			B::item($lowID, $highID, $ql, $text),
		);
	}

	/** Shall the QL of the item be shown before the link, because the name alone is ambiguous? */
	public static function qlVisible(int $lowID, int $highID, string $text): bool {
		if ($lowID !== $highID) {
			return true;
		}
		if (Registry::getInstance(ItemsController::class)->hasItemGroup($lowID)) {
			return true;
		}
		foreach (['Unit Aban', 'Unit Beta', 'Unit Alpha'] as $unit) {
			if (str_contains($text, $unit)) {
				return true;
			}
		}
		if (str_contains($text, 'Spirit')) {
			return Registry::getInstance(SpiritsController::class)->isSpirit($lowID);
		}
		return false;
	}

	public function toString(): string {
		$item = $this->item;
		if (count($matches = Safe::pregMatchAll("/itemref:\/\/(\d+)\/(\d+)\/(\d+)/", $item)) > 0) {
			for ($i = 0; $i < count($matches[0]); $i++) {
				$ql = null;
				if ($matches[1][$i] !== $matches[2][$i]) {
					$ql = $matches[3][$i];
				} else {
					$items = Registry::getInstance(ItemsController::class);
					$spirits = Registry::getInstance(SpiritsController::class);

					$hasItemGroup = $items->hasItemGroup((int)$matches[1][$i]);
					if ($hasItemGroup) {
						$ql = $matches[3][$i];
					} elseif (str_contains($this->item, 'Unit Aban')
						|| str_contains($this->item, 'Unit Beta')
						|| str_contains($this->item, 'Unit Alpha')
					) {
						$ql = $matches[3][$i];
					} elseif (str_contains($this->item, 'Spirit')) {
						$isSpirit = $spirits->isSpirit((int)$matches[1][$i]);
						if ($isSpirit) {
							$ql = $matches[3][$i];
						}
					}
				}
				if (isset($ql)) {
					/** @var string */
					$item = Safe::pregReplace('/(<a [^>]*?'.preg_quote($matches[0][$i], '/')."\E.*?>)/", "QL{$ql} $1", $item);
				}
			}
		}
		if ($this->amount <= 1) {
			return $item;
		}
		return $this->amount . 'x ' . $item;
	}

	/**
	 * The text of $item with every item anchor made into a link, plain otherwise
	 *
	 * @return list<string|InlineContent>
	 */
	private function itemParts(string $item): array {
		$pos = 0;
		$anchors = Safe::pregMatchOffsetAll(
			"/<a[^>]*?href=['\"]?itemref:\/\/(\d+)\/(\d+)\/(\d+)['\"]?[^>]*?>(.*?)<\/a>/is",
			$item
		);
		$parts = [];
		foreach ($anchors[0] as $i => [$anchor, $offset]) {
			if ($offset > $pos) {
				$parts []= substr($item, $pos, $offset - $pos);
			}
			$parts []= self::displayFromIds(
				(int)$anchors[1][$i][0],
				(int)$anchors[2][$i][0],
				(int)$anchors[3][$i][0],
				$anchors[4][$i][0],
			);
			$pos = $offset + strlen($anchor);
		}
		if (strlen($rest = substr($item, $pos))) {
			$parts []= $rest;
		}
		return $parts;
	}
}
