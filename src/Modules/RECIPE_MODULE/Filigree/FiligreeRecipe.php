<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Filigree;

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
 * The recipe of a Filigree Ring of one metal set with a Perfectly Cut gem, as
 * the ways of docs/RecipeDisplay.md, G1: cut, wire, ring and set, in this order
 */
final class FiligreeRecipe {
	/** The index of each way among the steps of the recipe */
	public const int CUT = 0;
	public const int WIRE = 1;
	public const int RING = 2;
	public const int SET = 3;

	/** The alias of the Perfectly Cut gem, whose known QL is the QL the gem has to be cut in */
	public const string CUT_GEM = 'cut';

	/**
	 * @param string  $gem    The name of the gem
	 * @param ItemRef $stone  The gem, with the QL range of its id-pairs
	 * @param ItemRef $cut    The Perfectly Cut gem, with the QL range of its id-pairs
	 * @param ItemRef $result The ring of the metal set with the gem
	 */
	public static function of(FiligreeMetal $metal, string $gem, ItemRef $stone, ItemRef $cut, ItemRef $result): RecipeDefinition {
		$all = static fn (int $lowId, int $highId): ItemRef => new ItemRef($lowId, $highId, minQl: 1, maxQl: Filigree::MAX_QL);
		$target = static fn (Skill $skill, float $factor): SkillRequirement => new SkillRequirement($skill, factor: $factor, of: Side::Target);
		$source = static fn (Skill $skill, float $factor): SkillRequirement => new SkillRequirement($skill, factor: $factor, of: Side::Source);
		return new RecipeDefinition(
			name: $metal->value . " Filigree Ring set with a Perfectly Cut {$gem}",
			items: [
				'cutter' => new ItemRef(Filigree::GEM_CUTTER, Filigree::GEM_CUTTER, ql: 10),
				'gem' => $stone,
				self::CUT_GEM => $cut,
				'machine' => new ItemRef(Filigree::WIRE_MACHINE[0], Filigree::WIRE_MACHINE[1], minQl: 1, maxQl: 200),
				'liquid' => $all(...$metal->liquid()),
				'wire' => $all(...$metal->wire()),
				'template' => new ItemRef(Filigree::RING_TEMPLATE, Filigree::RING_TEMPLATE, ql: 10),
				'ring' => $all(...$metal->ring()),
				'result' => $result,
			],
			steps: [
				self::step(
					new ItemUse('cutter', false),
					new ItemUse('gem', true),
					new StepResult(self::CUT_GEM, new ResultQl(Side::Target)),
					[$target(Skill::MechEngi, Filigree::CUT_ME), $target(Skill::Agility, Filigree::CUT_AGI)],
				),
				self::step(
					new ItemUse('machine', false, minQl: new QlRule(Filigree::MACHINE_SHARE, Side::Target)),
					new ItemUse('liquid', true),
					new StepResult('wire', new ResultQl(Side::Target)),
					[$target(Skill::MechEngi, $metal->wireMe())],
				),
				self::step(
					new ItemUse('template', true),
					new ItemUse('wire', true),
					new StepResult('ring', new ResultQl(Side::Target)),
					[$target(Skill::MechEngi, $metal->ringMe()), $target(Skill::Agility, $metal->ringAgi())],
				),
				self::step(
					new ItemUse('ring', true),
					new ItemUse(self::CUT_GEM, true, minQl: new QlRule($metal->gemShare(), Side::Source)),
					new StepResult('result', new ResultQl(Side::Source)),
					[$source(Skill::MechEngi, $metal->setMe()), $source(Skill::Agility, $metal->setAgi())],
				),
			],
		);
	}

	/** @param list<SkillRequirement> $skills */
	private static function step(ItemUse $source, ItemUse $target, StepResult $result, array $skills): Step {
		return new Step(results: [$result], ways: [new Way($source, $target, $skills)]);
	}
}
