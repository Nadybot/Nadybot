<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use Nadybot\Modules\ITEMS_MODULE\AODBEntry;
use Nadybot\Modules\RECIPE_MODULE\Format\ItemSources;

/**
 * Remembers what another lookup answered, so rendering a recipe asks for every
 * item only once. It never forgets: use one for one rendering, not for the bot's
 * lifetime, or it keeps answers from before an item update.
 */
final class CachingRecipeLookup implements RecipeLookup {
	/** @var array<string,?AODBEntry> by "lowId/highId" */
	private array $items = [];

	/** @var array<int,list<AODBEntry>> by low ID */
	private array $families = [];

	/** @var array<int,?string> by low ID */
	private array $groupNames = [];

	/** @var array<int,?ItemSources> by low ID */
	private array $sources = [];

	/** @var array<int,list<int>> by low ID */
	private array $makers = [];

	public function __construct(
		private RecipeLookup $lookup,
	) {
	}

	public function item(int $lowId, int $highId): ?AODBEntry {
		$key = "{$lowId}/{$highId}";
		if (!array_key_exists($key, $this->items)) {
			$this->items[$key] = $this->lookup->item($lowId, $highId);
		}
		return $this->items[$key];
	}

	/** @return list<AODBEntry> */
	public function family(int $lowId): array {
		return $this->families[$lowId] ??= $this->lookup->family($lowId);
	}

	public function groupName(int $lowId): ?string {
		if (!array_key_exists($lowId, $this->groupNames)) {
			$this->groupNames[$lowId] = $this->lookup->groupName($lowId);
		}
		return $this->groupNames[$lowId];
	}

	public function sources(int $lowId): ?ItemSources {
		if (!array_key_exists($lowId, $this->sources)) {
			$this->sources[$lowId] = $this->lookup->sources($lowId);
		}
		return $this->sources[$lowId];
	}

	/** @return list<int> */
	public function makers(int $lowId): array {
		return $this->makers[$lowId] ??= $this->lookup->makers($lowId);
	}
}
