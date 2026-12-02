<?php declare(strict_types=1);

namespace Nadybot\Core\Types;

use AO\Markup\Node\Image;

/** This interface allows accessing an icon in an interface way */
interface AOIcon {
	/** Get the Icon ID of the item */
	public function getIconID(): int;

	/** Get the icon of the item, a reference to the game's resource database */
	public function iconImage(): Image;

	/** Get the icon of the item as a BBML image; new code uses iconImage() */
	public function getIcon(): string;
}
