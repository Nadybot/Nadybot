<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\ArulSaba;

use InvalidArgumentException;
use Nadybot\Core\Types\Skill;
use Nadybot\Modules\RECIPE_MODULE\Format\{
	ItemRef,
	ItemUse,
	QlRule,
	RecipeDefinition,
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
 * The bracelet is balanced, gets one Bracelet Circuitry per gem (the first into
 * the blueprints, the others in one step done once per further gem, so only the
 * first and the last Unfinished Bracelet show), its silver coating, and then its
 * gems, one after another. The Bracelet Circuitry and the
 * Liquid Silver of the coating are ingredients made with recipes of their own
 * (CIRCUITRY_RECIPE and recipe 1337), which the Ingredients link.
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

	/** The Balanced Bracelet Blueprints for a number of gems, by side, as their descriptions in the game say */
	/** @var array<string,list<int>> */
	public const array BALANCED = [
		'left' => [150_860, 150_860, 150_866, 150_865, 150_863, 150_864],
		'right' => [150_862, 150_862, 150_861, 150_859, 150_858, 150_857],
	];

	/**
	 * The Unfinished Bracelets of Arul Saba for a number of gems, by side: one per Bracelet
	 * Circuitry added; the recipe shows the first and the last. The last of each list has
	 * all its circuitry and fits one wrist only
	 * (slot 4096 left, 1024 right, like the finished bracelets); the ones before are the same
	 * for both wrists in the game, two of each, and follow the bot's old mapping.
	 */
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

	/** The recipe that makes one Bracelet Circuitry */
	public const int CIRCUITRY_RECIPE = 1_703;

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
			'circuitry' => $all(150_928, 150_927),
			'liquid' => $all(150_913, 150_915),
		];
		$steps = [
			self::step(new ItemUse('adjuster', true), new ItemUse('blueprints', true), new StepResult('balanced'), [
				$target(Skill::MechEngi, 3),
				$target(Skill::ElecEngi, 3.2),
			]),
		];
		$unfinished = self::UNFINISHED[$side->value][$gems];
		$items['unfinished-1'] = $single($unfinished[0], $ql);
		$steps[] = self::step(new ItemUse('circuitry', true, minQl: $share(self::BRACELET_SHARE)), new ItemUse('balanced', true), new StepResult('unfinished-1'), [
			$target(Skill::MechEngi, 4),
			$target(Skill::ElecEngi, 4.2),
		]);
		$bracelet = 'unfinished-1';
		if ($count > 1) {
			$items['unfinished'] = $single($unfinished[count($unfinished) - 1], $ql);
			$steps[] = self::step(new ItemUse('circuitry', true, minQl: $share(self::BRACELET_SHARE)), new ItemUse('unfinished-1', true), new StepResult('unfinished'), [
				$target(Skill::MechEngi, 4),
				$target(Skill::ElecEngi, 4.2),
			], $count - 1);
			$bracelet = 'unfinished';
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

	/**
	 * @param list<SkillRequirement> $skills
	 * @param positive-int           $times  How often the step is done, a new source on the same target each time
	 */
	private static function step(ItemUse $source, ItemUse $target, StepResult $result, array $skills, int $times=1): Step {
		return new Step(results: [$result], ways: [new Way($source, $target, $skills)], times: $times);
	}
}
