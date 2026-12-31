<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use function Safe\{preg_match_all, preg_replace};
use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\WindowBuilder;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Widget\WidgetRegistry;
use Nadybot\Modules\RECIPE_MODULE\Display\{ItemDisplay, MarkStyle, RecipeDisplay, SkillsDisplay, StepLayout};
use Nadybot\Modules\RECIPE_MODULE\Format\{MetaRecipeDefinition, QlResolver, RecipeParser};
use Nadybot\Modules\RECIPE_MODULE\{Recipe, RecipeRenderer};
use PHPUnit\Framework\Attributes\{CoversClass, Test, TestDox};

use PHPUnit\Framework\TestCase;

/**
 * The rules of src/Modules/RECIPE_MODULE/docs/RecipeDisplay.md, one test per rule,
 * named after its ID
 *
 * The tests check the AoXML the renderer builds. Paragraphs have no tags of their
 * own there: they are separated by an empty line, and a <br/> is a line break.
 */
#[CoversClass(RecipeRenderer::class)]
class RecipeDisplayTest extends TestCase {
	/** The items the test recipes use, by alias; the item database is fixtures/display/items.json */
	private const ITEMS = [
		'tool' => ['lowId' => 150_922, 'highId' => 150_922, 'ql' => 10],
		'chip' => ['lowId' => 136_622, 'highId' => 136_623, 'minQl' => 1, 'maxQl' => 200],
		'fragment' => ['lowId' => 136_624, 'highId' => 136_625, 'minQl' => 1, 'maxQl' => 200],
		'pistol' => ['lowId' => 165_168, 'highId' => 165_168, 'ql' => 200],
		'iapu' => ['lowId' => 257_959, 'highId' => 257_959, 'ql' => 250],
		'lowrecoil' => ['lowId' => 257_109, 'highId' => 257_109, 'ql' => 300],
		'blaster' => ['lowId' => 214_187, 'highId' => 214_188, 'minQl' => 100, 'maxQl' => 300],
		'glyph' => ['lowId' => 152_027, 'highId' => 152_028, 'minQl' => 1, 'maxQl' => 300],
		'cannon' => ['lowId' => 153_977, 'highId' => 153_977, 'ql' => 80],
		'disruptor' => ['lowId' => 202_280, 'highId' => 202_280, 'ql' => 200],
		'augmented' => ['lowId' => 202_278, 'highId' => 202_278, 'ql' => 80],
		'bound' => ['lowId' => 300_001, 'highId' => 300_002, 'minQl' => 1, 'maxQl' => 300],
		'freed' => ['lowId' => 300_003, 'highId' => 300_004, 'minQl' => 1, 'maxQl' => 300],
		'crystal' => ['lowId' => 116_804, 'highId' => 116_804, 'ql' => 179],
		'liquid' => ['lowId' => 164_953, 'highId' => 164_954, 'minQl' => 1, 'maxQl' => 200],
		'missing' => ['lowId' => 100_001, 'highId' => 100_001, 'ql' => 1],
		'tower' => ['object' => 'Control Tower', 'minQl' => 1, 'maxQl' => 300, 'notes' => 'Any side works.'],
		'monitor' => ['object' => 'Chimera Monitor', 'location' => ['pfId' => 4_005, 'x' => 1_328, 'y' => 583]],
		'altar' => ['object' => 'Altar', 'location' => ['pfId' => 4_005]],
		'defender' => ['npc' => 'Defender of the Three', 'minLevel' => 50, 'location' => 'Temple of the Three Winds'],
		'guard' => ['npc' => 'Guard', 'maxLevel' => 100],
	];

	private const TOOL = '<item id="150922" ql="10">Screwdriver</item>';
	private const PISTOL = '<item id="165168" ql="200">Diamondine Kick Pistol</item>';
	private const LOWRECOIL = '<item id="257109" ql="300">Low Recoil Diamondine Kick Pistol</item>';
	private const PLUS = '<strong> + </strong>';
	private const EQUALS = '<strong> = </strong>';

	// ------------------------------------------------------------------
	// 1 Window
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('W1 Without a given QL, the title is "Recipe for {name}"')]
	public function w1TitleWithoutQl(): void {
		$this->assertStringContainsString('<window id="window1" title="Recipe for Test">', self::render(self::basic()));
	}

	#[Test]
	#[TestDox('W2 With a given QL, the title is "Recipe for {name} (QL {ql})"')]
	public function w2TitleWithQl(): void {
		$this->assertStringContainsString('title="Recipe for Test (QL 150)"', self::render(self::glyphFromChip(), 150));
	}

	#[Test]
	#[TestDox('W1 Final results with one single QL give no QL in the title, even with a given QL')]
	public function w1TitleOfASingleQlResult(): void {
		$this->assertStringContainsString('title="Recipe for Test">', self::render(self::crystalFromLiquid(), 179));
	}

	#[Test]
	#[TestDox('Terms Without a given QL, the single QL of the final results is the given QL')]
	public function givenQlOfASingleQlResult(): void {
		$result = self::render(self::crystalFromLiquid());
		$this->assertStringContainsString(self::PLUS . '<item id="164953/164954" ql="179">', $result);
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>358</strong>', $result);
	}

	#[Test]
	#[TestDox('W3 The blocks are Header, Ingredients, You also need, the steps and the Notes, in this order')]
	public function w3BlockOrder(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('pistol')]),
			self::step('crystal', ['source' => self::use('iapu'), 'target' => self::use('lowrecoil'), 'skills' => []]),
			self::step('augmented', ['source' => self::use('crystal'), 'target' => self::use('tower', false), 'skills' => []], resultQl: 'source'),
		], ['notes' => 'Recipe notes.']));
		$this->assertMatchesRegularExpression(
			'#<window[^>]*>\s*<dl>.*?</dl>\s*<section title="Ingredients">.*?</section>\s*<section title="You also need">.*?</section>'
			. '\s*<pagebreak/>\s*<section title="Step 1">.*?</section>\s*<pagebreak/>\s*<section title="Step 2">.*?</section>'
			. '\s*<pagebreak/>\s*<section title="Step 3">.*?</section>\s*<pagebreak/>\s*<section title="Notes">.*?</section>\s*<footer>.*?</footer>\s*</window>#s',
			$result,
		);
	}

	#[Test]
	#[TestDox('W3 Without an object or NPC there is no "You also need", without notes no "Notes"')]
	public function w3OptionalBlocks(): void {
		$result = self::render(self::basic());
		$this->assertStringNotContainsString('<section title="You also need">', $result);
		$this->assertStringNotContainsString('<section title="Notes">', $result);
	}

	#[Test]
	#[TestDox('W4 A pagebreak comes right before every step and the notes, and nowhere else')]
	public function w4Pagebreaks(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('pistol')]),
			self::step('crystal', ['source' => self::use('iapu'), 'target' => self::use('lowrecoil')]),
		], ['notes' => 'Recipe notes.']));
		$this->assertSame(3, substr_count($result, '<pagebreak/>'));
		$this->assertSame(3, preg_match_all('#<pagebreak/>\s*<section title="(Step \d+|Notes)">#', $result));
	}

	#[Test]
	#[TestDox('W5 A given QL outside the QL range of a fixed final result gives "only exists in QL {ql}" instead of a window')]
	public function w5QlOutsideAFixedResult(): void {
		$result = self::render(self::recipe([
			self::step('crystal', ['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []]),
		]), 200);
		$this->assertSame('<item id="116804" ql="179">Nano Crystal (A Maker\'s Touch)</item> only exists in QL 179.', $result);
	}

	#[Test]
	#[TestDox('W5 A given QL outside the QL range of a final result gives "only exists in QL {min}-{max}"')]
	public function w5QlOutsideARange(): void {
		$result = self::render(self::glyphFromChip(), 350);
		$this->assertSame('<item id="152027/152028" ql="1">Grey Glyph of Shere</item> only exists in QL 1-300.', $result);
	}

	// ------------------------------------------------------------------
	// 2 Blocks
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('B1.1 B1.2 The header is a <dl> whose first field is the recipe ID')]
	public function b1Dot2RecipeId(): void {
		$this->assertMatchesRegularExpression('#<window[^>]*>\s*<dl>\s*<dt>Recipe Id</dt><dd>42</dd>#', self::render(self::basic(), id: 42));
	}

	#[Test]
	#[TestDox('B1.3 The second field is the author')]
	public function b1Dot3Author(): void {
		$this->assertMatchesRegularExpression('#<dd>42</dd>\s*<dt>Author</dt><dd>Illork</dd>#', self::render(self::basic(['author' => 'Illork']), id: 42));
	}

	#[Test]
	#[TestDox('B1.3 Without an author, it is Unknown')]
	public function b1Dot3UnknownAuthor(): void {
		$this->assertStringContainsString('<dt>Author</dt><dd>Unknown</dd>', self::render(self::basic()));
	}

	#[Test]
	#[TestDox('B1.4 A part of a meta recipe has a third field "Part of" with a command to it')]
	public function b1Dot4PartOf(): void {
		$result = self::render(self::basic(), parent: self::row(62, 'Rifles', meta: true));
		$this->assertMatchesRegularExpression('#<dt>Author</dt><dd>Unknown</dd>\s*<dt>Part of</dt><dd><cmd label="Rifles">recipe 62</cmd></dd>\s*</dl>#', $result);
	}

	#[Test]
	#[TestDox('B1.5 A recipe that is part of no meta recipe has no "Part of"')]
	public function b1Dot5NoPartOf(): void {
		$this->assertStringNotContainsString('Part of', self::render(self::basic()));
	}

	#[Test]
	#[TestDox('B2.1 The ingredients are a section holding one list')]
	public function b2Dot1IngredientsSection(): void {
		$this->assertMatchesRegularExpression('#<section title="Ingredients">\s*<ul>\s*<li>.*?</li>\s*</ul>\s*</section>#s', self::render(self::basic()));
	}

	#[Test]
	#[TestDox('B2.2 Every needed item gets one line, in the order the items are first used')]
	public function b2Dot2FirstUseOrder(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []]),
			self::step('crystal', ['source' => self::use('iapu'), 'target' => self::use('lowrecoil'), 'skills' => []]),
		]));
		$this->assertMatchesRegularExpression(
			'#<ul>\s*<li>1× <item id="150922"[^\n]*</li>\s*<li>1× <item id="165168"[^\n]*</li>\s*<li>1× <item id="257959"[^\n]*</li>\s*</ul>#',
			$result,
		);
	}

	#[Test]
	#[TestDox('B2.3 A step whose ways need different items gets one line of alternatives after the needed items')]
	public function b2Dot3AlternativesLine(): void {
		$result = self::render(self::fragmentOrChip());
		$this->assertMatchesRegularExpression(
			'#<ul>\s*<li>1× <item id="150922"[^\n]*</li>\s*<li>\s*1× <item id="136624/136625".*?<strong>OR</strong> 1× <item id="136622/136623".*?</li>\s*</ul>#s',
			$result,
		);
	}

	#[Test]
	#[TestDox('B2.3 A recipe whose steps have one way each has no line of alternatives')]
	public function b2Dot3NoAlternatives(): void {
		$this->assertStringNotContainsString('<strong>OR</strong>', self::render(self::basic()));
	}

	#[Test]
	#[TestDox('B3.1 B3.2 An object every way needs is in a list in the section "You also need"')]
	public function b3AlsoNeeded(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip'), 'target' => self::use('tower', false), 'skills' => []], resultQl: 'source'),
		]));
		$this->assertMatchesRegularExpression('#<section title="You also need">\s*<ul>\s*<li>.*?Control Tower.*?</li>\s*</ul>\s*</section>#s', $result);
	}

	#[Test]
	#[TestDox('B4.1 The nth step is a section "Step n"')]
	public function b4Dot1StepSections(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('pistol')]),
			self::step('crystal', ['source' => self::use('iapu'), 'target' => self::use('lowrecoil')]),
		]));
		$this->assertStringContainsString('<section title="Step 1">', $result);
		$this->assertStringContainsString('<section title="Step 2">', $result);
		$this->assertStringNotContainsString('<section title="Step 3">', $result);
	}

	#[Test]
	#[TestDox('B4.2 A step done more than once is its section in a repeat')]
	public function b4Dot2RepeatAround(): void {
		$result = self::render(self::basic(step: ['times' => 3]));
		$this->assertMatchesRegularExpression('#<step-repeat [^>]*>\s*<section title="Step 1">.*</section>\s*</step-repeat>#s', $result);
		$this->assertStringNotContainsString('Do this', $result);
	}

	#[Test]
	#[TestDox('B4.2 A step done once is no repeat')]
	public function b4Dot2NoRepeatOnce(): void {
		$this->assertStringNotContainsString('<step-repeat', self::render(self::basic()));
	}

	#[Test]
	#[TestDox('B4.3 With a given QL, the warnings of a step come before its ways')]
	public function b4Dot3WarningsFirst(): void {
		$result = self::render(self::glyphFromChip(), 250);
		$this->assertMatchesRegularExpression('#<section title="Step 1">\s*<warning>.*?</warning>\s*' . preg_quote(self::TOOL, '#') . '#s', $result);
	}

	#[Test]
	#[TestDox('B4.3 Without a given QL, a step has no warnings')]
	public function b4Dot3NoWarningsWithoutQl(): void {
		$this->assertStringNotContainsString('<warning>', self::render(self::glyphFromChip()));
	}

	#[Test]
	#[TestDox('B4.4 B4.5 The ways of a step come in their order, with OR between them')]
	public function b4Dot5OrBetweenWays(): void {
		$result = self::render(self::fragmentOrChip());
		$this->assertMatchesRegularExpression(
			'#<section title="Step 1">\s*<item id="150922"[^\n]*Notum Fragment[^\n]*\n\s*Skills: none\s*<strong>OR</strong>\s*<item id="150922"[^\n]*Notum Chip#',
			$result,
		);
	}

	#[Test]
	#[TestDox('B4.6 The notes of a step come last in it')]
	public function b4Dot6StepNotesLast(): void {
		$result = self::render(self::basic(step: ['notes' => 'Step notes.']));
		$this->assertMatchesRegularExpression('#Skills: none\s*Step notes\.\s*</section>#', $result);
	}

	#[Test]
	#[TestDox('B5.1 The notes of the recipe are the section "Notes"')]
	public function b5Dot1Notes(): void {
		$this->assertMatchesRegularExpression('#<section title="Notes">\s*Recipe <strong>notes</strong>\.\s*</section>#', self::render(self::basic(['notes' => 'Recipe <strong>notes</strong>.'])));
	}

	// ------------------------------------------------------------------
	// 3 Formats: block formats
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('F1.1-F1.5 A way is the combine, the limit lines, the skills, then its notes')]
	public function f1WayOrder(): void {
		$result = self::render(self::recipe([
			self::step('glyph', [
				'source' => self::use('chip', true, ['minQl' => ['factor' => 0.8, 'of' => 'target']]),
				'target' => self::use('liquid', true, ['minQl' => ['factor' => 1, 'of' => 'source']]),
				'skills' => [['skillId' => 17, 'value' => 375]],
				'notes' => 'Way notes.',
			]),
		]));
		$this->assertMatchesRegularExpression(
			'#<section title="Step 1">\s*<item id="136622/136623" ql="1">Notum Chip</item>[^\n]*\n'
			. '\s*<i>Source: QL at least 80% of the QL of the target</i>\n'
			. '\s*<i>Target: QL at least the QL of the source</i>\n'
			. '\s*Skill: Agility <strong>375</strong>\n\s*\n\s*Way notes\.\s*</section>#',
			$result,
		);
	}

	#[Test]
	#[TestDox('F2.1 A step that repeats the source names the source')]
	public function f2Dot1RepeatSource(): void {
		$this->assertStringContainsString(
			'<step-repeat times="3" item="Screwdriver">',
			self::render(self::basic(step: ['times' => 3])),
		);
	}

	#[Test]
	#[TestDox('F2.1 A step that repeats the target names the target')]
	public function f2Dot1RepeatTarget(): void {
		$this->assertStringContainsString(
			'<step-repeat times="3" item="Diamondine Kick Pistol">',
			self::render(self::basic(step: ['times' => 3, 'repeats' => 'target'])),
		);
	}

	#[Test]
	#[TestDox('F3.1 F3.2 A step whose QLs cannot be computed warns first')]
	public function f3Dot2CannotCompute(): void {
		$result = self::render(self::recipe([
			self::step('glyph', [
				'source' => self::use('tool', false),
				'target' => self::use('chip'),
				'skills' => [['skillId' => 125, 'factor' => 2, 'of' => 'target']],
			], resultQl: null),
		]), 150);
		$this->assertMatchesRegularExpression(
			'#<section title="Step 1">\s*<warning>Cannot compute the required QLs of this step due to missing dependencies\.</warning>#',
			$result,
		);
	}

	#[Test]
	#[TestDox('F3.3 An item needed in a QL it does not exist in gets a warning')]
	public function f3Dot3QlOutOfRange(): void {
		$this->assertStringContainsString(
			'<warning><item id="136622/136623" ql="1">Notum Chip</item> is needed in QL 250, but only exists in QL 1-200.</warning>',
			self::render(self::glyphFromChip(), 250),
		);
	}

	// ------------------------------------------------------------------
	// 3 Formats: line formats
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('F4.1 A combine is source + target = result')]
	public function f4Dot1Combine(): void {
		$this->assertStringContainsString(self::TOOL . self::PLUS . self::PISTOL . self::EQUALS . self::LOWRECOIL, self::render(self::basic()));
	}

	#[Test]
	#[TestDox('F4.2 A way without a target is "Use (right-click) {source} = result"')]
	public function f4Dot2Use(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['use' => self::use('pistol'), 'skills' => []]),
		]));
		$this->assertStringContainsString('Use (right-click) ' . self::PISTOL . self::EQUALS . self::LOWRECOIL, $result);
	}

	#[Test]
	#[TestDox('F4.3 Several results are joined with +')]
	public function f4Dot3SeveralResults(): void {
		$result = self::render(self::recipe([[
			'results' => [['item' => 'lowrecoil'], ['item' => 'crystal']],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []]],
		]]));
		$this->assertStringContainsString(self::EQUALS . self::LOWRECOIL . self::PLUS . '<item id="116804" ql="179">Nano Crystal (A Maker\'s Touch)</item>', $result);
	}

	#[Test]
	#[TestDox('F4.4 A result that becomes NODROP is flagged')]
	public function f4Dot4BecomesNodrop(): void {
		$result = self::render(self::recipe([
			self::step('augmented', ['source' => self::use('disruptor'), 'target' => self::use('cannon'), 'skills' => []]),
		]));
		$this->assertStringContainsString(self::EQUALS . '<item id="202278" ql="80">Augmented Hellfury Assault Cannon</item> <red>NODROP</red>', $result);
	}

	#[Test]
	#[TestDox('F4.4 A NODROP result of a NODROP source is not flagged')]
	public function f4Dot4StaysNodrop(): void {
		$result = self::render(self::recipe([
			self::step('augmented', ['source' => self::use('bound'), 'target' => self::use('cannon'), 'skills' => []], resultQl: null),
		]));
		$this->assertStringNotContainsString('NODROP</red>', $result);
	}

	#[Test]
	#[TestDox('F4.5 A tradeable result of a NODROP target is flagged')]
	public function f4Dot5BecomesYesdrop(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('tool', false), 'target' => self::use('bound'), 'skills' => []]),
		]), 200);
		$this->assertStringContainsString(self::EQUALS . '<item id="300003/300004" ql="200">Freed Gem</item> @ QL 200 <green>YESDROP</green>', $result);
	}

	#[Test]
	#[TestDox('F4.5 A tradeable result of a way without a target is not flagged')]
	public function f4Dot5UseIsNotFlagged(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['use' => self::use('bound'), 'skills' => []], resultQl: 'use'),
		]));
		$this->assertStringNotContainsString('YESDROP', $result);
	}

	#[Test]
	#[TestDox('F4.6 A text result is not flagged')]
	public function f4Dot6TextResult(): void {
		$result = self::render(self::recipe([[
			'result' => ['text' => 'a random gem'],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('bound'), 'skills' => []]],
		]]));
		$this->assertStringNotContainsString('YESDROP', $result);
	}

	#[Test]
	#[TestDox('F5.1 F5.2 Alternatives are the ingredients of each way, joined with OR')]
	public function f5Alternatives(): void {
		$this->assertStringContainsString(
			'1× <item id="136624/136625" ql="1">Notum Fragment</item> @ QL 1+ - drops from The Iron Golem in Nascence Wilds or The Pest, or found in Inner Sanctum' . "\n",
			self::render(self::fragmentOrChip()),
		);
		$this->assertMatchesRegularExpression(
			'#Inner Sanctum\n\s*<strong>OR</strong> 1× <item id="136622/136623" ql="1">Notum Chip</item> @ QL 1\+'
			. ' - made with \[<cmd label="recipe 104">recipe 104</cmd>\] or \[<cmd label="recipe 119">recipe 119</cmd>\]\s*</li>#',
			self::render(self::fragmentOrChip()),
		);
	}

	#[Test]
	#[TestDox('F5.1 Several items of one way are joined with "and"')]
	public function f5Dot1And(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('iapu'), 'target' => self::use('crystal'), 'skills' => []], [], [
				['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []],
			]),
		]));
		$this->assertMatchesRegularExpression(
			'#<li>\s*1× <item id="257959" ql="250">Inertial Adjustment Processing Unit</item>[^\n]* and 1× <item id="116804" ql="179">[^<]*</item>\n\s*<strong>OR</strong> 1× '
			. preg_quote(self::TOOL, '#') . ' \(not used up\)[^\n]* and 1× ' . preg_quote(self::PISTOL, '#') . '#',
			$result,
		);
	}

	#[Test]
	#[TestDox('F6.1 An ingredient starts with its amount')]
	public function f6Dot1Amount(): void {
		$this->assertStringContainsString('<li>3× ' . self::PISTOL, self::render(self::basic(step: ['times' => 3, 'repeats' => 'target'])));
	}

	#[Test]
	#[TestDox('F6.2 With a given QL, an ingredient is in its known QL')]
	public function f6Dot2GivenQl(): void {
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="150">Notum Chip</item> @ QL 150 - made with', self::render(self::glyphFromChip(), 150));
	}

	#[Test]
	#[TestDox('F6.2 With the check on, an ingredient whose QL is left open is in its highest QL with ???')]
	public function f6Dot2UnknownQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []], resultQl: null),
		]), check: true);
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="200">Notum Chip</item> @ QL <red>???</red> - made with', $result);
	}

	#[Test]
	#[TestDox('F6.2 Else an ingredient is an overview item')]
	public function f6Dot2Overview(): void {
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+ - made with', self::render(self::glyphFromChip()));
	}

	#[Test]
	#[TestDox('F6.3 Limits all uses share replace the QL range of the item')]
	public function f6Dot3SharedLimits(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip', true, ['minQl' => 20]), 'skills' => []]),
		]));
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="20">Notum Chip</item> @ QL 20+ - made with', $result);
	}

	#[Test]
	#[TestDox('F6.4 F6.5 An item not used up says so, then come its sources after " - "')]
	public function f6Dot4NotUsedUpAndSources(): void {
		$this->assertStringContainsString(
			'<li>1× ' . self::TOOL . ' (not used up) - sold in Basic Tradeskill Store @ QL 1-200, or made with [<cmd label="recipe 12">recipe 12</cmd>]</li>',
			self::render(self::basic()),
		);
	}

	#[Test]
	#[TestDox('F6.5 An item without sources has no " - "')]
	public function f6Dot5NoSources(): void {
		$this->assertStringContainsString('<li>1× <item id="116804" ql="179">Nano Crystal (A Maker\'s Touch)</item></li>', self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('crystal'), 'target' => self::use('iapu'), 'skills' => []]),
		])));
	}

	#[Test]
	#[TestDox('F6.6 An object among the alternatives is an OBJECT without an amount')]
	public function f6Dot6ObjectIngredient(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip'), 'target' => self::use('tower', false), 'skills' => []], [], [
				['source' => self::use('chip'), 'target' => self::use('altar', false), 'skills' => []],
			], 'source'),
		]));
		$this->assertMatchesRegularExpression('#<li>\s*<strong>Control Tower</strong> @ QL 1-300\n\s*<strong>OR</strong> <strong>Altar</strong> in Inferno Burning Marshes\s*</li>#', $result);
	}

	#[Test]
	#[TestDox('F7.1 F7.2 A world item is the object, then its notes')]
	public function f7WorldItem(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip'), 'target' => self::use('tower', false), 'skills' => []], resultQl: 'source'),
		]));
		$this->assertMatchesRegularExpression('#<li>\s*<strong>Control Tower</strong> @ QL 1-300\s*\n\s*\n\s*Any side works\.\s*</li>#', $result);
	}

	#[Test]
	#[TestDox('F8.1 F8.2 A limit line names the side and its limits in italics')]
	public function f8LimitLine(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.8, 'of' => 'target']]), 'target' => self::use('liquid'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<i>Source: QL at least 80% of the QL of the target</i>', $result);
	}

	#[Test]
	#[TestDox('F9.1 A way without skills has no skill line')]
	public function f9Dot1NoSkills(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('pistol')]),
		]));
		$this->assertStringNotContainsString('Skill', $result);
	}

	#[Test]
	#[TestDox('F9.2 With the check on, a way without skills has "Skills: ???"')]
	public function f9Dot2CheckWithoutSkills(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('pistol')]),
		]), check: true);
		$this->assertStringContainsString("\n\t\tSkills: <red>???</red>\n", $result);
	}

	#[Test]
	#[TestDox('F9.3 A way that needs no skills has "Skills: none"')]
	public function f9Dot3None(): void {
		$this->assertStringContainsString("\n\t\tSkills: none\n", self::render(self::basic()));
	}

	#[Test]
	#[TestDox('F9.4 One skill is one line "Skill: {name} {value}"')]
	public function f9Dot4OneSkill(): void {
		$this->assertStringContainsString("\n\t\tSkill: Agility <strong>375</strong>\n", self::render(self::basic(way: ['skills' => [['skillId' => 17, 'value' => 375]]])));
	}

	#[Test]
	#[TestDox('F9.4 One skill without a value is "Skill: {name} ???", not in <strong>')]
	public function f9Dot4OneSkillWithoutValue(): void {
		$this->assertStringContainsString("\n\t\tSkill: Agility <red>???</red>\n", self::render(self::basic(way: ['skills' => [['skillId' => 17]]])));
	}

	#[Test]
	#[TestDox('F9.5 Several skills are "Skills:" and a <dl> after the paragraph')]
	public function f9Dot5SeveralSkills(): void {
		$result = self::render(self::basic(way: ['skills' => [
			['skillId' => 158, 'value' => 1_530],
			['skillId' => 126, 'factor' => 4, 'of' => 'source'],
		]]));
		$this->assertMatchesRegularExpression(
			'#\n\s*Skills:\n\s*\n\s*<indent>\s*<dl colon="false">\s*<dt>Weapon Smithing</dt><dd>1530</dd>\s*<dt>Electrical Engineering</dt><dd>40</dd>\s*</dl>\s*</indent>#',
			$result,
		);
	}

	// ------------------------------------------------------------------
	// 3 Formats: inline formats
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('F10.1 With the check on, a use whose QL is left open is in its highest QL with ???')]
	public function f10Dot1UnknownQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []], resultQl: null),
		]), check: true);
		$this->assertStringContainsString(self::PLUS . '<item id="136622/136623" ql="200">Notum Chip</item> @ QL <red>???</red>' . self::EQUALS, $result);
	}

	#[Test]
	#[TestDox('F10.2 A use with limits that are numbers is linked in their lowest QL, followed by them')]
	public function f10Dot2NumberLimits(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('blaster', true, ['minQl' => 250]), 'skills' => []]),
		]));
		$this->assertStringContainsString(self::PLUS . '<item id="214189/214190" ql="250">Outrider Microblaster</item> @ QL 250+' . self::EQUALS, $result);
	}

	#[Test]
	#[TestDox('F10.2 A use with only a highest QL is linked in it')]
	public function f10Dot2OnlyHighest(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('chip', true, ['maxQl' => 50]), 'skills' => []]),
		]));
		$this->assertStringContainsString(self::PLUS . '<item id="136622/136623" ql="50">Notum Chip</item> @ QL up to 50' . self::EQUALS, $result);
	}

	#[Test]
	#[TestDox('F10.2 A use with limits that are numbers and a known QL is linked in that QL, followed by the limits')]
	public function f10Dot2KnownQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip', true, ['minQl' => 20]), 'skills' => []]),
		]), 150);
		$this->assertStringContainsString(self::PLUS . '<item id="136622/136623" ql="150">Notum Chip</item> @ QL 20+' . self::EQUALS, $result);
	}

	#[Test]
	#[TestDox('F10.3 With a given QL, a use without limits is an item at its QL')]
	public function f10Dot3GivenQl(): void {
		$this->assertStringContainsString(self::PLUS . '<item id="136622/136623" ql="150">Notum Chip</item> @ QL 150' . self::EQUALS, self::render(self::glyphFromChip(), 150));
	}

	#[Test]
	#[TestDox('F10.4 A use with relative limits is linked in its lowest QL, without a QL')]
	public function f10Dot4RelativeLimits(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.8, 'of' => 'target']]), 'target' => self::use('tower', false), 'skills' => []]),
		]));
		$this->assertMatchesRegularExpression('#<section title="Step 1">\s*<item id="136622/136623" ql="1">Notum Chip</item>' . preg_quote(self::PLUS, '#') . '#', $result);
	}

	#[Test]
	#[TestDox('F10.5 Without limits, a use is an item in its lowest QL with its QL range')]
	public function f10Dot5Item(): void {
		$this->assertStringContainsString(self::PLUS . '<item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+' . self::EQUALS, self::render(self::glyphFromChip()));
	}

	#[Test]
	#[TestDox('F11.1 With a given QL, a result is an item at its QL')]
	public function f11Dot1GivenQl(): void {
		$this->assertStringContainsString(self::EQUALS . '<item id="152027/152028" ql="150">Grey Glyph of Shere</item> @ QL 150', self::render(self::glyphFromChip(), 150));
	}

	#[Test]
	#[TestDox('F11.1 A result that is only needed in its lowest QL is an item at that QL with a +')]
	public function f11Dot1MinimumResult(): void {
		$result = self::render(self::recipe([
			self::step('chip', ['source' => self::use('tool', false), 'target' => self::use('fragment'), 'skills' => []]),
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 1, 'of' => 'target']]), 'target' => self::use('liquid'), 'skills' => []]),
		]), 150);
		$this->assertStringContainsString(self::PLUS . '<item id="136624/136625" ql="150">Notum Fragment</item> @ QL 150+' . self::EQUALS . '<item id="136622/136623" ql="150">Notum Chip</item> @ QL 150+' . "\n", $result);
	}

	#[Test]
	#[TestDox('F14.2 An item of which any QL works is linked in its lowest QL with "any QL", also the side its result is made from')]
	public function f14Dot2AnyQl(): void {
		$result = self::render(self::recipe([
			self::step('chip', ['source' => self::use('tool', false), 'target' => self::use('fragment'), 'skills' => []]),
			self::step('glyph', ['source' => self::use('chip', true, ['ql' => 'any']), 'target' => self::use('liquid'), 'skills' => []]),
		]), 150);
		$this->assertStringContainsString(self::PLUS . '<item id="136624/136625" ql="1">Notum Fragment</item> @ any QL' . self::EQUALS . '<item id="136622/136623" ql="1">Notum Chip</item> @ any QL' . "\n", $result);
		$this->assertStringContainsString('<item id="136622/136623" ql="1">Notum Chip</item> @ any QL' . self::PLUS, $result);
		$this->assertStringContainsString('<item id="164953/164954" ql="150">Activated OT Metamorphing Liquid Nanobots</item> @ QL 150', $result);
	}

	#[Test]
	#[TestDox('F14.2 Without a given QL, a use of any QL is linked in its lowest QL with "any QL", in the step and the ingredients')]
	public function f14Dot2AnyQlWithoutQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['ql' => 'any']), 'target' => self::use('liquid'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="1">Notum Chip</item> @ any QL', $result);
		$this->assertStringContainsString('<item id="136622/136623" ql="1">Notum Chip</item> @ any QL' . self::PLUS, $result);
	}

	#[Test]
	#[TestDox('F1.3 A limit computed from a side whose QL is only the lowest that is enough also has its rule as a limit line')]
	public function f1Dot3LimitFromMinimum(): void {
		$result = self::render(self::fromMinimum([['skillId' => 125, 'factor' => 3, 'of' => 'target']]), 150);
		$this->assertStringContainsString('<item id="150922" ql="10">Screwdriver</item> @ QL 37+' . self::PLUS, $result);
		$this->assertMatchesRegularExpression('#@ QL 150\\+\\n\\s*<i>Source: QL at least 25% of the QL of the target</i>\\n#', $result);
	}

	#[Test]
	#[TestDox('F1.3 A limit computed from an exact QL has no limit line')]
	public function f1Dot3LimitFromExactQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false, ['minQl' => ['factor' => 0.25, 'of' => 'target']]), 'target' => self::use('chip'), 'skills' => []]),
		]), 150);
		$this->assertStringNotContainsString('<i>Source:', $result);
	}

	#[Test]
	#[TestDox('F17.6 A skill computed from a QL that is only the lowest that is enough has its rule in italics after it')]
	public function f17Dot6OneSkill(): void {
		$result = self::render(self::fromMinimum([['skillId' => 125, 'factor' => 3, 'of' => 'target']]), 150);
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>450</strong> <i>(3 × the QL of the target)</i>', $result);
	}

	#[Test]
	#[TestDox('F17.6 In a list of skills, the rule is the note of the value')]
	public function f17Dot6SeveralSkills(): void {
		$result = self::render(self::fromMinimum([
			['skillId' => 125, 'factor' => 4.25, 'of' => 'target'],
			['skillId' => 161, 'value' => 300],
		]), 150);
		$this->assertStringContainsString('<dt>Mechanical Engineering</dt><dd note="(4.25 × the QL of the target)">638</dd>', $result);
		$this->assertStringContainsString('<dt>Computer Literacy</dt><dd>300</dd>', $result);
	}

	#[Test]
	#[TestDox('F17.6 A skill computed from an exact QL has no note')]
	public function f17Dot6ExactQl(): void {
		$result = self::render(self::fromMinimum([['skillId' => 125, 'factor' => 3, 'of' => 'source']]), 150);
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>30</strong>' . "\n", $result);
	}

	#[Test]
	#[TestDox('F11.1 A final result is an overview item')]
	public function f11Dot1FinalResult(): void {
		$this->assertStringContainsString(self::EQUALS . '<item id="152027/152028" ql="1">Grey Glyph of Shere</item> @ QL 1-200 [', self::render(self::glyphFromChip()));
	}

	#[Test]
	#[TestDox('F11.1 A result a later step uses is an item')]
	public function f11Dot1IntermediateResult(): void {
		$result = self::render(self::recipe([
			self::step('chip', ['source' => self::use('tool', false), 'target' => self::use('fragment'), 'skills' => []]),
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]),
		]));
		$this->assertStringContainsString(self::EQUALS . '<item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+' . "\n", $result);
	}

	#[Test]
	#[TestDox('F11.3 Without a given QL, a result has the QL range of the side it is made in the QL of, also where a later step uses it')]
	public function f11Dot3RangeFromSameAs(): void {
		$result = self::render(self::recipe([
			self::step('chip', ['source' => self::use('tool', false), 'target' => self::use('fragment', true, ['minQl' => 120]), 'skills' => []]),
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]),
		]));
		$this->assertStringContainsString(self::EQUALS . '<item id="136622/136623" ql="120">Notum Chip</item> @ QL 120+' . "\n", $result);
		$this->assertStringContainsString(self::PLUS . '<item id="136622/136623" ql="120">Notum Chip</item> @ QL 120+' . self::EQUALS . '<item id="152027/152028" ql="120">Grey Glyph of Shere</item> @ QL 120-200 [', $result);
	}

	#[Test]
	#[TestDox('F11.3 Without sameAs, a result keeps its own QL range')]
	public function f11Dot3NoSameAs(): void {
		$result = self::render(self::recipe([
			self::step('chip', ['source' => self::use('tool', false), 'target' => self::use('fragment', true, ['minQl' => 120]), 'skills' => []], resultQl: null),
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []], resultQl: null),
		]));
		$this->assertStringContainsString(self::EQUALS . '<item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+' . "\n", $result);
	}

	#[Test]
	#[TestDox('F11.5 The bump is shown up to the cap of maxBump at the base QL')]
	public function f11Dot5BumpUpToTheCap(): void {
		$result = self::render(self::recipe([[
			'result' => ['item' => 'fragment', 'ql' => ['sameAs' => 'target', 'bump' => [
				'skillId' => 160,
				'maxBump' => [['minQl' => 150, 'maxQl' => 199, 'value' => 3]],
			]]],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]],
		]]), 150);
		$this->assertStringContainsString(
			'<item id="136624/136625" ql="150">Notum Fragment</item> @ QL 150 (bump: up to QL 153)',
			$result,
		);
	}

	#[Test]
	#[TestDox('F11.5 The bump never leaves the QL range of the pair of IDs of the result')]
	public function f11Dot5BumpIdCap(): void {
		$result = self::render(self::recipe([[
			'result' => ['item' => 'fragment', 'ql' => ['sameAs' => 'target', 'bump' => [
				'skillId' => 160,
				'maxBump' => [['minQl' => 150, 'maxQl' => 199, 'value' => 3]],
			]]],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]],
		]]), 199);
		$this->assertStringContainsString(
			'<item id="136624/136625" ql="199">Notum Fragment</item> @ QL 199 (bump: up to QL 200)',
			$result,
			'Notum Fragment is 136624/136625 up to QL 200, so the bump of 3 stops at QL 200, not 202',
		);
	}

	#[Test]
	#[TestDox('F11.6 The rate of the bump is shown, also for a text result that has no cap')]
	public function f11Dot6BumpRate(): void {
		$result = self::render(self::recipe([[
			'result' => ['text' => 'a random implant', 'ql' => ['sameAs' => 'target', 'bump' => [
				'skillId' => 160,
				'every' => 100,
				'addQl' => 1,
			]]],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]],
		]]), 150);
		$this->assertStringContainsString(
			'a random implant (bump: +1 QL per 100 Nano Programming) @ QL 150',
			$result,
		);
	}

	#[Test]
	#[TestDox('F11.4 A bump without a cap and without a rate is not shown')]
	public function f11Dot4BumpWithoutAnythingKnown(): void {
		$result = self::render(self::recipe([[
			'result' => ['text' => 'a random implant', 'ql' => ['sameAs' => 'target', 'bump' => ['skillId' => 160]]],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]],
		]]), 150);
		$this->assertStringContainsString(self::EQUALS . 'a random implant @ QL 150' . "\n", $result);
		$this->assertStringNotContainsString('bump:', $result);
	}

	#[Test]
	#[TestDox('F11.7 The bump does not change the QLs the steps are shown in')]
	public function f11Dot7BumpDoesNotChangeTheQls(): void {
		$result = self::render(self::recipe([[
			'result' => ['item' => 'fragment', 'ql' => ['sameAs' => 'target', 'bump' => [
				'skillId' => 160,
				'every' => 100,
				'addQl' => 1,
				'maxBump' => [['minQl' => 150, 'maxQl' => 199, 'value' => 30]],
			]]],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]],
		]]), 150);
		$this->assertStringContainsString(
			'<item id="136622/136623" ql="150">Notum Chip</item> @ QL 150' . self::EQUALS
			. '<item id="136624/136625" ql="150">Notum Fragment</item> @ QL 150 (bump: up to QL 180, +1 QL per 100 Nano Programming)',
			$result,
		);
	}

	#[Test]
	#[TestDox('F11.2 A text result is the text, with the QL of the side it has')]
	public function f11Dot2TextResult(): void {
		$result = self::render(self::recipe([[
			'result' => ['text' => 'a random <strong>gem</strong>', 'ql' => ['sameAs' => 'target']],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]],
		]]), 150);
		$this->assertStringContainsString(self::EQUALS . 'a random gem @ QL 150' . "\n", $result);
	}

	#[Test]
	#[TestDox('F12.1 F12.2 An overview item within one id-pair is linked in its lowest QL, with its QL range')]
	public function f12Dot1OnePair(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]),
		], items: ['chip' => ['lowId' => 136_622, 'highId' => 136_623, 'minQl' => 1, 'maxQl' => 100]]));
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="1">Notum Chip</item> @ QL 1-100 - made with', $result);
	}

	#[Test]
	#[TestDox('F12.2 An overview item with a fixed QL has no QL')]
	public function f12Dot2FixedQl(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('crystal'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<li>1× <item id="116804" ql="179">Nano Crystal (A Maker\'s Touch)</item></li>', $result);
	}

	#[Test]
	#[TestDox('F12.3-F12.6 An overview item over several id-pairs is the family name linked in its lowest QL, its range and links to the ends of each pair')]
	public function f12Dot3Family(): void {
		$result = self::render(self::recipe([
			self::step('blaster', ['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []], resultQl: null),
		]));
		$this->assertStringContainsString(
			self::EQUALS . '<item id="214187/214188" ql="100">Microblaster</item> @ QL 100+'
			. ' [<item id="214187/214188" ql="100">100</item>] [<item id="214187/214188" ql="199">199</item>]'
			. ' [<item id="214189/214190" ql="200">200</item>] [<item id="214189/214190" ql="299">299</item>]'
			. ' [<item id="214191" ql="300">300</item>]',
			$result,
		);
	}

	#[Test]
	#[TestDox('F12.3 F6.3 With shared limits, the family name is linked in their lowest QL')]
	public function f12Dot3FamilyWithSharedLimits(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('blaster', true, ['minQl' => 150]), 'skills' => []]),
		]));
		$this->assertStringContainsString('<li>1× <item id="214187/214188" ql="150">Microblaster</item> @ QL 150+ [<item id="214187/214188" ql="150">150</item>]', $result);
	}

	#[Test]
	#[TestDox('F12.4 A family without a group name has the name of the lowId pair')]
	public function f12Dot4FamilyWithoutName(): void {
		$this->assertStringContainsString(self::EQUALS . '<item id="152027/152028" ql="1">Grey Glyph of Shere</item> @ QL 1-200 [<item id="152027/152028" ql="1">1</item>]', self::render(self::glyphFromChip()));
	}

	#[Test]
	#[TestDox('F12.5 The QLs to link are cut to the QL range of the item')]
	public function f12Dot5Cut(): void {
		$result = self::render(self::recipe([
			self::step('blaster', ['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []], resultQl: null),
		], items: ['blaster' => ['lowId' => 214_187, 'highId' => 214_188, 'minQl' => 150, 'maxQl' => 250]]));
		$this->assertStringContainsString(
			'<item id="214187/214188" ql="150">Microblaster</item> @ QL 150-250 [<item id="214187/214188" ql="150">150</item>] [<item id="214187/214188" ql="199">199</item>]'
			. ' [<item id="214189/214190" ql="200">200</item>] [<item id="214189/214190" ql="250">250</item>]' . "\n",
			$result,
		);
	}

	#[Test]
	#[TestDox('F13.1 F13.2 An item is linked in its lowest QL with its QL range')]
	public function f13Item(): void {
		$this->assertStringContainsString('<item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+', self::render(self::glyphFromChip()));
	}

	#[Test]
	#[TestDox('F14.1 An item at its QL is linked in it, cut to its QL range')]
	public function f14Dot1Cut(): void {
		$this->assertStringContainsString(self::PLUS . '<item id="136622/136623" ql="200">Notum Chip</item>', self::render(self::glyphFromChip(), 250));
	}

	#[Test]
	#[TestDox('F14.2 An item whose QL is only the lowest that is enough has a +')]
	public function f14Dot2Minimum(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.5, 'of' => 'target']]), 'target' => self::use('liquid'), 'skills' => []]),
		]), 150);
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="75">Notum Chip</item> @ QL 75+ - made with', $result);
	}

	#[Test]
	#[TestDox('F14.3 An item of one id-pair with lowId = highId has no QL')]
	public function f14Dot3SingleId(): void {
		$this->assertStringContainsString('<li>1× ' . self::TOOL . ' (not used up)', self::render(self::glyphFromChip(), 150));
	}

	#[Test]
	#[TestDox('F16.1 A relative limit is computed when the QL it refers to is known, rounded down for both')]
	public function f16Dot1Computed(): void {
		$result = self::render(self::recipe([
			self::step('glyph', [
				'source' => self::use('chip', true, ['minQl' => ['factor' => 0.5, 'of' => 'target'], 'maxQl' => ['factor' => 0.8, 'of' => 'target']]),
				'target' => self::use('liquid'),
				'skills' => [],
			]),
		]), 151);
		$this->assertStringContainsString('<item id="136622/136623" ql="75">Notum Chip</item> @ QL 75-120' . self::PLUS, $result);
		$this->assertStringNotContainsString('<i>', $result);
	}

	#[Test]
	#[TestDox('F16.1 A relative limit is computed from an item with a fixed QL, also without a given QL')]
	public function f16Dot1FixedQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.5, 'of' => 'target']]), 'target' => self::use('pistol'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<item id="136622/136623" ql="100">Notum Chip</item> @ QL 100+' . self::PLUS, $result);
	}

	#[Test]
	#[TestDox('F16.2 F16.3 A highest QL at the top QL of the item is left out')]
	public function f16Dot2TopQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip', true, ['minQl' => 20, 'maxQl' => 200]), 'skills' => []]),
		]));
		$this->assertStringContainsString('Notum Chip</item> @ QL 20+' . self::EQUALS, $result);
	}

	#[Test]
	#[TestDox('F16.3 Two numbers are {min}-{max}')]
	public function f16Dot3Range(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip', true, ['minQl' => 20, 'maxQl' => 50]), 'skills' => []]),
		]));
		$this->assertStringContainsString('<item id="136622/136623" ql="20">Notum Chip</item> @ QL 20-50' . self::EQUALS, $result);
	}

	#[Test]
	#[TestDox('F16.4 A relative lowest QL and a highest QL are "at least {rule}, up to {max}"')]
	public function f16Dot4AtLeastUpTo(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.8, 'of' => 'target'], 'maxQl' => 50]), 'target' => self::use('liquid'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<i>Source: QL at least 80% of the QL of the target, up to 50</i>', $result);
	}

	#[Test]
	#[TestDox('F16.4 A relative highest QL is "up to {rule}"')]
	public function f16Dot4UpToRule(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['maxQl' => ['factor' => 0.8, 'of' => 'target']]), 'target' => self::use('liquid'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<i>Source: QL up to 80% of the QL of the target</i>', $result);
	}

	#[Test]
	#[TestDox('F16.3 A lowest QL that is a number and a relative highest QL are "{min}+, up to {rule}"')]
	public function f16Dot3MinPlusUpToRule(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => 20, 'maxQl' => ['factor' => 0.8, 'of' => 'target']]), 'target' => self::use('liquid'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<i>Source: QL 20+, up to 80% of the QL of the target</i>', $result);
	}

	#[Test]
	#[TestDox('F16.5 A rule is a percentage without trailing zeros')]
	public function f16Dot5Percent(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 1.255, 'of' => 'target']]), 'target' => self::use('liquid'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<i>Source: QL at least 125.5% of the QL of the target</i>', $result);
	}

	#[Test]
	#[TestDox('F16.5 A rule with the factor 1 is "the QL of the {side}"')]
	public function f16Dot5FactorOne(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip'), 'target' => self::use('liquid', true, ['minQl' => ['factor' => 1, 'of' => 'source']]), 'skills' => []]),
		]));
		$this->assertStringContainsString('<i>Target: QL at least the QL of the source</i>', $result);
	}

	#[Test]
	#[TestDox('F17.1 A skill has its full name, without a link')]
	public function f17Dot1FullName(): void {
		$result = self::render(self::basic(way: ['skills' => [['skillId' => 125, 'value' => 40]]]));
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>40</strong>', $result);
		$this->assertStringNotContainsString('<skill', $result);
	}

	#[Test]
	#[TestDox('F17.3 A skill relative to a known QL is computed, rounded up')]
	public function f17Dot3Computed(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => [['skillId' => 125, 'factor' => 4.5, 'of' => 'target']]]),
		]), 151);
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>680</strong>', $result);
	}

	#[Test]
	#[TestDox('F17.3 A skill relative to an item with a fixed QL is computed without a given QL')]
	public function f17Dot3FixedQl(): void {
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>400</strong>', self::render(self::basic(way: ['skills' => [['skillId' => 125, 'factor' => 2, 'of' => 'target']]])));
	}

	#[Test]
	#[TestDox('F17.4 A skill relative to a QL that is not known is "{factor} × the QL of the {side}"')]
	public function f17Dot4Relative(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('tower', false), 'skills' => [['skillId' => 125, 'factor' => 4.5, 'of' => 'target']]]),
		]));
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>4.5 × the QL of the target</strong>' . "\n", $result);
	}

	#[Test]
	#[TestDox('F17.4 With the factor 1 it is "the QL of the {side}"')]
	public function f17Dot4FactorOne(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('tower', false), 'skills' => [['skillId' => 125, 'factor' => 1, 'of' => 'target']]]),
		]));
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>the QL of the target</strong>', $result);
	}

	#[Test]
	#[TestDox('F17.4 F17.7 In a way without a target the rule is "{factor} × the QL of the used item"')]
	public function f17Dot4UsedItem(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['use' => self::use('bound'), 'skills' => [['skillId' => 161, 'factor' => 2, 'of' => 'use']]], resultQl: 'use'),
		]));
		$this->assertStringContainsString('Skill: Computer Literacy <strong>2-600</strong> <i>(2 × the QL of the used item)</i>', $result);
	}

	#[Test]
	#[TestDox('F17.7 Without a given QL, a skill relative to a side with a QL range is the range of values, with the rule as note')]
	public function f17Dot7Range(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip', true, ['minQl' => 41, 'maxQl' => 60]), 'skills' => [['skillId' => 125, 'factor' => 2.5, 'of' => 'target']]]),
		]));
		$this->assertStringContainsString('Skill: Mechanical Engineering <strong>103-150</strong> <i>(2.5 × the QL of the target)</i>', $result);
	}

	#[Test]
	#[TestDox('F17.7 In a list of skills, the range has the rule as note')]
	public function f17Dot7RangeInList(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip', true, ['minQl' => 41, 'maxQl' => 60]), 'skills' => [
				['skillId' => 125, 'factor' => 2.5, 'of' => 'target'],
				['skillId' => 161, 'factor' => 1, 'of' => 'source'],
			]]),
		]));
		$this->assertStringContainsString('<dt>Mechanical Engineering</dt><dd note="(2.5 × the QL of the target)">103-150</dd>', $result);
		$this->assertStringContainsString('<dt>Computer Literacy</dt><dd>10</dd>', $result);
	}

	#[Test]
	#[TestDox('F16.7 Without a given QL, a relative lowest QL is computed for the lowest QL of the side, and keeps its rule as a limit line')]
	public function f16Dot7LowestQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.9, 'of' => 'target']]), 'target' => self::use('liquid', true, ['minQl' => 41, 'maxQl' => 60]), 'skills' => []]),
		]));
		$this->assertMatchesRegularExpression('#<item id="136622/136623" ql="36">Notum Chip</item> @ QL 36\+' . preg_quote(self::PLUS, '#') . '[^\n]*\n\s*<i>Source: QL at least 90% of the QL of the target</i>#', $result);
	}

	#[Test]
	#[TestDox('F6.3 F16.7 Limits computed from the QL range of the other side count as numbers in the ingredients')]
	public function f6Dot3ComputedLimits(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.9, 'of' => 'target']]), 'target' => self::use('liquid', true, ['minQl' => 41, 'maxQl' => 60]), 'skills' => []]),
		]));
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="36">Notum Chip</item> @ QL 36+ - made with', $result);
	}

	#[Test]
	#[TestDox('F6.3 Computed limits that differ between the uses are not shown in the ingredients')]
	public function f6Dot3DifferentComputedLimits(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.9, 'of' => 'target']]), 'target' => self::use('liquid', true, ['minQl' => 41, 'maxQl' => 60]), 'skills' => []]),
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.5, 'of' => 'target']]), 'target' => self::use('freed'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<li>2× <item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+ - made with', $result);
	}

	#[Test]
	#[TestDox('F16.1 A computed lowest QL below the QL range of the item is raised to the lowest QL of that range')]
	public function f16Dot1CutToRange(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 0.8, 'of' => 'target']]), 'target' => self::use('liquid', true, ['minQl' => 100, 'maxQl' => 150]), 'skills' => []]),
		], items: ['chip' => ['lowId' => 136_622, 'highId' => 136_623, 'minQl' => 100, 'maxQl' => 200]]));
		$this->assertStringContainsString('<item id="136622/136623" ql="100">Notum Chip</item> @ QL 100+' . self::PLUS, $result);
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="100">Notum Chip</item> @ QL 100+', $result);
	}

	#[Test]
	#[TestDox('F16.7 A relative highest QL is computed for the highest QL of the side')]
	public function f16Dot7HighestQl(): void {
		$result = self::render(self::recipe([
			self::step('glyph', ['source' => self::use('chip', true, ['maxQl' => ['factor' => 0.5, 'of' => 'target']]), 'target' => self::use('liquid', true, ['minQl' => 41, 'maxQl' => 60]), 'skills' => []]),
		]));
		$this->assertStringContainsString('<item id="136622/136623" ql="30">Notum Chip</item> @ QL up to 30' . self::PLUS, $result);
		$this->assertStringContainsString('<i>Source: QL up to 50% of the QL of the target</i>', $result);
	}

	#[Test]
	#[TestDox('F18.1 The sources are followed by the other recipes making the item')]
	public function f18Dot1Makers(): void {
		$this->assertStringContainsString(
			'Notum Chip</item> @ QL 1+ - made with [<cmd label="recipe 104">recipe 104</cmd>] or [<cmd label="recipe 119">recipe 119</cmd>]</li>',
			self::render(self::glyphFromChip()),
		);
	}

	#[Test]
	#[TestDox('F18.2 F18.4 F18.5 Sources of one type form a group with one intro, the groups in order, other ones each on their own')]
	public function f18Dot2Groups(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []]),
		]), id: 2);
		$this->assertStringContainsString(
			'<li>1× ' . self::PISTOL . ' - drops from A, B or C, sold in Omni Store,'
			. ' sold by <waypoint x="3442" y="834" pf="6553">Antonio Stacklund</waypoint> in Arete, obtained from Guarding the Source quest or The Last Stand quest,'
			. ' Ask Ergo, Win it, or made with [<cmd label="recipe 7">recipe 7</cmd>]</li>',
			$result,
		);
	}

	#[Test]
	#[TestDox('F18.6 F18.7 F18.8 F22 F24 A source is followed by its location, its QL range and its notes')]
	public function f18Dot6LocationRangeNotes(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('iapu'), 'target' => self::use('pistol'), 'skills' => []]),
		]));
		$this->assertStringContainsString(
			'<li>1× <item id="257959" ql="250">Inertial Adjustment Processing Unit</item> - sold in General Store in Inferno Burning Marshes'
			. ' or <waypoint x="1200" y="3000" pf="4005">Tradeskill Store</waypoint> in Inferno Burning Marshes @ QL 100+ (Only at night),'
			. ' or found in <waypoint x="10" y="20" pf="4005">Inner Sanctum</waypoint> in Inferno Burning Marshes</li>',
			$result,
		);
	}

	#[Test]
	#[TestDox('F18.3 F18.9 A place is its name as PLACE-NAME, without its location, followed by its notes')]
	public function f18Dot9Location(): void {
		$result = self::render(self::recipe([
			self::step('augmented', ['source' => self::use('disruptor'), 'target' => self::use('cannon'), 'skills' => []]),
		]));
		$this->assertStringContainsString(
			'Hellfury Disruptor</item> - found at <waypoint x="1220" y="1000" pf="590">CAV</waypoint>,'
			. ' <waypoint x="1635" y="2940" pf="595">DAV</waypoint> (QL 70-250) or Notum Tree, or found in Condemned Subways</li>',
			$result,
		);
	}

	#[Test]
	#[TestDox('F24.1 A mob with a complete location is a waypoint, F22.2 without coordinates as text')]
	public function f24Dot1Waypoint(): void {
		$result = self::render(self::recipe([
			self::step('augmented', ['source' => self::use('disruptor'), 'target' => self::use('cannon'), 'skills' => []]),
		]));
		$this->assertStringContainsString('- drops from <waypoint x="113" y="179" pf="1833">Augmented Cyborg Hellfury</waypoint> in Cyborg Barracks</li>', $result);
		$this->assertStringNotContainsString('(113, 179)', $result);
	}

	#[Test]
	#[TestDox('F19 An object is its name in <strong>, its QL range and its location')]
	public function f19Object(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip'), 'target' => self::use('tower', false), 'skills' => []], resultQl: 'source'),
		]));
		$this->assertStringContainsString('<strong>Control Tower</strong> @ QL 1-300', $result);
	}

	#[Test]
	#[TestDox('F19.1 F24.1 An object with a complete location is a waypoint, not in <strong>')]
	public function f19Dot1Waypoint(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip'), 'target' => self::use('monitor', false), 'skills' => []], resultQl: 'source'),
		]));
		$this->assertStringContainsString('<waypoint x="1328" y="583" pf="4005">Chimera Monitor</waypoint> in Inferno Burning Marshes', $result);
		$this->assertStringNotContainsString('<strong>Chimera Monitor</strong>', $result);
	}

	#[Test]
	#[TestDox('F19.3 F24.2 An object with a playfield without coordinates is in <strong>, followed by the playfield')]
	public function f19Dot3PlayfieldOnly(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip'), 'target' => self::use('altar', false), 'skills' => []], resultQl: 'source'),
		]));
		$this->assertStringContainsString('<strong>Altar</strong> in Inferno Burning Marshes', $result);
	}

	#[Test]
	#[TestDox('F20 An NPC is its name in <strong>, its level range and its location')]
	public function f20Npc(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip'), 'target' => self::use('defender', false), 'skills' => []], resultQl: 'source'),
		]));
		$this->assertStringContainsString('<strong>Defender of the Three</strong> @ level 50+ in Temple of the Three Winds', $result);
	}

	#[Test]
	#[TestDox('F21.3 An item not in the item database is "Item {lowId} (Item not in game!)"')]
	public function f21Dot3NotInGame(): void {
		$result = self::render(self::recipe([
			self::step('lowrecoil', ['source' => self::use('missing'), 'target' => self::use('pistol'), 'skills' => []]),
		]));
		$this->assertStringContainsString('<li>1× Item 100001 <error>(Item not in game!)</error></li>', $result);
		$this->assertStringContainsString('Item 100001 <error>(Item not in game!)</error>' . self::PLUS, $result);
	}

	#[Test]
	#[TestDox('F23.1 A range with only a highest value is "@ {unit} up to {max}"')]
	public function f23Dot1UpTo(): void {
		$result = self::render(self::recipe([
			self::step('freed', ['source' => self::use('chip'), 'target' => self::use('guard', false), 'skills' => []], resultQl: 'source'),
		]));
		$this->assertStringContainsString('<strong>Guard</strong> @ level up to 100', $result);
	}

	// ------------------------------------------------------------------
	// 4 Meta recipes
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('M1 M2 A meta recipe is titled with its name and holds the header, the parts and its notes')]
	public function m1Meta(): void {
		$result = self::renderMeta('{"name": "Pocket Bosses", "notes": "Meta notes."}', [self::row(1_672, 'Crystal Filled by the Source')]);
		$this->assertMatchesRegularExpression(
			'#<window id="window1" title="Pocket Bosses">\s*<dl>.*?</dl>\s*<section title="Choose a recipe">.*?</section>\s*<section title="Notes">\s*Meta notes\.\s*</section>\s*</window>#s',
			$result,
		);
		$this->assertStringNotContainsString('<pagebreak/>', $result);
	}

	#[Test]
	#[TestDox('M4 M5 M6 Every part is a command, a meta part says "(several recipes)", an incomplete one "(incomplete)"')]
	public function m4Parts(): void {
		$result = self::renderMeta('{"name": "Pocket Bosses"}', [
			self::row(1_672, 'Crystal Filled by the Source'),
			self::row(1_511, 'Pocket Boss A', meta: true),
			self::row(1_512, 'Pocket Boss B'),
		], [1_512 => true]);
		$this->assertMatchesRegularExpression(
			'#<ul>\s*<li><cmd label="Crystal Filled by the Source">recipe 1672</cmd></li>'
			. '\s*<li><cmd label="Pocket Boss A">recipe 1511</cmd> \(several recipes\)</li>'
			. '\s*<li><cmd label="Pocket Boss B">recipe 1512</cmd> \(<red>incomplete</red>\)</li>\s*</ul>#',
			$result,
		);
	}

	#[Test]
	#[TestDox('M3 A meta recipe with items and without parts has no "Choose a recipe"')]
	public function m3NoSection(): void {
		$result = self::renderMeta('{"name": "Pocket Bosses", "items": {"x": {"lowId": 150922, "highId": 150922, "ql": 10}}}', []);
		$this->assertStringNotContainsString('Choose a recipe', $result);
	}

	#[Test]
	#[TestDox('M7 Without parts and items, the section says there are no recipes yet')]
	public function m7NoParts(): void {
		$this->assertMatchesRegularExpression(
			'#<section title="Choose a recipe">\s*There are no recipes for this yet\.\s*</section>#',
			self::renderMeta('{"name": "Crepuscule Armor"}', []),
		);
	}

	// ------------------------------------------------------------------
	// 6 !filigree
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('G3 The steps without a window are the ways of each step, without the section around them')]
	public function g3StepsWithoutWindow(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::basic());
		$steps = self::renderer()->renderSteps($recipe, null);
		$this->assertCount(1, $steps);
		$aoxml = self::export(B::document(...$steps[0]));
		$this->assertStringContainsString(self::TOOL . self::PLUS . self::PISTOL . self::EQUALS . self::LOWRECOIL . "\nSkills: none", $aoxml);
		$this->assertStringNotContainsString('<section', $aoxml);
	}

	#[Test]
	#[TestDox('G3.9 A text after the COMBINE of a step follows the results')]
	public function g3Dot9TextAfterCombine(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::basic());
		$steps = self::renderer()->renderSteps($recipe, null, [0 => ' for Platinum']);
		$this->assertStringContainsString(self::LOWRECOIL . " for Platinum\n", self::export(B::document(...$steps[0])));
	}

	#[Test]
	#[TestDox('G3.9 The warnings of a step come before its ways, with a given QL')]
	public function g3Dot9WarningsBeforeWays(): void {
		$recipe = (new RecipeParser())->parseRecipe(self::glyphFromChip());
		$steps = self::renderer()->renderSteps($recipe, QlResolver::resolve($recipe, 250));
		$this->assertMatchesRegularExpression('#<warning>.*is needed in QL 250.*</warning>.*' . preg_quote(self::TOOL, '#') . '#s', self::export(B::document(...$steps[0])));
	}


	// ------------------------------------------------------------------
	// Preferences
	// ------------------------------------------------------------------

	#[Test]
	#[TestDox('W6 The window ends with a footer that points to !recipecfg')]
	public function w6Footer(): void {
		$this->assertMatchesRegularExpression(
			'#<footer>Use <cmd>recipecfg</cmd> to tailor the display of recipes to your needs\.</footer>\s*</window>$#',
			self::render(self::basic()),
		);
	}

	#[Test]
	#[TestDox('F1.6 With recipe-limits hide, a way has no limit lines')]
	public function f1Dot6HiddenLimits(): void {
		$skills = [['skillId' => 125, 'factor' => 3, 'of' => 'target']];
		$this->assertStringContainsString('<i>Source: QL at least 25% of the QL of the target</i>', self::render(self::fromMinimum($skills)));
		$result = self::render(self::fromMinimum($skills), display: new RecipeDisplay(steps: ItemDisplay::TextOnly, limits: false));
		$this->assertStringNotContainsString('<i>Source:', $result);
		$this->assertStringContainsString(self::TOOL . ' @ QL 10+', $result);
	}

	#[Test]
	#[TestDox('F1.7 F4.7 F4.10 Vertical: one line per use and result, the limits after the use')]
	public function f4Dot7Vertical(): void {
		$result = self::render(self::fromMinimum([['skillId' => 125, 'factor' => 3, 'of' => 'target']]), display: self::vertical());
		$this->assertStringContainsString(
			self::TOOL . " @ QL 10+ <i>(QL at least 25% of the QL of the target)</i>\n"
			. "\t\t<strong>+</strong>\n"
			. "\t\t<item id=\"136624/136625\" ql=\"1\">Notum Fragment</item> @ QL 1+\n"
			. "\t\t<strong>=</strong>\n"
			. "\t\t<item id=\"136622/136623\" ql=\"1\">Notum Chip</item> @ QL 1+\n",
			$result,
		);
		$this->assertStringNotContainsString('<i>Source:', $result);
	}

	#[Test]
	#[TestDox('F4.10 Vertical with recipe-limits hide: no limits after the use')]
	public function f4Dot10VerticalWithoutLimits(): void {
		$display = new RecipeDisplay(steps: ItemDisplay::TextOnly, layout: StepLayout::Vertical, limits: false);
		$result = self::render(self::fromMinimum([['skillId' => 125, 'factor' => 3, 'of' => 'target']]), display: $display);
		$this->assertStringContainsString(self::TOOL . " @ QL 10+\n", $result);
		$this->assertStringNotContainsString('(QL at least', $result);
	}

	#[Test]
	#[TestDox('F4.8 Vertical: several results each on a line, with a + line between them')]
	public function f4Dot8VerticalResults(): void {
		$result = self::render(self::recipe([[
			'results' => [['item' => 'lowrecoil'], ['item' => 'crystal']],
			'ways' => [['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []]],
		]]), display: self::vertical());
		$this->assertStringContainsString(
			"<strong>=</strong>\n\t\t" . self::LOWRECOIL . "\n\t\t<strong>+</strong>\n\t\t<item id=\"116804\" ql=\"179\">Nano Crystal (A Maker's Touch)</item>",
			$result,
		);
	}

	#[Test]
	#[TestDox('F4.9 Vertical: a way without a target starts with "Use (right-click) "')]
	public function f4Dot9VerticalUse(): void {
		$result = self::render(self::recipe([[
			'result' => ['item' => 'lowrecoil'],
			'ways' => [['use' => self::use('pistol'), 'skills' => []]],
		]]), display: self::vertical());
		$this->assertStringContainsString('Use (right-click) ' . self::PISTOL . "\n\t\t<strong>=</strong>\n\t\t" . self::LOWRECOIL, $result);
	}

	#[Test]
	#[TestDox('F4.11 Vertical: NODROP follows the line of its result')]
	public function f4Dot11VerticalNodrop(): void {
		$result = self::render(self::recipe([
			self::step('augmented', ['source' => self::use('tool', false), 'target' => self::use('cannon'), 'skills' => []]),
		]), display: self::vertical());
		$this->assertStringContainsString("<strong>=</strong>\n\t\t<item id=\"202278\" ql=\"80\">Augmented Hellfury Assault Cannon</item> <red>NODROP</red>", $result);
	}

	#[Test]
	#[TestDox('F4.12 F9.6 Vertical, one line: the skills follow the last result after " - "')]
	public function f4Dot12VerticalSkills(): void {
		$skills = [['skillId' => 125, 'factor' => 3, 'of' => 'target'], ['skillId' => 126, 'value' => 5]];
		$result = self::render(self::fromMinimum($skills), display: self::vertical(SkillsDisplay::OneLine));
		$this->assertStringContainsString('Notum Chip</item> @ QL 1+ - Skills: ME <strong>3-600</strong> | EE <strong>5</strong>', $result);
	}

	#[Test]
	#[TestDox('F4.12 Vertical, detailed: the skills stay below the results')]
	public function f4Dot12VerticalDetailedSkills(): void {
		$result = self::render(self::fromMinimum([['skillId' => 125, 'value' => 5]]), display: self::vertical());
		$this->assertStringContainsString("Notum Chip</item> @ QL 1+\n\t\tSkill: Mechanical Engineering <strong>5</strong>", $result);
	}

	#[Test]
	#[TestDox('F1.8 F4.13 Horizontal with icons above: the combine is a table, icons above the items')]
	public function f4Dot13IconTable(): void {
		$result = self::render(self::glyphFromChip(), display: new RecipeDisplay(steps: ItemDisplay::IconAbove));
		$this->assertStringContainsString(
			"<table>\n"
			. "\t\t\t<tr><td><icon id=\"41157\"/></td><td></td><td><icon id=\"1001\"/></td><td></td><td><icon id=\"2001\"/></td></tr>\n"
			. "\t\t\t<tr><td>" . self::TOOL . '</td><td><strong>+</strong></td><td><item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+</td><td><strong>=</strong></td><td><item id="152027/152028" ql="1">Grey Glyph of Shere</item> @ QL 1-200',
			$result,
		);
		$this->assertMatchesRegularExpression('#</table>\s*Skills: none#', $result);
	}

	#[Test]
	#[TestDox('F4.13 An item without an icon gets an empty cell above it')]
	public function f4Dot13NoIcon(): void {
		$result = self::render(self::basic(['notes' => null], [], ['source' => self::use('iapu')]), display: new RecipeDisplay(steps: ItemDisplay::IconAbove));
		$this->assertStringContainsString('<tr><td></td><td></td><td><icon id="11713"/></td><td></td><td><icon id="22906"/></td></tr>', $result);
	}

	#[Test]
	#[TestDox('F6.4 F6.7 With the defaults, only items that are not used up are marked, with " (not used up)"')]
	public function f6Dot7DefaultMark(): void {
		$result = self::render(self::glyphFromChip());
		$this->assertStringContainsString('1× ' . self::TOOL . ' (not used up) - ', $result);
		$this->assertStringContainsString('1× <item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+ - made', $result);
	}

	#[Test]
	#[TestDox('F6.7 The style none leaves the items of its kind without a mark')]
	public function f6Dot7NoneStyle(): void {
		$result = self::render(self::glyphFromChip(), display: new RecipeDisplay(steps: ItemDisplay::TextOnly, consumedStyle: MarkStyle::SuffixText, notConsumedStyle: MarkStyle::None));
		$this->assertStringContainsString('1× ' . self::TOOL . ' - ', $result);
		$this->assertStringContainsString('Notum Chip</item> @ QL 1+ (used up) - made', $result);
	}

	#[Test]
	#[TestDox('F6.8 F6.9 F6.10 The styles of a mark, always before the sources, symbols as emojis')]
	public function f6Dot8Styles(): void {
		$both = static fn (MarkStyle $consumed, MarkStyle $not): string => self::render(
			self::glyphFromChip(),
			display: new RecipeDisplay(steps: ItemDisplay::TextOnly, consumedStyle: $consumed, notConsumedStyle: $not),
		);
		$result = $both(MarkStyle::SuffixSymbol, MarkStyle::Parentheses);
		$this->assertStringContainsString('1× (' . self::TOOL . ') - sold', $result);
		$this->assertStringContainsString('Notum Chip</item> @ QL 1+ <red><emoji alt="×">✗</emoji></red> - made', $result);
		$result = $both(MarkStyle::PrefixSymbol, MarkStyle::PrefixSymbol);
		$this->assertStringContainsString('1× <green><emoji alt="√">✓</emoji></green> ' . self::TOOL . ' - sold', $result);
		$this->assertStringContainsString('1× <red><emoji alt="×">✗</emoji></red> <item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+ - made', $result);
		$result = $both(MarkStyle::Parentheses, MarkStyle::SuffixSymbol);
		$this->assertStringContainsString('1× ' . self::TOOL . ' <green><emoji alt="√">✓</emoji></green> - sold', $result);
		$this->assertStringContainsString('1× (<item id="136622/136623" ql="1">Notum Chip</item> @ QL 1+) - made', $result);
	}

	#[Test]
	#[TestDox('F9.6 F9.7 One line: "Skill: " and the abbreviation, as a line of the way')]
	public function f9Dot6OneSkill(): void {
		$result = self::render(self::fromMinimum([['skillId' => 125, 'value' => 5]]), display: new RecipeDisplay(steps: ItemDisplay::TextOnly, skills: SkillsDisplay::OneLine));
		$this->assertStringContainsString("\n\t\tSkill: ME <strong>5</strong>\n", $result);
	}

	#[Test]
	#[TestDox('F9.6 One line: several skills joined with " | ", without notes and without a list')]
	public function f9Dot6SeveralSkills(): void {
		$skills = [['skillId' => 125, 'factor' => 3, 'of' => 'target'], ['skillId' => 126, 'value' => 5]];
		$result = self::render(self::fromMinimum($skills), display: new RecipeDisplay(steps: ItemDisplay::TextOnly, skills: SkillsDisplay::OneLine));
		$this->assertStringContainsString('Skills: ME <strong>3-600</strong> | EE <strong>5</strong>', $result);
		$this->assertStringNotContainsString('<dl', substr($result, (int)strpos($result, 'Step 1')));
		$this->assertStringNotContainsString('× the QL of', $result);
	}

	#[Test]
	#[TestDox('F9.6 One line keeps "Skills: none"')]
	public function f9Dot6NoSkills(): void {
		$this->assertStringContainsString('Skills: none', self::render(self::basic(), display: new RecipeDisplay(steps: ItemDisplay::TextOnly, skills: SkillsDisplay::OneLine)));
	}

	#[Test]
	#[TestDox('F21.4 recipe-steps applies to the Steps, recipe-ingredients to the Ingredients')]
	public function f21Dot4Areas(): void {
		$result = self::render(self::glyphFromChip(), display: new RecipeDisplay(steps: ItemDisplay::TextOnly, ingredients: ItemDisplay::IconLeft));
		$this->assertStringContainsString('1× <item id="150922" ql="10" icon="41157">Screwdriver</item> (not used up)', $result);
		$this->assertStringContainsString('<section title="Step 1">' . "\n\t\t" . self::TOOL, $result);
	}

	#[Test]
	#[TestDox('F21.5 An item without an icon and the links to single QLs of a family stay text')]
	public function f21Dot5Text(): void {
		$result = self::render(self::glyphFromChip(), display: new RecipeDisplay(steps: ItemDisplay::IconLeft));
		$this->assertStringContainsString('<item id="152027/152028" ql="1" icon="2001">Grey Glyph of Shere</item> @ QL 1-200 [<item id="152027/152028" ql="1">1</item>]', $result);
		$result = self::render(self::basic([], [], ['source' => self::use('iapu')]), display: new RecipeDisplay(steps: ItemDisplay::IconLeft));
		$this->assertStringContainsString('<item id="257959" ql="250">Inertial Adjustment Processing Unit</item><strong> + </strong>', $result);
	}

	#[Test]
	#[TestDox('F21.6 icon-left: the item has its icon')]
	public function f21Dot6IconLeft(): void {
		$result = self::render(self::basic(), display: new RecipeDisplay(steps: ItemDisplay::IconLeft));
		$this->assertStringContainsString('<item id="150922" ql="10" icon="41157">Screwdriver</item><strong> + </strong>', $result);
	}

	#[Test]
	#[TestDox('F21.7 F21.9 icon-only: the item shows only its icon, its QL stays behind it')]
	public function f21Dot7IconOnly(): void {
		$result = self::render(self::glyphFromChip(), display: new RecipeDisplay(steps: ItemDisplay::IconOnly));
		$this->assertStringContainsString('<item id="136622/136623" ql="1" icon="1001" show="icon">Notum Chip</item> @ QL 1+<strong> = </strong>', $result);
	}

	#[Test]
	#[TestDox('F21.8 icon-above outside a table: the icon and a line break before the link')]
	public function f21Dot8IconAbove(): void {
		$result = self::render(self::glyphFromChip(), display: new RecipeDisplay(steps: ItemDisplay::TextOnly, ingredients: ItemDisplay::IconAbove));
		$this->assertStringContainsString("1× <icon id=\"41157\"/>\n\t\t\t\t" . self::TOOL . ' (not used up)', $result);
	}

	#[Test]
	#[TestDox('S6 A result is linked at the highest QL the recipe allows')]
	public function s6ResultLink(): void {
		$this->assertSame(
			' [<item id="257109" ql="300">result</item>]',
			self::resultLinks(self::basic()),
		);
	}

	#[Test]
	#[TestDox('S6 With a QL, the result is linked at that QL if it exists in it')]
	public function s6ResultLinkAtQl(): void {
		$recipe = self::recipe([
			self::step('blaster', ['source' => self::use('glyph'), 'target' => self::use('pistol'), 'skills' => []]),
		]);
		$this->assertStringContainsString('ql="150">result</item>', self::resultLinks($recipe, 150));
		$this->assertSame(self::resultLinks($recipe), self::resultLinks($recipe, 99), 'made in QL 100-300 only');
	}

	#[Test]
	#[TestDox('S6 The result is linked with the part of its family that QL falls in')]
	public function s6ResultLinkInFamily(): void {
		$this->assertSame(
			' [<item id="214191" ql="300">result</item>]',
			self::resultLinks(self::recipe([
				self::step('blaster', ['source' => self::use('glyph'), 'target' => self::use('pistol'), 'skills' => []]),
			])),
		);
	}

	#[Test]
	#[TestDox('S6 Several results are counted')]
	public function s6SeveralResults(): void {
		$this->assertSame(
			' [<item id="257109" ql="300">result 1</item>] [<item id="116804" ql="179">result 2</item>]',
			self::resultLinks(self::recipe([[
				'results' => [['item' => 'lowrecoil'], ['item' => 'crystal']],
				'ways' => [['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []]],
			]])),
		);
	}

	#[Test]
	#[TestDox('S6 A result that is not in the game gets no link')]
	public function s6NoLinkWithoutItem(): void {
		$this->assertSame('', self::resultLinks(self::recipe([
			self::step('missing', ['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []]),
		])));
	}

	// ------------------------------------------------------------------
	// Recipes
	// ------------------------------------------------------------------

	/**
	 * tool + pistol = lowrecoil, with the skills none
	 *
	 * @param array<string,mixed> $recipe Fields to add to the recipe
	 * @param array<string,mixed> $step   Fields to add to the step
	 * @param array<string,mixed> $way    Fields to add to or replace in the way
	 */
	private static function basic(array $recipe=[], array $step=[], array $way=[]): string {
		return self::recipe([
			self::step('lowrecoil', [...['source' => self::use('tool', false), 'target' => self::use('pistol'), 'skills' => []], ...$way], $step),
		], $recipe);
	}

	/** tool + chip = glyph, the glyph in the QL of the chip */
	private static function glyphFromChip(): string {
		return self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []]),
		]);
	}

	/**
	 * tool (at least 25% of the fragment) + fragment = chip, in the QL of the fragment, with $skills;
	 * chip (at least the QL of the liquid) + liquid = glyph: the chip and the fragment are only needed in their lowest QL
	 *
	 * @param list<array<string,mixed>> $skills
	 */
	private static function fromMinimum(array $skills): string {
		return self::recipe([
			self::step('chip', ['source' => self::use('tool', false, ['minQl' => ['factor' => 0.25, 'of' => 'target']]), 'target' => self::use('fragment'), 'skills' => $skills]),
			self::step('glyph', ['source' => self::use('chip', true, ['minQl' => ['factor' => 1, 'of' => 'target']]), 'target' => self::use('liquid'), 'skills' => []]),
		]);
	}

	/** tool + liquid = crystal, which exists in QL 179 only, in the QL of the liquid */
	private static function crystalFromLiquid(): string {
		return self::recipe([[
			'result' => ['item' => 'crystal', 'ql' => ['sameAs' => 'target']],
			'ways' => [[
				'source' => self::use('tool', false),
				'target' => self::use('liquid'),
				'skills' => [['skillId' => 125, 'factor' => 2, 'of' => 'target']],
			]],
		]]);
	}

	/** tool + fragment or tool + chip = glyph */
	private static function fragmentOrChip(): string {
		return self::recipe([
			self::step('glyph', ['source' => self::use('tool', false), 'target' => self::use('fragment'), 'skills' => []], [], [
				['source' => self::use('tool', false), 'target' => self::use('chip'), 'skills' => []],
			]),
		]);
	}

	/**
	 * A recipe "Test" with the items its steps use
	 *
	 * @param list<array<string,mixed>>         $steps
	 * @param array<string,mixed>               $fields Fields to add to the recipe
	 * @param array<string,array<string,mixed>> $items  Items to add to or replace in ITEMS
	 */
	private static function recipe(array $steps, array $fields=[], array $items=[]): string {
		$all = [...self::ITEMS, ...$items];
		$used = [];
		foreach ($steps as $step) {
			foreach ([$step['result'] ?? null, ...($step['results'] ?? [])] as $result) {
				if (is_array($result) && isset($result['item']) && is_string($result['item'])) {
					$used[$result['item']] = $all[$result['item']];
				}
			}
			assert(is_array($step['ways']));
			foreach ($step['ways'] as $way) {
				assert(is_array($way));
				foreach (['source', 'target', 'use'] as $side) {
					if (isset($way[$side]) && is_array($way[$side]) && is_string($way[$side]['item'])) {
						$used[$way[$side]['item']] = $all[$way[$side]['item']];
					}
				}
			}
		}
		return json_encode(['name' => 'Test', ...$fields, 'items' => $used, 'steps' => $steps], \JSON_THROW_ON_ERROR);
	}

	/**
	 * A step with one or more ways
	 *
	 * @param array<string,mixed>       $way      The first way
	 * @param array<string,mixed>       $fields   Fields to add to the step
	 * @param list<array<string,mixed>> $more     The other ways
	 * @param ?string                   $resultQl The side whose QL the result has, null for none
	 *
	 * @return array<string,mixed>
	 */
	private static function step(string $result, array $way, array $fields=[], array $more=[], ?string $resultQl='target'): array {
		$sameAs = isset($resultQl, self::ITEMS[$result]['minQl']) ? ['ql' => ['sameAs' => $resultQl]] : [];
		return [...$fields, 'result' => ['item' => $result, ...$sameAs], 'ways' => [$way, ...$more]];
	}

	/**
	 * @param array<string,mixed> $fields QL limits
	 *
	 * @return array<string,mixed>
	 */
	private static function use(string $item, bool $consumed=true, array $fields=[]): array {
		return ['item' => $item, 'consumed' => $consumed, ...$fields];
	}

	private static function row(int $id, string $name, bool $meta=false): Recipe {
		return new Recipe(id: $id, name: $name, author: 'Nadyita', meta: $meta, complete: true, definition: '{}');
	}

	// ------------------------------------------------------------------
	// Rendering
	// ------------------------------------------------------------------

	/** The AoXML of a recipe, trimmed, without the popup link to its window */
	/** The vertical layout, with $skills */
	private static function vertical(SkillsDisplay $skills=SkillsDisplay::Detailed): RecipeDisplay {
		return new RecipeDisplay(steps: ItemDisplay::TextOnly, layout: StepLayout::Vertical, skills: $skills);
	}

	private static function render(string $json, ?int $ql=null, bool $check=false, ?Recipe $parent=null, int $id=1, ?RecipeDisplay $display=null): string {
		$recipe = (new RecipeParser())->parseRecipe($json);
		$qls = isset($ql) ? QlResolver::resolve($recipe, $ql) : null;
		return self::export(self::renderer($check, $display)->render($id, $recipe, $parent, $qls));
	}

	/**
	 * @param list<Recipe>    $parts
	 * @param array<int,true> $incomplete
	 */
	private static function renderMeta(string $json, array $parts, array $incomplete=[]): string {
		$meta = (new RecipeParser())->parse($json);
		self::assertInstanceOf(MetaRecipeDefinition::class, $meta);
		return self::export(self::renderer()->renderMeta(1, $meta, null, $parts, $incomplete));
	}

	private static function export(Content|WindowBuilder $content): string {
		$document = match (true) {
			$content instanceof Document => $content,
			$content instanceof WindowBuilder => $content->asDocument(),
			default => B::document($content),
		};
		$aoxml = (new AoXmlSerializer())->export($document, new RenderContext(new ArrayPlaceholderProvider([])));
		return trim(preg_replace('#^<popup window="window1">[^<]*</popup>\s*#', '', $aoxml));
	}

	/** The AoXML of the RESULT-LINKS of a recipe, empty if it has none */
	private static function resultLinks(string $json, ?int $ql=null): string {
		$links = self::renderer()->resultLinks((new RecipeParser())->parseRecipe($json), $ql);
		if ($links === null) {
			return '';
		}
		$aoxml = (new AoXmlSerializer())->export(B::document(B::p($links)), new RenderContext(new ArrayPlaceholderProvider([])));
		return rtrim($aoxml, "\n");
	}

	private static function renderer(bool $check=false, ?RecipeDisplay $display=null): RecipeRenderer {
		return new RecipeRenderer(
			lookup: new FakeRecipeLookup(),
			parseNotes: static fn (string $aoxml): Document => (new AoXmlParser(WidgetRegistry::withBuiltins()))->parse($aoxml),
			parseInline: static fn (string $aoxml): InlineContent => B::text(strip_tags($aoxml)),
			check: $check,
			display: $display ?? new RecipeDisplay(steps: ItemDisplay::TextOnly),
		);
	}
}
