<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Widget\WidgetRegistry;
use JsonException;
use Nadybot\Core\Safe;
use Nadybot\Core\Types\{Playfield, Skill};
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Reads a recipe in the presentation-neutral JSON format (docs/RecipeFormat.md of
 * Nadybot/Recipes, the repository the recipe data comes from)
 *
 * Everything that can be checked without the item database is checked here;
 * the items themselves are checked by RecipeItemChecker.
 */
final class RecipeParser {
	private const ALIAS_PATTERN = '/^[A-Za-z0-9_-]+$/';

	/**
	 * Read a recipe, or a meta recipe if the file has no steps
	 *
	 * @throws InvalidRecipeException
	 */
	public function parse(string $json): RecipeDefinition|MetaRecipeDefinition {
		try {
			$data = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw InvalidRecipeException::at('', 'invalid JSON: ' . $e->getMessage(), $e);
		}
		if (is_object($data) && !property_exists($data, 'steps')) {
			return $this->readMeta($data);
		}
		$recipe = $this->readRecipe($data);
		$this->checkSteps($recipe);
		return $recipe;
	}

	/**
	 * Read the item sources file: a list of items with where to get them
	 *
	 * @return list<ItemSources>
	 *
	 * @throws InvalidRecipeException
	 */
	public function parseItemSources(string $json): array {
		try {
			$data = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw InvalidRecipeException::at('', 'invalid JSON: ' . $e->getMessage(), $e);
		}
		$entries = [];
		$seen = [];
		foreach ($this->list($data, '', allowEmpty: true) as $i => $entry) {
			$entry = $this->readItemSources($entry, "[{$i}]");
			if (isset($seen[$entry->lowId])) {
				throw InvalidRecipeException::at("[{$i}].item.lowId", "{$entry->lowId} is already in [{$seen[$entry->lowId]}]");
			}
			$seen[$entry->lowId] = $i;
			$entries[] = $entry;
		}
		return $entries;
	}

	/**
	 * Read one entry of the item sources file
	 *
	 * @throws InvalidRecipeException
	 */
	public function parseItemSourcesEntry(string $json): ItemSources {
		try {
			$data = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw InvalidRecipeException::at('', 'invalid JSON: ' . $e->getMessage(), $e);
		}
		return $this->readItemSources($data, '');
	}

	/**
	 * Read a recipe that has to have items and steps
	 *
	 * @throws InvalidRecipeException
	 */
	public function parseRecipe(string $json): RecipeDefinition {
		$recipe = $this->parse($json);
		if (!($recipe instanceof RecipeDefinition)) {
			throw InvalidRecipeException::at('', 'steps is missing');
		}
		return $recipe;
	}

	/** @throws InvalidRecipeException */
	private function readMeta(object $data): MetaRecipeDefinition {
		$obj = $this->object($data, '', required: ['name'], optional: ['$schema', 'author', 'notes', 'partOf', 'items']);
		return new MetaRecipeDefinition(
			name: $this->string($obj['name'], 'name'),
			items: isset($obj['items']) ? $this->readItems($obj['items']) : [],
			author: isset($obj['author']) ? $this->string($obj['author'], 'author') : null,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], 'notes') : null,
			partOf: isset($obj['partOf']) ? $this->recipeId($obj['partOf'], 'partOf') : null,
		);
	}

	/** @throws InvalidRecipeException */
	private function readRecipe(mixed $data): RecipeDefinition {
		$obj = $this->object($data, '', required: ['name', 'items', 'steps'], optional: ['$schema', 'author', 'notes', 'partOf']);
		$items = $this->readItems($obj['items']);
		$steps = $this->list($obj['steps'], 'steps');
		$steps = array_map(
			fn (int $i): Step => $this->readStep($steps[$i], "steps[{$i}]", $items),
			array_keys($steps),
		);
		return new RecipeDefinition(
			name: $this->string($obj['name'], 'name'),
			items: $items,
			steps: $steps,
			author: isset($obj['author']) ? $this->string($obj['author'], 'author') : null,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], 'notes') : null,
			partOf: isset($obj['partOf']) ? $this->recipeId($obj['partOf'], 'partOf') : null,
		);
	}

	/**
	 * @return non-empty-array<string,ItemRef|WorldObjectRef|NpcRef>
	 *
	 * @throws InvalidRecipeException
	 */
	private function readItems(mixed $data): array {
		$itemsObj = $this->object($data, 'items');
		$items = [];
		foreach ($itemsObj as $alias => $item) {
			if (!Safe::pregMatches(self::ALIAS_PATTERN, $alias)) {
				throw InvalidRecipeException::at("items.{$alias}", 'an alias consists of letters, digits, _ and - only');
			}
			$items[$alias] = $this->readItemRef($item, "items.{$alias}");
		}
		if ($items === []) {
			throw InvalidRecipeException::at('items', 'needs at least one item');
		}
		return $items;
	}

	/**
	 * An item, a world object (object) or an NPC (npc), told apart by their keys
	 *
	 * @throws InvalidRecipeException
	 */
	private function readItemRef(mixed $data, string $path): ItemRef|WorldObjectRef|NpcRef {
		if (is_object($data) && property_exists($data, 'object')) {
			return $this->readWorldObject($data, $path);
		}
		if (is_object($data) && property_exists($data, 'npc')) {
			return $this->readNpc($data, $path);
		}
		$obj = $this->object($data, $path, required: ['lowId', 'highId'], optional: ['ql', 'minQl', 'maxQl']);
		$ql = isset($obj['ql']) ? $this->ql($obj['ql'], "{$path}.ql") : null;
		$minQl = isset($obj['minQl']) ? $this->ql($obj['minQl'], "{$path}.minQl") : null;
		$maxQl = isset($obj['maxQl']) ? $this->ql($obj['maxQl'], "{$path}.maxQl") : null;
		if ($ql !== null && ($minQl !== null || $maxQl !== null)) {
			throw InvalidRecipeException::at($path, 'give either ql, or minQl and maxQl, not both');
		}
		if ($ql === null) {
			if ($minQl === null || $maxQl === null) {
				throw InvalidRecipeException::at($path, 'an item needs either ql, or minQl and maxQl');
			}
			if ($minQl > $maxQl) {
				throw InvalidRecipeException::at($path, "minQl {$minQl} is higher than maxQl {$maxQl}");
			}
		}
		return new ItemRef(
			lowId: $this->id($obj['lowId'], "{$path}.lowId"),
			highId: $this->id($obj['highId'], "{$path}.highId"),
			ql: $ql,
			minQl: $minQl,
			maxQl: $maxQl,
		);
	}

	/** @throws InvalidRecipeException */
	private function readItemSources(mixed $data, string $path): ItemSources {
		$prefix = ($path === '') ? '' : "{$path}.";
		$obj = $this->object($data, $path, required: ['item', 'sources']);
		$item = $this->object($obj['item'], "{$prefix}item", required: ['lowId', 'highId']);
		$sources = $this->list($obj['sources'], "{$prefix}sources");
		return new ItemSources(
			lowId: $this->id($item['lowId'], "{$prefix}item.lowId"),
			highId: $this->id($item['highId'], "{$prefix}item.highId"),
			sources: array_map(
				fn (int $i): ItemSource => $this->readItemSource($sources[$i], "{$prefix}sources[{$i}]"),
				array_keys($sources),
			),
		);
	}

	/** @throws InvalidRecipeException */
	private function readItemSource(mixed $data, string $path): ItemSource {
		$obj = $this->object($data, $path, required: ['type']);
		$type = is_string($obj['type']) ? SourceType::tryFrom($obj['type']) : null;
		if ($type === null) {
			throw InvalidRecipeException::at("{$path}.type", 'must be one of shop, vendor, drop, quest, dungeon, location, other');
		}
		$key = match ($type) {
			SourceType::Vendor => 'npc',
			SourceType::Drop => 'mob',
			SourceType::Other => 'text',
			SourceType::Shop, SourceType::Quest, SourceType::Dungeon, SourceType::Location => 'name',
		};
		[$required, $optional] = match ($type) {
			SourceType::Other => [[$key], ['type', 'minQl', 'maxQl']],
			SourceType::Location => [[$key, 'location'], ['type', 'notes']],
			SourceType::Shop, SourceType::Vendor, SourceType::Drop, SourceType::Quest, SourceType::Dungeon => [[$key], ['type', 'minQl', 'maxQl', 'location', 'notes']],
		};
		$obj = $this->object($data, $path, required: $required, optional: $optional);
		$minQl = isset($obj['minQl']) ? $this->ql($obj['minQl'], "{$path}.minQl") : null;
		$maxQl = isset($obj['maxQl']) ? $this->ql($obj['maxQl'], "{$path}.maxQl") : null;
		if (isset($minQl, $maxQl) && $minQl > $maxQl) {
			throw InvalidRecipeException::at($path, "minQl {$minQl} is higher than maxQl {$maxQl}");
		}
		return new ItemSource(
			type: $type,
			name: ($type === SourceType::Other)
				? $this->notes($obj[$key], "{$path}.{$key}")
				: $this->string($obj[$key], "{$path}.{$key}"),
			minQl: $minQl,
			maxQl: $maxQl,
			location: array_key_exists('location', $obj) ? $this->location($obj['location'], "{$path}.location") : null,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], "{$path}.notes") : null,
		);
	}

	/** @throws InvalidRecipeException */
	private function readWorldObject(object $data, string $path): WorldObjectRef {
		$obj = $this->object($data, $path, required: ['object'], optional: ['minQl', 'maxQl', 'location', 'notes']);
		$minQl = isset($obj['minQl']) ? $this->ql($obj['minQl'], "{$path}.minQl") : null;
		$maxQl = isset($obj['maxQl']) ? $this->ql($obj['maxQl'], "{$path}.maxQl") : null;
		if (isset($minQl, $maxQl) && $minQl > $maxQl) {
			throw InvalidRecipeException::at($path, "minQl {$minQl} is higher than maxQl {$maxQl}");
		}
		return new WorldObjectRef(
			name: $this->string($obj['object'], "{$path}.object"),
			minQl: $minQl,
			maxQl: $maxQl,
			location: array_key_exists('location', $obj) ? $this->location($obj['location'], "{$path}.location") : null,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], "{$path}.notes") : null,
		);
	}

	/** @throws InvalidRecipeException */
	private function readNpc(object $data, string $path): NpcRef {
		$obj = $this->object($data, $path, required: ['npc'], optional: ['minLevel', 'maxLevel', 'location', 'notes']);
		$minLevel = isset($obj['minLevel']) ? $this->level($obj['minLevel'], "{$path}.minLevel") : null;
		$maxLevel = isset($obj['maxLevel']) ? $this->level($obj['maxLevel'], "{$path}.maxLevel") : null;
		if (isset($minLevel, $maxLevel) && $minLevel > $maxLevel) {
			throw InvalidRecipeException::at($path, "minLevel {$minLevel} is higher than maxLevel {$maxLevel}");
		}
		return new NpcRef(
			name: $this->string($obj['npc'], "{$path}.npc"),
			minLevel: $minLevel,
			maxLevel: $maxLevel,
			location: array_key_exists('location', $obj) ? $this->location($obj['location'], "{$path}.location") : null,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], "{$path}.notes") : null,
		);
	}

	/**
	 * Free text, or a playfield with optional coordinates
	 *
	 * @throws InvalidRecipeException
	 */
	private function location(mixed $data, string $path): string|Location {
		if (!is_object($data)) {
			return $this->string($data, $path);
		}
		$obj = $this->object($data, $path, required: ['pfId'], optional: ['x', 'y']);
		$pfId = $obj['pfId'];
		$playfield = is_int($pfId) ? Playfield::tryFrom($pfId) : null;
		if ($playfield === null) {
			throw InvalidRecipeException::at("{$path}.pfId", 'is not a known playfield ID');
		}
		if (array_key_exists('x', $obj) !== array_key_exists('y', $obj)) {
			throw InvalidRecipeException::at($path, 'x and y belong together');
		}
		if (!array_key_exists('x', $obj)) {
			return new Location($playfield);
		}
		return new Location(
			playfield: $playfield,
			x: $this->coordinate($obj['x'], "{$path}.x"),
			y: $this->coordinate($obj['y'], "{$path}.y"),
		);
	}

	/**
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readStep(mixed $data, string $path, array $items): Step {
		$obj = $this->object($data, $path, required: ['ways'], optional: ['result', 'results', 'notes', 'times', 'repeats']);
		if (array_key_exists('result', $obj) === array_key_exists('results', $obj)) {
			throw InvalidRecipeException::at($path, 'a step has either result, or results');
		}
		$times = 1;
		if (isset($obj['times'])) {
			if (!is_int($obj['times']) || $obj['times'] < 2) {
				throw InvalidRecipeException::at("{$path}.times", 'must be a whole number of 2 or more');
			}
			$times = $obj['times'];
		}
		$repeats = Side::Source;
		if (array_key_exists('repeats', $obj)) {
			if (!isset($obj['times'])) {
				throw InvalidRecipeException::at("{$path}.repeats", 'only goes with times');
			}
			$repeats = $this->side($obj['repeats'], "{$path}.repeats");
		}
		$ways = $this->list($obj['ways'], "{$path}.ways");
		$ways = array_map(
			fn (int $i): Way => $this->readWay($ways[$i], "{$path}.ways[{$i}]", $items),
			array_keys($ways),
		);
		$uses = count(array_filter($ways, static fn (Way $way): bool => $way->isUse()));
		if ($uses > 0 && isset($obj['times'])) {
			throw InvalidRecipeException::at("{$path}.times", 'a step that uses an item on its own cannot be repeated');
		}
		return new Step(
			results: $this->readResults($obj, $path, $items, match ($uses) {
				0 => false,
				count($ways) => true,
				default => null,
			}),
			ways: $ways,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], "{$path}.notes") : null,
			times: $times,
			repeats: $repeats,
		);
	}

	/**
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	/**
	 * The result of a step, or its results if it gives several items
	 *
	 * @param array<string,mixed>                         $obj
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items
	 *
	 * @return non-empty-list<StepResult>
	 *
	 * @throws InvalidRecipeException
	 */
	private function readResults(array $obj, string $path, array $items, ?bool $isUse): array {
		if (array_key_exists('result', $obj)) {
			return [$this->readResult($obj['result'], "{$path}.result", $items, $isUse, allowText: true)];
		}
		$results = $this->list($obj['results'], "{$path}.results");
		if (count($results) < 2) {
			throw InvalidRecipeException::at("{$path}.results", 'needs at least two results, use result for one');
		}
		$read = [];
		foreach ($results as $k => $result) {
			if (is_object($result) && property_exists($result, 'text')) {
				throw InvalidRecipeException::at("{$path}.results[{$k}]", 'a text result can only be the single result of a step');
			}
			$read[] = $this->readResult($result, "{$path}.results[{$k}]", $items, $isUse);
		}
		$aliases = array_map(static fn (StepResult $result): ?string => $result->item, $read);
		if (count(array_unique($aliases)) !== count($aliases)) {
			throw InvalidRecipeException::at("{$path}.results", 'lists an item twice');
		}
		return $read;
	}

	/**
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readResult(mixed $data, string $path, array $items, ?bool $isUse, bool $allowText=false): StepResult {
		$isText = $allowText && is_object($data) && property_exists($data, 'text');
		$obj = $isText
			? $this->object($data, $path, required: ['text'], optional: ['ql'])
			: $this->object($data, $path, required: ['item'], optional: ['ql']);
		$ql = null;
		if (isset($obj['ql'])) {
			$qlObj = $this->object($obj['ql'], "{$path}.ql", required: ['sameAs'], optional: ['bump']);
			if ($isUse === null) {
				throw InvalidRecipeException::at("{$path}.ql", 'a step whose ways both combine and use items cannot take the QL of one of them');
			}
			$ql = new ResultQl(
				sameAs: $this->side($qlObj['sameAs'], "{$path}.ql.sameAs", $isUse),
				bump: isset($qlObj['bump']) ? $this->readBump($qlObj['bump'], "{$path}.ql.bump", $isUse) : null,
			);
		}
		if ($isText) {
			return new StepResult(item: null, ql: $ql, text: $this->notes($obj['text'], "{$path}.text"));
		}
		return new StepResult(
			item: $this->alias($obj['item'], "{$path}.item", $items),
			ql: $ql,
		);
	}

	/**
	 * How the result bumps above the QL of its base item
	 *
	 * @throws InvalidRecipeException
	 */
	private function readBump(mixed $data, string $path, bool $isUse): BumpRule {
		$obj = $this->object($data, $path, required: ['skillId'], optional: ['threshold', 'every', 'addQl', 'maxBump']);
		$skillId = $obj['skillId'];
		if (!is_int($skillId)) {
			throw InvalidRecipeException::at("{$path}.skillId", 'must be a skill ID');
		}
		$skill = Skill::tryFrom($skillId);
		if ($skill === null) {
			throw InvalidRecipeException::at("{$path}.skillId", "{$skillId} is not a known skill ID");
		}
		if (array_key_exists('every', $obj) !== array_key_exists('addQl', $obj)) {
			throw InvalidRecipeException::at($path, 'every and addQl belong together');
		}
		$threshold = null;
		if (array_key_exists('threshold', $obj)) {
			if (is_object($obj['threshold'])) {
				$tObj = $this->object($obj['threshold'], "{$path}.threshold", required: ['factor', 'of']);
				$threshold = new QlRule(
					factor: $this->factor($tObj['factor'], "{$path}.threshold.factor"),
					of: $this->side($tObj['of'], "{$path}.threshold.of", $isUse),
				);
			} else {
				$threshold = $this->bumpValue($obj['threshold'], "{$path}.threshold");
			}
		}
		$every = null;
		if (array_key_exists('every', $obj)) {
			$every = $this->bumpStep($obj['every'], "{$path}.every");
		}
		$addQl = null;
		if (array_key_exists('addQl', $obj)) {
			$addQl = $this->bumpStep($obj['addQl'], "{$path}.addQl");
		}
		$maxBump = null;
		if (array_key_exists('maxBump', $obj)) {
			$maxBump = [];
			$lastMax = 0;
			foreach ($this->list($obj['maxBump'], "{$path}.maxBump") as $i => $range) {
				$bumpRange = $this->readMaxBumpRange($range, "{$path}.maxBump[{$i}]");
				if ($bumpRange->minQl <= $lastMax) {
					throw InvalidRecipeException::at("{$path}.maxBump[{$i}]", "overlaps the maxQl {$lastMax} of the range before it");
				}
				$lastMax = $bumpRange->maxQl;
				$maxBump []= $bumpRange;
			}
		}
		return new BumpRule(
			skill: $skill,
			threshold: $threshold,
			every: $every,
			addQl: $addQl,
			maxBump: $maxBump,
		);
	}

	/** @throws InvalidRecipeException */
	private function readMaxBumpRange(mixed $data, string $path): MaxBumpRange {
		$obj = $this->object($data, $path, required: ['minQl', 'maxQl', 'value']);
		$minQl = $this->ql($obj['minQl'], "{$path}.minQl");
		$maxQl = $this->ql($obj['maxQl'], "{$path}.maxQl");
		if ($minQl > $maxQl) {
			throw InvalidRecipeException::at($path, "minQl {$minQl} is higher than maxQl {$maxQl}");
		}
		return new MaxBumpRange(minQl: $minQl, maxQl: $maxQl, value: $this->bumpValue($obj['value'], "{$path}.value"));
	}

	/** @throws InvalidRecipeException */
	private function bumpValue(mixed $data, string $path): int {
		if (!is_int($data) || $data < 0) {
			throw InvalidRecipeException::at($path, 'must be a whole number of 0 or more');
		}
		return $data;
	}

	/** @throws InvalidRecipeException */
	private function bumpStep(mixed $data, string $path): int {
		if (!is_int($data) || $data < 1) {
			throw InvalidRecipeException::at($path, 'must be a whole number of 1 or more');
		}
		return $data;
	}

	/**
	 * A way combines a source with a target, or uses one item on its own (use)
	 *
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readWay(mixed $data, string $path, array $items): Way {
		$isUse = is_object($data) && property_exists($data, 'use');
		$obj = $isUse
			? $this->object($data, $path, required: ['use'], optional: ['skills', 'notes'])
			: $this->object($data, $path, required: ['source', 'target'], optional: ['skills', 'notes']);
		$skills = null;
		if (array_key_exists('skills', $obj)) {
			$skills = [];
			foreach ($this->list($obj['skills'], "{$path}.skills", allowEmpty: true) as $i => $skill) {
				$skills[] = $this->readSkill($skill, "{$path}.skills[{$i}]", $isUse);
			}
		}
		return new Way(
			source: $isUse
				? $this->readUse($obj['use'], "{$path}.use", null, $items)
				: $this->readUse($obj['source'], "{$path}.source", Side::Source, $items),
			target: $isUse ? null : $this->readUse($obj['target'], "{$path}.target", Side::Target, $items),
			skills: $skills,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], "{$path}.notes") : null,
		);
	}

	/**
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readUse(mixed $data, string $path, ?Side $side, array $items): ItemUse {
		$obj = $this->object($data, $path, required: ['item', 'consumed'], optional: ['ql', 'minQl', 'maxQl']);
		if (!is_bool($obj['consumed'])) {
			throw InvalidRecipeException::at("{$path}.consumed", 'must be true or false');
		}
		if (array_key_exists('ql', $obj)) {
			if ($obj['ql'] !== 'any') {
				throw InvalidRecipeException::at("{$path}.ql", 'must be "any"');
			}
			if (isset($obj['minQl']) || isset($obj['maxQl'])) {
				throw InvalidRecipeException::at($path, 'give either ql, or minQl and maxQl, not both');
			}
		}
		$minQl = isset($obj['minQl']) ? $this->useQl($obj['minQl'], "{$path}.minQl", $side) : null;
		$maxQl = isset($obj['maxQl']) ? $this->useQl($obj['maxQl'], "{$path}.maxQl", $side) : null;
		if (is_int($minQl) && is_int($maxQl) && $minQl > $maxQl) {
			throw InvalidRecipeException::at($path, "minQl {$minQl} is higher than maxQl {$maxQl}");
		}
		return new ItemUse(
			item: $this->alias($obj['item'], "{$path}.item", $items),
			consumed: $obj['consumed'],
			minQl: $minQl,
			maxQl: $maxQl,
			anyQl: array_key_exists('ql', $obj),
		);
	}

	/**
	 * An absolute QL, or a rule relative to the other item; $side is null for a used item, which has no other item
	 *
	 * @throws InvalidRecipeException
	 */
	private function useQl(mixed $data, string $path, ?Side $side): int|QlRule {
		if (!is_object($data)) {
			return $this->ql($data, $path);
		}
		if ($side === null) {
			throw InvalidRecipeException::at($path, 'an item used on its own has no other item to take a QL from');
		}
		$rule = $this->qlRule($data, $path);
		if ($rule->of === $side) {
			throw InvalidRecipeException::at("{$path}.of", "a QL rule of the {$side->value} must refer to the {$side->other()->value}");
		}
		return $rule;
	}

	/** @throws InvalidRecipeException */
	private function qlRule(mixed $data, string $path): QlRule {
		$obj = $this->object($data, $path, required: ['factor', 'of']);
		return new QlRule(
			factor: $this->factor($obj['factor'], "{$path}.factor"),
			of: $this->side($obj['of'], "{$path}.of"),
		);
	}

	/** @throws InvalidRecipeException */
	private function readSkill(mixed $data, string $path, bool $isUse=false): SkillRequirement {
		$obj = $this->object($data, $path, required: ['skillId'], optional: ['value', 'factor', 'of']);
		$skillId = $obj['skillId'];
		if (!is_int($skillId)) {
			throw InvalidRecipeException::at("{$path}.skillId", 'must be a skill ID');
		}
		$skill = Skill::tryFrom($skillId);
		if ($skill === null) {
			throw InvalidRecipeException::at("{$path}.skillId", "{$skillId} is not a known skill ID");
		}
		$hasValue = array_key_exists('value', $obj);
		$hasFactor = array_key_exists('factor', $obj) || array_key_exists('of', $obj);
		if ($hasValue && $hasFactor) {
			throw InvalidRecipeException::at($path, 'a skill has either value, or factor and of, not both');
		}
		if (!$hasValue && !$hasFactor) {
			return new SkillRequirement(skill: $skill);
		}
		if ($hasValue) {
			$value = $obj['value'];
			if (!is_int($value) || $value < 0) {
				throw InvalidRecipeException::at("{$path}.value", 'must be a whole number of 0 or more');
			}
			return new SkillRequirement(skill: $skill, value: $value);
		}
		if (!array_key_exists('factor', $obj) || !array_key_exists('of', $obj)) {
			throw InvalidRecipeException::at($path, 'factor and of belong together');
		}
		return new SkillRequirement(
			skill: $skill,
			factor: $this->factor($obj['factor'], "{$path}.factor"),
			of: $this->side($obj['of'], "{$path}.of", $isUse),
		);
	}

	/**
	 * Check the order of the steps: every result is made by one step only,
	 * a step uses only base items and earlier results, and every item is used
	 *
	 * @throws InvalidRecipeException
	 */
	private function checkSteps(RecipeDefinition $recipe): void {
		$producedBy = [];
		foreach ($recipe->steps as $i => $step) {
			foreach ($step->resultItems() as $k => $alias) {
				if (isset($producedBy[$alias])) {
					throw InvalidRecipeException::at("steps[{$i}].{$step->resultPath($k)}.item", "'{$alias}' is already the result of steps[{$producedBy[$alias]}]");
				}
				$producedBy[$alias] = $i;
			}
		}
		$used = [];
		foreach ($recipe->steps as $i => $step) {
			foreach ($step->resultItems() as $alias) {
				$used[$alias] = true;
			}
			foreach ($step->ways as $w => $way) {
				foreach (Side::cases() as $side) {
					$alias = $way->use($side)?->item;
					if ($alias === null) {
						continue;
					}
					$used[$alias] = true;
					if (isset($producedBy[$alias]) && $producedBy[$alias] >= $i) {
						$problem = ($producedBy[$alias] === $i)
							? "'{$alias}' is the result of this step"
							: "'{$alias}' is only made in steps[{$producedBy[$alias]}]";
						throw InvalidRecipeException::at("steps[{$i}].ways[{$w}].{$side->value}.item", $problem);
					}
				}
			}
		}
		foreach (array_keys($recipe->items) as $alias) {
			if (!isset($used[$alias])) {
				throw InvalidRecipeException::at("items.{$alias}", 'is not used in any step');
			}
		}
		$this->checkWorldRefs($recipe);
	}

	/**
	 * Check that objects and NPCs are no results, and that nothing takes a QL from an NPC
	 *
	 * @throws InvalidRecipeException
	 */
	private function checkWorldRefs(RecipeDefinition $recipe): void {
		$isNpc = static fn (?string $alias): bool => isset($alias) && $recipe->items[$alias] instanceof NpcRef;
		foreach ($recipe->steps as $i => $step) {
			foreach ($step->resultItems() as $k => $result) {
				if (!($recipe->items[$result] instanceof ItemRef)) {
					throw InvalidRecipeException::at("steps[{$i}].{$step->resultPath($k)}.item", "'{$result}' is no item, a result has to be one");
				}
			}
			foreach ($step->ways as $w => $way) {
				$path = "steps[{$i}].ways[{$w}]";
				if ($way->isUse() && !($recipe->items[$way->source->item] instanceof ItemRef)) {
					throw InvalidRecipeException::at("{$path}.use.item", "'{$way->source->item}' is no item, only items can be used on their own");
				}
				foreach ($step->results as $k => $result) {
					if (isset($result->ql) && $isNpc($way->use($result->ql->sameAs)?->item)) {
						throw InvalidRecipeException::at("steps[{$i}].{$step->resultPath($k)}.ql.sameAs", "the {$result->ql->sameAs->value} of {$path} is an NPC, it has no QL");
					}
					if (isset($result->ql) && ($way->use($result->ql->sameAs)->anyQl ?? false)) {
						throw InvalidRecipeException::at("steps[{$i}].{$step->resultPath($k)}.ql.sameAs", "the {$result->ql->sameAs->value} of {$path} has any QL, so it cannot give the result its QL");
					}
					$threshold = $result->ql?->bump?->threshold;
					if ($threshold instanceof QlRule) {
						$of = $threshold->of;
						if ($isNpc($way->use($of)?->item)) {
							throw InvalidRecipeException::at("steps[{$i}].{$step->resultPath($k)}.ql.bump.threshold.of", "the {$of->value} of {$path} is an NPC, it has no QL");
						}
						if ($way->use($of)->anyQl ?? false) {
							throw InvalidRecipeException::at("steps[{$i}].{$step->resultPath($k)}.ql.bump.threshold.of", "the {$of->value} of {$path} has any QL, so it cannot give the bump its QL");
						}
					}
				}
				foreach (Side::cases() as $side) {
					$use = $way->use($side);
					if ($use === null) {
						continue;
					}
					if ($isNpc($use->item) && (isset($use->minQl) || isset($use->maxQl) || $use->anyQl)) {
						throw InvalidRecipeException::at("{$path}.{$side->value}", "'{$use->item}' is an NPC, it has no QL");
					}
					foreach ([$use->minQl, $use->maxQl] as $rule) {
						if ($rule instanceof QlRule && $isNpc($way->use($rule->of)?->item)) {
							throw InvalidRecipeException::at("{$path}.{$side->value}", "a QL rule refers to the {$rule->of->value}, which is an NPC");
						}
					}
				}
				foreach ($way->skills ?? [] as $s => $skill) {
					if (isset($skill->of) && $isNpc($way->use($skill->of)?->item)) {
						throw InvalidRecipeException::at("{$path}.skills[{$s}].of", "the {$skill->of->value} is an NPC, it has no QL");
					}
				}
			}
		}
	}

	/**
	 * An object of the format by its required and, if any, optional fields
	 *
	 * This is the consumer's copy of the parser: a consumer of the export ignores
	 * fields it does not know and goes on ("Unknown fields" in
	 * docs/RecipeFormat.md of Nadybot/Recipes), so keys outside of $required and
	 * $optional are taken out of $obj — they are not read, and a key of a kind of
	 * object another kind has (a `location` on a use, say) cannot sneak into it.
	 * Where $optional is null no fields are of a kind, so none are taken out.
	 * The copy in Nadybot/Recipes rejects the unknown ones instead, so a typo
	 * cannot sneak into the data.
	 *
	 * @param list<string>  $required
	 * @param ?list<string> $optional
	 *
	 * @return array<string,mixed>
	 *
	 * @throws InvalidRecipeException
	 */
	private function object(mixed $data, string $path, array $required=[], ?array $optional=null): array {
		if (!is_object($data)) {
			throw InvalidRecipeException::at($path, 'must be an object');
		}

		/** @var array<string,mixed> */
		$obj = get_object_vars($data);
		foreach ($required as $key) {
			if (!array_key_exists($key, $obj)) {
				throw InvalidRecipeException::at($path, "{$key} is missing");
			}
		}
		if ($optional !== null) {
			return array_intersect_key($obj, array_flip(array_merge($required, $optional)));
		}
		return $obj;
	}

	/**
	 * @return ($allowEmpty is true ? list<mixed> : non-empty-list<mixed>)
	 *
	 * @throws InvalidRecipeException
	 */
	private function list(mixed $data, string $path, bool $allowEmpty=false): array {
		if (!is_array($data) || !array_is_list($data)) {
			throw InvalidRecipeException::at($path, 'must be a list');
		}
		if (!$allowEmpty && count($data) === 0) {
			throw InvalidRecipeException::at($path, 'must not be empty');
		}
		return $data;
	}

	/** @throws InvalidRecipeException */
	private function string(mixed $data, string $path): string {
		if (!is_string($data) || trim($data) === '') {
			throw InvalidRecipeException::at($path, 'must be a non-empty text');
		}
		return $data;
	}

	/** @throws InvalidRecipeException */
	private function id(mixed $data, string $path): int {
		if (!is_int($data) || $data < 1) {
			throw InvalidRecipeException::at($path, 'must be an item ID');
		}
		return $data;
	}

	/**
	 * @return positive-int
	 *
	 * @throws InvalidRecipeException
	 */
	private function recipeId(mixed $data, string $path): int {
		if (!is_int($data) || $data < 1) {
			throw InvalidRecipeException::at($path, 'must be a recipe ID');
		}
		return $data;
	}

	/** @throws InvalidRecipeException */
	private function ql(mixed $data, string $path): int {
		if (!is_int($data) || $data < 1) {
			throw InvalidRecipeException::at($path, 'must be a QL of 1 or more');
		}
		return $data;
	}

	/** @throws InvalidRecipeException */
	private function level(mixed $data, string $path): int {
		if (!is_int($data) || $data < 1) {
			throw InvalidRecipeException::at($path, 'must be a level of 1 or more');
		}
		return $data;
	}

	/** @throws InvalidRecipeException */
	private function coordinate(mixed $data, string $path): int {
		if (!is_int($data) || $data < 0) {
			throw InvalidRecipeException::at($path, 'must be a whole number of 0 or more');
		}
		return $data;
	}

	/** @throws InvalidRecipeException */
	private function factor(mixed $data, string $path): float {
		if ((!is_int($data) && !is_float($data)) || $data <= 0) {
			throw InvalidRecipeException::at($path, 'must be a number above 0');
		}
		return (float)$data;
	}

	/** @throws InvalidRecipeException */
	/**
	 * "source" or "target"; in a way that uses one item on its own only "use", which is its source
	 *
	 * @throws InvalidRecipeException
	 */
	private function side(mixed $data, string $path, bool $isUse=false): Side {
		if ($isUse) {
			if ($data !== 'use') {
				throw InvalidRecipeException::at($path, 'must be "use" for an item used on its own');
			}
			return Side::Source;
		}
		$side = is_string($data) ? Side::tryFrom($data) : null;
		if ($side === null) {
			throw InvalidRecipeException::at($path, 'must be "source" or "target"');
		}
		return $side;
	}

	/**
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function alias(mixed $data, string $path, array $items): string {
		if (!is_string($data) || !isset($items[$data])) {
			$shown = is_string($data) ? "'{$data}'" : 'it';
			throw InvalidRecipeException::at($path, "{$shown} is not an alias from items");
		}
		return $data;
	}

	/**
	 * Notes are AoXML: they have to parse without a single warning
	 *
	 * @throws InvalidRecipeException
	 */
	private function notes(mixed $data, string $path): string {
		$notes = $this->string($data, $path);
		$logger = new class () extends AbstractLogger {
			/** @param list<string> $messages */
			public function __construct(public array $messages=[]) {
			}

			/** @param array<mixed> $context */
			public function log(mixed $level, string|Stringable $message, array $context=[]): void {
				$this->messages[] = (string)$message;
			}
		};
		(new AoXmlParser(WidgetRegistry::withBuiltins(), $logger))->parse($notes);
		if (count($logger->messages) > 0) {
			throw InvalidRecipeException::at($path, 'invalid AoXML: ' . implode('; ', $logger->messages));
		}
		return $notes;
	}
}
