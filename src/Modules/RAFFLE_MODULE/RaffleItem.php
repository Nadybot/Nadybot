<?php declare(strict_types=1);

namespace Nadybot\Modules\RAFFLE_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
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

	/** The item as AoXML to store: `10x ` and every item link with its QL where it's not clear from the name */
	public function toAoXml(): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($this->display()), $context));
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
		// Without any item link, there are no matches at all
		foreach ($anchors[0] ?? [] as $i => [$anchor, $offset]) {
			if ($offset > $pos) {
				$parts []= self::decode(substr($item, $pos, $offset - $pos));
			}
			$parts []= self::displayFromIds(
				(int)$anchors[1][$i][0],
				(int)$anchors[2][$i][0],
				(int)$anchors[3][$i][0],
				self::decode($anchors[4][$i][0]),
			);
			$pos = $offset + strlen($anchor);
		}
		if (strlen($rest = substr($item, $pos))) {
			$parts []= self::decode($rest);
		}
		return $parts;
	}

	/** The text of AOML the game client sent, which escapes "<", ">" and "&" as entities */
	private static function decode(string $aoml): string {
		return html_entity_decode($aoml, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
	}
}
