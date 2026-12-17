<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\ArulSaba;

/** The wrist a Bracelet of Arul Saba is balanced for */
enum BraceletSide: string {
	/** "Left" or "Right", as in the names of the items */
	public function label(): string {
		return ucfirst($this->value);
	}

	case Left = 'left';
	case Right = 'right';
}
