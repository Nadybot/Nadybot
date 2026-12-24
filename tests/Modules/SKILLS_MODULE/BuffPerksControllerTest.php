<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\SKILLS_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\{Profession, Skill};
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\SKILLS_MODULE\{
	BuffPerksController,
	Perk,
	PerkAggregate,
	PerkLevel,
	PerkLevelAction,
};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(BuffPerksController::class)]
class BuffPerksControllerTest extends TestCase {
	#[Test]
	public function perkDetailsAreOneSectionPerLevel(): void {
		$controller = new BuffPerksController();
		$aoxml = self::render($controller->renderPerk(self::perkWithLevels()));
		$this->assertStringContainsString(
			'<window id="window1" title="Details for the perk \'Acrobat\'">',
			$aoxml,
		);
		$this->assertStringContainsString(
			'<h2>Acrobat 1 [<item id="210002" ql="1">details</item>]</h2>',
			$aoxml,
		);
		$this->assertStringContainsString('<dt>Professions</dt><dd>Solitus, Nanomage</dd>', $aoxml);
		$this->assertStringContainsString('<dt>Level</dt><dd>1</dd>', $aoxml);
		$this->assertStringContainsString(
			'<dt>Dodge Ranged Attacks</dt><dd>+80</dd>',
			$aoxml,
		);
		$this->assertStringContainsString(
			'<dt>Add Action</dt><dd><item id="300001"',
			$aoxml,
		);
		$this->assertSame(1, substr_count($aoxml, '<h2>'));
		$this->assertSame(0, substr_count($aoxml, '<pagebreak/>'));
		$this->assertStringNotContainsString('unit=""', $aoxml);
	}

	#[Test]
	public function perkLevelsAreSeparatedByPagebreaks(): void {
		$perk = self::perkWithLevels();
		$level2 = new PerkLevel(
			perk_id: $perk->id,
			perk_level: 2,
			required_level: 10,
			aoid: 210_003,
		);
		$level2->professions = ['All'];
		$perk->levels[2] = $level2;
		$controller = new BuffPerksController();
		$aoxml = self::render($controller->renderPerk($perk));
		$this->assertSame(2, substr_count($aoxml, '<h2>'));
		$this->assertSame(1, substr_count($aoxml, '<pagebreak/>'));
	}

	#[Test]
	public function theScalingActionCarriesItsNote(): void {
		$perk = self::perkWithLevels();
		$perk->levels[1]->action->scaling = true;
		$controller = new BuffPerksController();
		$aoxml = self::render($controller->renderPerk($perk));
		$this->assertStringContainsString('<dd note="(scaling)">', $aoxml);
	}

	#[Test]
	public function anAggregatedPerkIsARowWithItsSubLinesIndented(): void {
		$aggregate = new PerkAggregate(
			name: 'Mountaineer',
			professions: ['Nad'],
			description: "Adds 80 to Strength\nRequires level 100",
			expansion: 'ai',
			max_level: 5,
			buffs: [Skill::Strength->value => 80],
		);
		$controller = new BuffPerksController();
		$blocks = $controller->renderPerkEntry($aggregate);
		$this->assertCount(2, $blocks);
		$aoxml = self::render(...$blocks) ?: '';
		$this->assertMatchesRegularExpression(
			'#<aicolor>Mountaineer 5</aicolor> \[<cmd label="details">perks show Mountaineer</cmd>\]#',
			str_replace("\n", '', $aoxml),
		);
		$this->assertStringContainsString('<i>Adds 80 to Strength', $aoxml);
		$this->assertStringContainsString('<dt>Strength</dt><dd>+80</dd>', $aoxml);
	}

	#[Test]
	public function aRedactedPerkUsesItsOwnColour(): void {
		$red = new PerkAggregate(
			name: 'Bloodshot Eye',
			professions: ['Shade'],
			expansion: 'sl',
			max_level: 10,
		);
		$controller = new BuffPerksController();
		$blocks = $controller->renderPerkEntry($red);
		$this->assertCount(1, $blocks);
		$aoxml = trim((new AoXmlSerializer())->export(
			B::document(...$blocks),
			new RenderContext(new ArrayPlaceholderProvider([])),
		));
		$this->assertStringContainsString('<slcolor>Bloodshot Eye 10</slcolor>', $aoxml);
	}

	#[Test]
	public function thePerkListTitleCarriesLevelProfessionAndBuff(): void {
		$controller = new BuffPerksController();
		$this->assertSame(
			'Perks for a level 220 Enforcer (42)',
			$controller->getPerkListTitle(220, Profession::Enforcer, null, 42),
		);
		$this->assertSame(
			'Perks for a level 220 Enforcer buffing Strength (3)',
			$controller->getPerkListTitle(220, Profession::Enforcer, Skill::Strength, 3),
		);
	}

	private static function actionAodb(): AODBEntry {
		return new AODBEntry(
			lowid: 300_001,
			highid: 300_001,
			lowql: 1,
			highql: 300,
			name: 'Dance of Fools',
			icon: 15_000,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Misc,
			froob_friendly: true,
			properties: 0,
		);
	}

	private static function perkWithLevels(): Perk {
		$perk = new Perk(name: 'Acrobat', expansion: 'sl');
		$level = new PerkLevel(
			perk_id: $perk->id,
			perk_level: 1,
			required_level: 1,
			aoid: 210_002,
		);
		$level->professions = ['Solitus', 'Nanomage'];
		$level->buffs = [Skill::DodgeRng->value => 80];
		$level->action = new PerkLevelAction(
			perk_level: 1,
			action_id: 300_001,
			perk_level_id: $level->id,
			scaling: false,
			aodb: self::actionAodb(),
		);
		$perk->levels = [1 => $level];
		return $perk;
	}

	private static function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
