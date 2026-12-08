<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Widget\WidgetRegistry;
use JsonException;
use Nadybot\Core\Safe;
use Nadybot\Core\Types\Skill;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Reads a recipe in the presentation-neutral JSON format (docs/RecipeFormat.md)
 *
 * Everything that can be checked without the item database is checked here;
 * the items themselves are checked by RecipeItemChecker.
 */
final class RecipeParser {
	private const ALIAS_PATTERN = '/^[A-Za-z0-9_-]+$/';

	/**
	 * Read a recipe, or a meta recipe if the file has neither items nor steps
	 *
	 * @throws InvalidRecipeException
	 */
	public function parse(string $json): RecipeDefinition|MetaRecipeDefinition {
		try {
			$data = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw InvalidRecipeException::at('', 'invalid JSON: ' . $e->getMessage(), $e);
		}
		if (is_object($data) && !property_exists($data, 'items') && !property_exists($data, 'steps')) {
			return $this->readMeta($data);
		}
		$recipe = $this->readRecipe($data);
		$this->checkSteps($recipe);
		return $recipe;
	}

	/**
	 * Read a recipe that has to have items and steps
	 *
	 * @throws InvalidRecipeException
	 */
	public function parseRecipe(string $json): RecipeDefinition {
		$recipe = $this->parse($json);
		if (!($recipe instanceof RecipeDefinition)) {
			throw InvalidRecipeException::at('', 'items is missing');
		}
		return $recipe;
	}

	/** @throws InvalidRecipeException */
	private function readMeta(object $data): MetaRecipeDefinition {
		$obj = $this->object($data, '', required: ['name'], optional: ['$schema', 'author', 'notes', 'partOf']);
		return new MetaRecipeDefinition(
			name: $this->string($obj['name'], 'name'),
			author: isset($obj['author']) ? $this->string($obj['author'], 'author') : null,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], 'notes') : null,
			partOf: isset($obj['partOf']) ? $this->recipeId($obj['partOf'], 'partOf') : null,
		);
	}

	/** @throws InvalidRecipeException */
	private function readRecipe(mixed $data): RecipeDefinition {
		$obj = $this->object($data, '', required: ['name', 'items', 'steps'], optional: ['$schema', 'author', 'notes', 'partOf']);
		$itemsObj = $this->object($obj['items'], 'items');
		$items = [];
		foreach ($itemsObj as $alias => $item) {
			if (!Safe::pregMatches(self::ALIAS_PATTERN, $alias)) {
				throw InvalidRecipeException::at("items.{$alias}", 'an alias consists of letters, digits, _ and - only');
			}
			$items[$alias] = $this->readItemRef($item, "items.{$alias}");
		}
		if ($items === []) {
			throw InvalidRecipeException::at('items', 'a recipe needs at least one item');
		}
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

	/** @throws InvalidRecipeException */
	private function readItemRef(mixed $data, string $path): ItemRef {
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

	/**
	 * @param array<string,ItemRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readStep(mixed $data, string $path, array $items): Step {
		$obj = $this->object($data, $path, required: ['result', 'ways'], optional: ['notes', 'times']);
		$times = 1;
		if (isset($obj['times'])) {
			if (!is_int($obj['times']) || $obj['times'] < 2) {
				throw InvalidRecipeException::at("{$path}.times", 'must be a whole number of 2 or more');
			}
			$times = $obj['times'];
		}
		$ways = $this->list($obj['ways'], "{$path}.ways");
		$ways = array_map(
			fn (int $i): Way => $this->readWay($ways[$i], "{$path}.ways[{$i}]", $items),
			array_keys($ways),
		);
		return new Step(
			result: $this->readResult($obj['result'], "{$path}.result", $items),
			ways: $ways,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], "{$path}.notes") : null,
			times: $times,
		);
	}

	/**
	 * @param array<string,ItemRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readResult(mixed $data, string $path, array $items): StepResult {
		$obj = $this->object($data, $path, required: ['item'], optional: ['ql']);
		$ql = null;
		if (isset($obj['ql'])) {
			$qlObj = $this->object($obj['ql'], "{$path}.ql", required: ['sameAs']);
			$ql = new ResultQl($this->side($qlObj['sameAs'], "{$path}.ql.sameAs"));
		}
		return new StepResult(
			item: $this->alias($obj['item'], "{$path}.item", $items),
			ql: $ql,
		);
	}

	/**
	 * @param array<string,ItemRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readWay(mixed $data, string $path, array $items): Way {
		$obj = $this->object($data, $path, required: ['source', 'target'], optional: ['skills', 'notes']);
		$skills = null;
		if (array_key_exists('skills', $obj)) {
			$skills = [];
			foreach ($this->list($obj['skills'], "{$path}.skills", allowEmpty: true) as $i => $skill) {
				$skills[] = $this->readSkill($skill, "{$path}.skills[{$i}]");
			}
		}
		return new Way(
			source: $this->readUse($obj['source'], "{$path}.source", Side::Source, $items),
			target: $this->readUse($obj['target'], "{$path}.target", Side::Target, $items),
			skills: $skills,
			notes: isset($obj['notes']) ? $this->notes($obj['notes'], "{$path}.notes") : null,
		);
	}

	/**
	 * @param array<string,ItemRef> $items
	 *
	 * @throws InvalidRecipeException
	 */
	private function readUse(mixed $data, string $path, Side $side, array $items): ItemUse {
		$obj = $this->object($data, $path, required: ['item', 'consumed'], optional: ['minQl', 'maxQl']);
		if (!is_bool($obj['consumed'])) {
			throw InvalidRecipeException::at("{$path}.consumed", 'must be true or false');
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
		);
	}

	/** @throws InvalidRecipeException */
	private function useQl(mixed $data, string $path, Side $side): int|QlRule {
		if (!is_object($data)) {
			return $this->ql($data, $path);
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
	private function readSkill(mixed $data, string $path): SkillRequirement {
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
			of: $this->side($obj['of'], "{$path}.of"),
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
			$alias = $step->result->item;
			if (isset($producedBy[$alias])) {
				throw InvalidRecipeException::at("steps[{$i}].result.item", "'{$alias}' is already the result of steps[{$producedBy[$alias]}]");
			}
			$producedBy[$alias] = $i;
		}
		$used = [];
		foreach ($recipe->steps as $i => $step) {
			$used[$step->result->item] = true;
			foreach ($step->ways as $w => $way) {
				foreach (Side::cases() as $side) {
					$alias = $way->use($side)->item;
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
	}

	/**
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
			$unknown = array_diff(array_keys($obj), $required, $optional);
			if (count($unknown) > 0) {
				throw InvalidRecipeException::at($path, 'unknown field ' . implode(', ', $unknown));
			}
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
	private function factor(mixed $data, string $path): float {
		if ((!is_int($data) && !is_float($data)) || $data <= 0) {
			throw InvalidRecipeException::at($path, 'must be a number above 0');
		}
		return (float)$data;
	}

	/** @throws InvalidRecipeException */
	private function side(mixed $data, string $path): Side {
		$side = is_string($data) ? Side::tryFrom($data) : null;
		if ($side === null) {
			throw InvalidRecipeException::at($path, 'must be "source" or "target"');
		}
		return $side;
	}

	/**
	 * @param array<string,ItemRef> $items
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
			/** @var list<string> */
			public array $messages = [];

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
