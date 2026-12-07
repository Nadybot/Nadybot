<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE;

use Nadybot\Core\Attributes\Event;

/**
 * Triggered after new item data was imported
 *
 * Data that links to items (recipes, perk actions) is built against the
 * item tables. If the first import failed, the tables were empty then, so
 * such data is built again when this event arrives.
 */
#[Event(mask: 'items(imported)')]
class ItemsImportedEvent {
	/** @param string $version Version of the imported item data */
	public function __construct(
		public string $version,
	) {
	}
}
