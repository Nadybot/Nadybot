<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE;

use AO\Markup\InlineContent;
use Nadybot\Core\Types\AOItem;

class AODBItem extends AODBEntry implements AOItem {
	public function __construct(
		public int $ql,
		int $lowid,
		int $highid,
		int $lowql,
		int $highql,
		string $name,
		int $icon,
		int $slot,
		int $flags,
		bool $in_game,
		AodbType $type,
		bool $froob_friendly,
		int $properties,
		?string $high_name=null,
		?int $low_ref_ql=null,
		?int $high_ref_ql=null,
	) {
		parent::__construct(
			lowid: $lowid,
			highid: $highid,
			lowql: $lowql,
			highql: $highql,
			name: $name,
			icon: $icon,
			slot: $slot,
			flags: $flags,
			in_game: $in_game,
			type: $type,
			froob_friendly: $froob_friendly,
			properties: $properties,
			high_name: $high_name,
			low_ref_ql: $low_ref_ql,
			high_ref_ql: $high_ref_ql,
		);
	}

	public function getQL(): int {
		return $this->ql;
	}

	public function setQL(int $ql): static {
		$this->ql = $ql;
		return $this;
	}

	public function itemLink(?int $ql=null, null|string|InlineContent $label=null): InlineContent {
		return parent::itemLink($ql ?? $this->getQL(), $label);
	}

	public function getLink(?int $ql=null, ?string $text=null): string {
		return parent::getLink($ql??$this->getQL(), $text);
	}
}
