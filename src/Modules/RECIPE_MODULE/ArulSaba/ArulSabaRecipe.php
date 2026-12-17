<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\ArulSaba;

use InvalidArgumentException;
use Nadybot\Core\Types\Skill;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	ItemRef,
	ItemUse,
	QlRule,
	RecipeDefinition,
	ResultQl,
	Side,
	SkillRequirement,
	Step,
	StepResult,
	Way,
};

/**
 * The recipe of a Bracelet of Arul Saba with a number of gems, for one wrist,
 * as docs/RecipeDisplay.md, section 8, says
 *
 * The bracelet is balanced, gets one Bracelet Circuitry per gem, its silver
 * coating, and then its gems, one after another. The steps that make the
 * circuitry run once per gem, Liquid Silver once more for the coating. The
 * Nano Circuitry Wire of the two steps that use it has two aliases: each step
 * needs its own lowest QL, which the Ingredients show apart.
 */
final class ArulSabaRecipe {
	/** The most gems a bracelet can get */
	public const int MAX_GEMS = 5;

	/** The skills (Mechanical Engineering, Electrical Engineering) to add the gem of each grade, Arbiter Gem first */
	/** @var list<array{int,int}> */
	public const array GEM_SKILLS = [[288, 306], [528, 563], [937, 1_035], [1_665, 1_775], [2_100, 2_270]];

	/** The Unbalanced Bracelet Blueprints for a number of gems (0: the lesser bracelet): low ID, high ID and QL */
	/** @var list<array{int,int,int}> */
	public const array BLUEPRINTS = [
		[150_871, 150_870, 80],
		[150_871, 150_870, 80],
		[150_870, 150_869, 110],
		[150_869, 150_867, 150],
		[150_867, 150_868, 180],
		[150_867, 150_868, 200],
	];

	/** The Balanced Bracelet Blueprints for a number of gems, by side */
	/** @var array<string,list<int>> */
	public const array BALANCED = [
		'left' => [150_860, 150_860, 150_866, 150_865, 150_863, 150_864],
		'right' => [150_862, 150_862, 150_861, 150_859, 150_858, 150_857],
	];

	/** The Unfinished Bracelets of Arul Saba for a number of gems, by side: one per Bracelet Circuitry added */
	/** @var array<string,list<list<int>>> */
	public const array UNFINISHED = [
		'left' => [
			[150_846],
			[150_846],
			[150_836, 150_847],
			[150_834, 150_832, 150_844],
			[150_821, 150_828, 150_825, 150_840],
			[150_835, 150_830, 150_827, 150_824, 150_845],
		],
		'right' => [
			[150_843],
			[150_843],
			[150_833, 150_841],
			[150_820, 150_818, 150_842],
			[150_831, 150_829, 150_826, 150_837],
			[150_817, 150_819, 150_823, 150_822, 150_838],
		],
	];

	/** The Bracelets of Arul Saba with their silver coating and no gem yet, for a number of gems, by side */
	/** @var array<string,list<int>> */
	public const array COATED = [
		'left' => [150_855, 150_855, 150_839, 150_854, 150_852, 150_853],
		'right' => [150_856, 150_856, 150_851, 150_848, 150_849, 150_850],
	];

	/** @var array<string,int> */
	public const array BALANCE_ADJUSTER = ['left' => 150_910, 'right' => 150_911];
	public const int FURNACE = 150_930;
	public const int SCREWDRIVER = 150_922;

	/** The share of the QL of the bracelet that circuitry and Liquid Silver need at least */
	public const float BRACELET_SHARE = 0.7;

	/**
	 * @param string        $name     The name of the finished bracelet
	 * @param int           $gems     The number of gems, 0 to MAX_GEMS; 0 is the lesser bracelet with one gem
	 * @param list<ItemRef> $gemItems The gems, in the order they are added
	 * @param list<ItemRef> $results  The bracelet after each gem, in the same order
	 *
	 * @throws InvalidArgumentException if the number of gems is out of range, or there are not as many gems and results as the bracelet gets
	 */
	public static function of(string $name, int $gems, BraceletSide $side, array $gemItems, array $results): RecipeDefinition {
		if ($gems < 0 || $gems > self::MAX_GEMS) {
			throw new InvalidArgumentException('A bracelet has 0 to ' . self::MAX_GEMS . " gems, not {$gems}");
		}
		$count = max(1, $gems);
		if (count($gemItems) !== $count || count($results) !== $count) {
			throw new InvalidArgumentException("A bracelet with {$count} gems needs {$count} gems and {$count} results");
		}
		$single = static fn (int $id, int $ql): ItemRef => new ItemRef($id, $id, ql: $ql);
		$all = static fn (int $lowId, int $highId, int $maxQl=250): ItemRef => new ItemRef($lowId, $highId, minQl: 1, maxQl: $maxQl);
		$target = static fn (Skill $skill, float $factor): SkillRequirement => new SkillRequirement($skill, factor: $factor, of: Side::Target);
		$share = static fn (float $factor): QlRule => new QlRule($factor, Side::Target);
		[$lowId, $highId, $ql] = self::BLUEPRINTS[$gems];

		$items = [
			'adjuster' => $single(self::BALANCE_ADJUSTER[$side->value], 10),
			'blueprints' => new ItemRef($lowId, $highId, ql: $ql),
			'balanced' => $single(self::BALANCED[$side->value][$gems], $ql),
			'ingot' => $all(150_914, 150_912),
			'furnace' => $single(self::FURNACE, 10),
			'liquid' => $all(150_913, 150_915),
			'machine' => $all(150_916, 150_917, 200),
			'filigree-wire' => $all(150_933, 150_932),
			'wire' => $all(150_918, 150_919),
			'sensor-wire' => $all(150_918, 150_919),
			'circuitry-wire' => $all(150_921, 150_920),
			'screwdriver' => $single(self::SCREWDRIVER, 10),
			'junk' => $all(42_620, 42_619, 400),
			'sensor' => $all(150_923, 150_924),
			'interfaced' => $all(150_926, 150_925),
			'circuitry' => $all(150_928, 150_927),
		];
		$steps = [
			self::step(new ItemUse('adjuster', true), new ItemUse('blueprints', true), new StepResult('balanced'), [
				$target(Skill::MechEngi, 3),
				$target(Skill::ElecEngi, 3.2),
			]),
			self::step(new ItemUse('ingot', true), new ItemUse('furnace', false), new StepResult('liquid', new ResultQl(Side::Source)), [
				new SkillRequirement(Skill::MechEngi, factor: 3, of: Side::Source),
			]),
			self::step(new ItemUse('machine', false, minQl: $share(0.3)), new ItemUse('liquid', true), new StepResult('filigree-wire', new ResultQl(Side::Target)), [
				$target(Skill::MechEngi, 4.5),
			]),
			self::step(new ItemUse('wire', true, minQl: $share(0.5)), new ItemUse('filigree-wire', true), new StepResult('circuitry-wire', new ResultQl(Side::Target)), [
				$target(Skill::MechEngi, 4),
				$target(Skill::Agility, 1.7),
			]),
			self::step(new ItemUse('screwdriver', false), new ItemUse('junk', true), new StepResult('sensor', new ResultQl(Side::Target)), []),
			self::step(new ItemUse('sensor-wire', true, minQl: $share(0.5)), new ItemUse('sensor', true), new StepResult('interfaced', new ResultQl(Side::Target)), [
				$target(Skill::MechEngi, 3.5),
				$target(Skill::ElecEngi, 4.25),
			]),
			self::step(new ItemUse('interfaced', true, minQl: $share(0.75)), new ItemUse('circuitry-wire', true), new StepResult('circuitry', new ResultQl(Side::Target)), [
				$target(Skill::MechEngi, 4.25),
				$target(Skill::ElecEngi, 4.8),
				$target(Skill::Agility, 1.8),
			]),
		];
		$bracelet = 'balanced';
		foreach (self::UNFINISHED[$side->value][$gems] as $i => $id) {
			$alias = 'unfinished-' . ($i + 1);
			$items[$alias] = $single($id, $ql);
			$steps[] = self::step(new ItemUse('circuitry', true, minQl: $share(self::BRACELET_SHARE)), new ItemUse($bracelet, true), new StepResult($alias), [
				$target(Skill::MechEngi, 4),
				$target(Skill::ElecEngi, 4.2),
			]);
			$bracelet = $alias;
		}
		$items['coated'] = $single(self::COATED[$side->value][$gems], $ql);
		$steps[] = self::step(new ItemUse('liquid', true, minQl: $share(self::BRACELET_SHARE)), new ItemUse($bracelet, true), new StepResult('coated'), []);
		$bracelet = 'coated';
		foreach (array_slice(self::GEM_SKILLS, 0, $count) as $i => [$me, $ee]) {
			$items['gem-' . ($i + 1)] = $gemItems[$i];
			$items['bracelet-' . ($i + 1)] = $results[$i];
			$steps[] = self::step(new ItemUse('gem-' . ($i + 1), true), new ItemUse($bracelet, true), new StepResult('bracelet-' . ($i + 1)), [
				new SkillRequirement(Skill::MechEngi, value: $me),
				new SkillRequirement(Skill::ElecEngi, value: $ee),
			]);
			$bracelet = 'bracelet-' . ($i + 1);
		}
		return new RecipeDefinition(name: $name, items: $items, steps: $steps);
	}

	/** @param list<SkillRequirement> $skills */
	private static function step(ItemUse $source, ItemUse $target, StepResult $result, array $skills): Step {
		return new Step(results: [$result], ways: [new Way($source, $target, $skills)]);
	}
}
