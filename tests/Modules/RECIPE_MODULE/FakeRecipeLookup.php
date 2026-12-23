<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use Nadybot\Core\Types\ItemFlag;
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemSources, RecipeParser};
use Nadybot\Modules\RECIPE_MODULE\RecipeLookup;
use RuntimeException;

/**
 * The item database, item sources and makers of the display tests, read from
 * fixtures/display/items.json and fixtures/display/item_sources.json
 */
final class FakeRecipeLookup implements RecipeLookup {
	/** @var array<string,AODBEntry> by "lowId/highId" */
	private array $items = [];

	/** @var array<int,list<AODBEntry>> by the low ID of every member */
	private array $families = [];

	/** @var array<int,?string> by the low ID of every member */
	private array $groupNames = [];

	/** @var array<int,ItemSources> by low ID */
	private array $sources = [];

	/** @var array<int,list<int>> by low ID */
	private array $makers = [];

	public function __construct() {
		/**
		 * @var array{
		 *   items: list<array{lowId:int,highId:int,lowQl:int,highQl:int,name:string,nodrop?:bool,icon?:int}>,
		 *   families: list<array{name:?string,items:list<int>}>,
		 *   makers: array<string,list<int>>
		 * }
		 */
		$data = json_decode(self::read('items.json'), true, 512, \JSON_THROW_ON_ERROR);
		$byLowId = [];
		foreach ($data['items'] as $row) {
			$item = new AODBEntry(
				lowid: $row['lowId'],
				highid: $row['highId'],
				lowql: $row['lowQl'],
				highql: $row['highQl'],
				name: $row['name'],
				icon: $row['icon'] ?? 0,
				slot: 0,
				flags: ($row['nodrop'] ?? false) ? ItemFlag::NO_DROP->value : 0,
				in_game: true,
				type: AodbType::Misc,
				froob_friendly: true,
				properties: 0,
			);
			$this->items["{$row['lowId']}/{$row['highId']}"] = $item;
			$byLowId[$row['lowId']] = $item;
		}
		foreach ($data['families'] as $family) {
			$members = array_map(static fn (int $lowId): AODBEntry => $byLowId[$lowId], $family['items']);
			foreach ($family['items'] as $lowId) {
				$this->families[$lowId] = $members;
				$this->groupNames[$lowId] = $family['name'];
			}
		}
		foreach ($data['makers'] as $lowId => $makers) {
			$this->makers[(int)$lowId] = $makers;
		}
		foreach ((new RecipeParser())->parseItemSources(self::read('item_sources.json')) as $entry) {
			$this->sources[$entry->lowId] = $entry;
		}
	}

	public function item(int $lowId, int $highId): ?AODBEntry {
		return $this->items["{$lowId}/{$highId}"] ?? null;
	}

	/** @return list<AODBEntry> */
	public function family(int $lowId): array {
		return $this->families[$lowId] ?? [];
	}

	public function groupName(int $lowId): ?string {
		return $this->groupNames[$lowId] ?? null;
	}

	public function sources(int $lowId): ?ItemSources {
		return $this->sources[$lowId] ?? null;
	}

	/** @return list<int> */
	public function makers(int $lowId): array {
		return $this->makers[$lowId] ?? [];
	}

	private static function read(string $file): string {
		$json = file_get_contents(__DIR__ . "/fixtures/display/{$file}");
		if ($json === false) {
			throw new RuntimeException("Cannot read fixtures/display/{$file}");
		}
		return $json;
	}
}
