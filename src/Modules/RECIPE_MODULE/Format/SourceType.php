<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** How one gets an item */
enum SourceType: string {
	case Shop = 'shop';
	case Vendor = 'vendor';
	case Drop = 'drop';
	case Quest = 'quest';
	case Dungeon = 'dungeon';
	case Location = 'location';
	case Other = 'other';
}
