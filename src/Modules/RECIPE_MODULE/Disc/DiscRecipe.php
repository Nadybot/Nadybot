<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Disc;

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
 * The recipe of building the Nano Crystal of one Instruction Disc
 *
 * Nanos are built in one of two ways: most in the standard process, with the
 * items of the school of their nano; a few, whose disc asks for a Prepared
 * Program Crystal of no school, in the alternative process. Both are part of the
 * bot and not of the recipe data, which only has meta recipes that point to
 * !discrecipe.
 */
final class DiscRecipe {
	/** The highest QL of the tools and materials, all of which start at QL 1 */
	private const int MAX_QL = 255;

	/**
	 * The standard process, with the Symbol Library and the Crystal Reflection Pattern of a school
	 *
	 * @param string  $name              The name of the recipe
	 * @param ItemRef $disc              The Instruction Disc
	 * @param ItemRef $library           The Symbol Library of the nano's school
	 * @param ItemRef $algorithm         The Compiled Algorithm the disc gives
	 * @param ItemRef $programmedEmitter The Programmed Photon Particle Emitter the algorithm gives
	 * @param ItemRef $pattern           The Crystal Reflection Pattern of the nano's school
	 * @param ItemRef $preparedCrystal   The Prepared Program Crystal of the nano's school
	 * @param ItemRef $nanoCrystal       The Nano Crystal to build
	 * @param ?string $notes             AoXML
	 */
	public static function standard(
		string $name,
		ItemRef $disc,
		ItemRef $library,
		ItemRef $algorithm,
		ItemRef $programmedEmitter,
		ItemRef $pattern,
		ItemRef $preparedCrystal,
		ItemRef $nanoCrystal,
		?string $notes=null,
	): RecipeDefinition {
		return new RecipeDefinition(
			name: $name,
			items: [
				'disc' => $disc,
				'library' => $library,
				'algorithm' => $algorithm,
				'programmed-emitter' => $programmedEmitter,
				'pattern' => $pattern,
				'prepared-crystal' => $preparedCrystal,
				'nano-crystal' => $nanoCrystal,
				...self::materials(),
			],
			steps: [
				self::step(
					self::atLeast('library', 0.25),
					'disc',
					'algorithm',
					[self::skill(Skill::NanoProgramming, 4), self::skill(Skill::CL, 4)],
				),
				self::step(
					self::atLeast('emitter', 0.5),
					'algorithm',
					'programmed-emitter',
					[self::skill(Skill::NanoProgramming, 4.25)],
				),
				...self::programCrystalSteps(),
				self::step(
					self::atLeast('pattern', 0.25),
					'program-crystal',
					'prepared-crystal',
					[self::skill(Skill::ElecEngi, 4.5), self::skill(Skill::QuantumFT, 4.5)],
				),
				self::step(
					self::atLeast('prepared-crystal', 1),
					'programmed-emitter',
					'nano-crystal',
					[self::skill(Skill::MechEngi, 4.5), self::skill(Skill::NanoProgramming, 4.7)],
				),
			],
			notes: $notes,
		);
	}

	/**
	 * The alternative process, without Symbol Library and Crystal Reflection Pattern
	 *
	 * @param string  $name            The name of the recipe
	 * @param ItemRef $disc            The Instruction Disc
	 * @param ItemRef $preparedCrystal The Prepared Program Crystal of no school
	 * @param ItemRef $nanoCrystal     The Nano Crystal to build, which keeps its own QL
	 * @param ?string $notes           AoXML
	 */
	public static function alternative(
		string $name,
		ItemRef $disc,
		ItemRef $preparedCrystal,
		ItemRef $nanoCrystal,
		?string $notes=null,
	): RecipeDefinition {
		return new RecipeDefinition(
			name: $name,
			items: [
				'disc' => $disc,
				'prepared-crystal' => $preparedCrystal,
				'nano-crystal' => $nanoCrystal,
				...self::materials(),
			],
			steps: [
				...self::programCrystalSteps(),
				self::step(
					self::atLeast('emitter', 0.5),
					'program-crystal',
					'prepared-crystal',
					[self::skill(Skill::NanoProgramming, 4.25)],
				),
				self::step(
					self::atLeast('prepared-crystal', 1),
					'disc',
					'nano-crystal',
					[self::skill(Skill::NanoProgramming, 4), self::skill(Skill::CL, 4)],
					sameQl: false,
				),
			],
			notes: $notes,
		);
	}

	/**
	 * The items that are the same for every disc
	 *
	 * @return non-empty-array<string,ItemRef> by alias
	 */
	private static function materials(): array {
		$all = static fn (int $lowId, int $highId): ItemRef => new ItemRef($lowId, $highId, minQl: 1, maxQl: self::MAX_QL);
		return [
			'emitter' => $all(144_788, 149_863),
			'rock' => $all(150_274, 150_273),
			'extractor' => $all(150_281, 150_276),
			'ore' => $all(144_770, 144_767),
			'separator' => $all(144_785, 149_814),
			'carbon-crystal' => $all(144_800, 144_799),
			'displacer' => $all(144_784, 149_818),
			'program-crystal' => $all(144_801, 144_802),
		];
	}

	/**
	 * From the Carbonrich Rock to the Program Crystal, the same in both processes
	 *
	 * @return non-empty-list<Step>
	 */
	private static function programCrystalSteps(): array {
		return [
			self::step(
				self::atLeast('extractor', 0.25, consumed: false),
				'rock',
				'ore',
				[self::skill(Skill::MechEngi, 3)],
			),
			self::step(
				self::atLeast('separator', 0.5, consumed: false),
				'ore',
				'carbon-crystal',
				[self::skill(Skill::MechEngi, 3.75), self::skill(Skill::ElecEngi, 3.75)],
			),
			self::step(
				self::atLeast('displacer', 0.5, consumed: false),
				'carbon-crystal',
				'program-crystal',
				[self::skill(Skill::MechEngi, 4.25), self::skill(Skill::QuantumFT, 4.25)],
			),
		];
	}

	/** A source that needs at least $share of the QL of the target */
	private static function atLeast(string $item, float $share, bool $consumed=true): ItemUse {
		return new ItemUse($item, $consumed, minQl: new QlRule($share, Side::Target));
	}

	/** A skill of $factor × the QL of the target */
	private static function skill(Skill $skill, float $factor): SkillRequirement {
		return new SkillRequirement($skill, factor: $factor, of: Side::Target);
	}

	/**
	 * A step that uses up its target
	 *
	 * @param list<SkillRequirement> $skills
	 * @param bool                   $sameQl Whether the result is made in the QL of the target
	 */
	private static function step(ItemUse $source, string $target, string $result, array $skills, bool $sameQl=true): Step {
		return new Step(
			results: [new StepResult($result, $sameQl ? new ResultQl(Side::Target) : null)],
			ways: [new Way($source, new ItemUse($target, true), $skills)],
		);
	}
}
