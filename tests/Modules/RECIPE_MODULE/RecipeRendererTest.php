<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Document, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Widget\WidgetRegistry;
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemSources, MetaRecipeDefinition, QlResolver, RecipeParser};
use Nadybot\Modules\RECIPE_MODULE\{Recipe, RecipeFileFormat, RecipeRenderer};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RecipeRenderer::class)]
class RecipeRendererTest extends TestCase {
	#[Test]
	public function showsTheIngredientsAndSteps(): void {
		$result = self::render('779.json');
		$this->assertStringContainsString('<window id="window1" title="Recipe for Perfected Diamondine Kick Pistol">', $result);
		$this->assertMatchesRegularExpression('#<dt>Recipe Id</dt>\s*<dd><strong>779</strong></dd>#', $result);
		$this->assertMatchesRegularExpression('#<dt>Author</dt>\s*<dd><strong>Illork</strong></dd>#', $result);
		$this->assertStringContainsString('<li>1× <item id="150922" ql="10">Screwdriver</item> (not used up)</li>', $result);
		$this->assertStringContainsString('<li>1× <item id="257959" ql="250">Inertial Adjustment Processing Unit</item></li>', $result);
		$this->assertStringContainsString('<section title="Step 2">', $result);
		$this->assertStringContainsString(
			'<item id="150922" ql="10">Screwdriver</item><strong> + </strong><item id="257109" ql="300">Low Recoil Diamondine Kick Pistol</item><strong> = </strong><item id="301901" ql="300">Perfected Diamondine Kick Pistol</item>',
			$result,
		);
		$this->assertMatchesRegularExpression(
			'#Skills:\s*<indent>\s*<ul>\s*<li><skill id="158">Weapon Smithing</skill> <strong>2250</strong></li>\s*<li><skill id="125">Mechanical Engineering</skill> <strong>2175</strong></li>#',
			$result,
		);
	}

	#[Test]
	public function showsAlternativesAndSkillsWithoutValue(): void {
		$result = self::render('102.json');
		$this->assertMatchesRegularExpression('#<li>\s*1× <item id="136624/136625" ql="200">Notum Fragment</item> \(QL 1-200\)\s*<strong>or</strong> 1× <item id="136622/136623" ql="200">Notum Chip</item> \(QL 1-200\)\s*</li>#', $result);
		$this->assertStringNotContainsString('For step', $result);
		$this->assertMatchesRegularExpression('#</indent>\s*<strong>OR</strong>\s*<item id="136622/136623" ql="200">Notum Chip</item>#', $result);
		$this->assertMatchesRegularExpression('#Skills:\s*<indent>\s*<ul>\s*<li><skill id="160">Nano Programming</skill></li>\s*<li><skill id="163">Chemistry</skill></li>#', $result);
		$this->assertStringContainsString('<section title="Notes">', $result);
	}

	#[Test]
	public function qlLimitsAreShortWhenTheyAreNumbers(): void {
		$rule = '"minQl": { "factor": 0.5, "of": "target" }';
		$this->assertStringContainsString('Notum Chip</item> (QL 1-200) (QL 20-50)', self::renderJson(str_replace($rule, '"minQl": 20, "maxQl": 50', QlResolverTest::CHAIN)));
		$this->assertStringContainsString('Notum Chip</item> (QL 1-200) (QL 20+)', self::renderJson(str_replace($rule, '"minQl": 20', QlResolverTest::CHAIN)));
		$this->assertStringContainsString('Notum Chip</item> (QL 1-200) (QL at most 50)', self::renderJson(str_replace($rule, '"maxQl": 50', QlResolverTest::CHAIN)));
		$this->assertMatchesRegularExpression(
			'#Notum Chip</item> \(QL 1-200\)<strong> \+ </strong>[^\n]*\n\s*<i>Source: QL at least 0\.5 × the QL of the target</i>#',
			self::renderJson(QlResolverTest::CHAIN),
		);
	}

	#[Test]
	public function aSingleSkillStaysOnTheLine(): void {
		$this->assertStringContainsString(
			'Skills: <skill id="163">Chemistry</skill> <strong>484</strong>',
			self::renderForQl(QlResolverTest::CHAIN, 121),
		);
	}

	#[Test]
	public function marksItemsThatAreNotInTheGame(): void {
		$this->assertStringContainsString(
			'1× Item 164952 <error>(Item not in game!)</error>',
			self::render('102.json'),
		);
	}

	#[Test]
	public function showsTheMetaRecipeAPartBelongsTo(): void {
		$parent = new Recipe(id: 36, name: 'Crepuscule Armor', author: '', recipe: '{}', date: 0, format: RecipeFileFormat::Meta);
		$this->assertMatchesRegularExpression(
			'#<dt>Part of</dt>\s*<dd><cmd label="Crepuscule Armor">recipe 36</cmd></dd>#',
			self::render('779.json', $parent),
		);
		$this->assertStringNotContainsString('Part of', self::render('779.json'));
	}

	#[Test]
	public function aMetaRecipeListsItsParts(): void {
		$meta = (new RecipeParser())->parse('{"name": "Crepuscule Armor", "notes": "Very nice armor."}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$parts = [
			new Recipe(id: 793, name: 'Infantry Crepuscule Armor', author: '', recipe: '{}', date: 0, format: RecipeFileFormat::Meta, part_of: 36),
			new Recipe(id: 798, name: 'Infantry Crepuscule Leather Jacket', author: '', recipe: '{}', date: 0, format: RecipeFileFormat::Json, part_of: 36),
		];
		$result = self::export(self::renderer()->renderMeta(36, $meta, null, $parts)->asDocument());
		$this->assertStringContainsString('<window id="window1" title="Crepuscule Armor">', $result);
		$this->assertStringContainsString('<li><cmd label="Infantry Crepuscule Armor">recipe 793</cmd> (several recipes)</li>', $result);
		$this->assertStringContainsString('<li><cmd label="Infantry Crepuscule Leather Jacket">recipe 798</cmd></li>', $result);
		$this->assertStringContainsString('Very nice armor.', $result);
	}

	#[Test]
	public function aMetaRecipeDoesNotShowItsItems(): void {
		$meta = (new RecipeParser())->parse('{"name": "Ofab Weapons", "notes": "See <cmd>ofabweapons</cmd>.", "items": {"tool": {"lowId": 150922, "highId": 150922, "ql": 10}}}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$result = self::export(self::renderer()->renderMeta(591, $meta, null, [])->asDocument());
		$this->assertStringNotContainsString('Choose a recipe', $result);
		$this->assertStringNotContainsString('There are no recipes for this yet.', $result);
		$this->assertStringContainsString('<cmd>ofabweapons</cmd>', $result);
		$this->assertStringNotContainsString('Items', $result);
		$this->assertStringNotContainsString('Screwdriver', $result);
	}

	#[Test]
	public function objectsAndNpcsAreShownWithWhereTheyAre(): void {
		$result = self::render('world.json');
		$this->assertMatchesRegularExpression(
			'#<section title="You also need">\s*<ul>\s*<li>\s*<strong>Control Tower</strong> \(QL 100\+\)\s*Any side works.\s*</li>\s*'
			. '<li><strong>Defender of the Three</strong> \(level 50\+\) in Temple of the Three Winds</li>#',
			$result,
		);
		$this->assertStringContainsString('<strong>Chimera Monitor</strong> in Inferno Burning Marshes (1328, 583)', $result);
		$this->assertStringContainsString('<strong>Altar</strong> in Greater Tir County', $result);
		$this->assertMatchesRegularExpression('#<strong>Control Tower</strong> \(QL 100\+\)<strong> = </strong>[^\n]*\n\s*<i>Target: QL at least 1 × the QL of the source</i>#', $result);
		$this->assertDoesNotMatchRegularExpression('#<section title="Ingredients">(?:(?!</section>).)*Control Tower#s', $result);
	}

	#[Test]
	public function aUsedItemIsRightClicked(): void {
		$result = self::render('use.json');
		$this->assertStringContainsString('Use (right-click) Item 302080', $result);
		$this->assertStringContainsString('<strong>2 × QL</strong> of the used item', $result);
	}

	#[Test]
	public function aStepShowsAllOfItsResults(): void {
		$this->assertStringContainsString(
			'Use (right-click) Item 274728 <error>(Item not in game!)</error><strong> = </strong>Item 274649 <error>(Item not in game!)</error><strong> + </strong>Item 274647',
			self::render('results.json'),
		);
	}

	#[Test]
	public function ingredientsSayWhereToGetThem(): void {
		$result = self::render('779.json', withSources: true);
		$this->assertStringContainsString('Screwdriver</item> (not used up): sold in Basic Tradeskill Store (QL 1-200)</li>', $result);
		$result = self::render('102.json', withSources: true);
		$this->assertMatchesRegularExpression(
			'#Notum Fragment</item> \(QL 1-200\) \(drops from Many mobs, Guarding the Source quest in Inferno \(\[Ask Ergo\.\]\), '
			. 'found in Temple of the Three Winds in Greater Tir County \(1200, 3000\), or \[Get them from recipe 102\.\]\)\s*<strong>or</strong> 1× #',
			$result,
		);
	}

	#[Test]
	public function ingredientsSayWhichOtherRecipesMakeThem(): void {
		$makers = [257_959 => [779, 900], 150_922 => [901, 902]];
		$result = self::render('779.json', withSources: true, makers: $makers);
		$this->assertStringContainsString('Inertial Adjustment Processing Unit</item> [<cmd label="recipe">recipe 900</cmd>]</li>', $result);
		$this->assertStringContainsString(
			'Screwdriver</item> (not used up): sold in Basic Tradeskill Store (QL 1-200) [<cmd label="recipe">recipe 901</cmd>] [<cmd label="recipe">recipe 902</cmd>]</li>',
			$result,
		);
		$this->assertStringNotContainsString('recipe 779', $result);
	}

	#[Test]
	public function aRecipeMakingAnAlternativeIsALinkAfterIt(): void {
		$this->assertStringContainsString(
			'1× <item id="136622/136623" ql="200">Notum Chip</item> (QL 1-200) [<cmd label="recipe">recipe 903</cmd>]',
			self::render('102.json', makers: [136_622 => [903]]),
		);
	}

	#[Test]
	public function forAQlTheSkillsAndQlsAreComputed(): void {
		$result = self::renderForQl(QlResolverTest::CHAIN, 121);
		$this->assertStringContainsString('<window id="window1" title="Recipe for Stabilized Nanobots (QL 121)">', $result);
		$this->assertStringContainsString('<li>1× <item id="136624/136625" ql="121">Notum Fragment</item> (QL 121)</li>', $result);
		$this->assertStringContainsString('<li>1× <item id="136622/136623" ql="61">Notum Chip</item> (QL 61+)</li>', $result);
		$this->assertStringContainsString(
			'<item id="136622/136623" ql="61">Notum Chip</item> (QL 61+)<strong> + </strong><item id="164953/164954" ql="121">Activated OT Metamorphing Liquid Nanobots</item> (QL 121)',
			$result,
		);
		$this->assertMatchesRegularExpression(
			'#Skills:\s*<indent>\s*<ul>\s*<li><skill id="160">Nano Programming</skill> <strong>545</strong></li>\s*<li><skill id="125">Mechanical Engineering</skill> <strong>153</strong></li>#',
			$result,
		);
		$this->assertStringContainsString('Skills: <skill id="163">Chemistry</skill> <strong>484</strong>', $result);
		$this->assertStringNotContainsString('warning', $result);
	}

	#[Test]
	public function aStepWhoseQlsCannotBeComputedSaysSo(): void {
		$json = str_replace('"result": { "item": "stable", "ql": { "sameAs": "target" } }', '"result": { "item": "stable" }', QlResolverTest::CHAIN);
		$result = self::renderForQl($json, 121);
		$this->assertMatchesRegularExpression(
			'#<section title="Step 2">\s*<warning>Cannot compute the required QLs of this step due to missing dependencies.</warning>#',
			$result,
		);
		$this->assertStringContainsString('<strong>4.5 × QL</strong> of the target', $result);
		$this->assertStringContainsString('Skills: <skill id="163">Chemistry</skill> <strong>4 × QL</strong> of the source', $result);
		$this->assertSame(2, substr_count($result, '<warning>'));
	}

	#[Test]
	public function anItemThatDoesNotExistInTheNeededQlIsAWarning(): void {
		$json = str_replace('"liquid": { "lowId": 164953, "highId": 164954, "minQl": 1, "maxQl": 200 }', '"liquid": { "lowId": 164953, "highId": 164954, "minQl": 1, "maxQl": 100 }', QlResolverTest::CHAIN);
		$this->assertStringContainsString(
			'Activated OT Metamorphing Liquid Nanobots</item> (QL 1-100) is needed in QL 121, but only exists in QL 1-100.</warning>',
			self::renderForQl($json, 121),
		);
	}

	#[Test]
	public function aMetaRecipeWithoutPartsSaysSo(): void {
		$meta = (new RecipeParser())->parse('{"name": "Crepuscule Armor"}');
		$this->assertInstanceOf(MetaRecipeDefinition::class, $meta);
		$this->assertStringContainsString(
			'There are no recipes for this yet.',
			self::export(self::renderer()->renderMeta(36, $meta, null, [])->asDocument()),
		);
	}

	#[Test]
	public function aRepeatedStepSaysHowOften(): void {
		$json = file_get_contents(__DIR__ . '/fixtures/779.json');
		self::assertIsString($json);
		$data = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
		$data['steps'][0]['times'] = 3;
		$recipe = (new RecipeParser())->parseRecipe(json_encode($data, \JSON_THROW_ON_ERROR));
		$this->assertStringContainsString(
			'Do this <strong>3 times</strong>, each time with a new source on the same target:',
			self::export(self::renderer()->render(779, $recipe)->asDocument()),
		);
		$data['steps'][0]['repeats'] = 'target';
		$recipe = (new RecipeParser())->parseRecipe(json_encode($data, \JSON_THROW_ON_ERROR));
		$this->assertStringContainsString(
			'Do this <strong>3 times</strong>, each time with the same source on a new target:',
			self::export(self::renderer()->render(779, $recipe)->asDocument()),
		);
	}

	/** @param array<int,list<int>> $makers The IDs of the recipes that make an item, by its low ID */
	private static function render(string $fixture, ?Recipe $parent=null, bool $withSources=false, array $makers=[]): string {
		$json = file_get_contents(__DIR__ . "/fixtures/{$fixture}");
		self::assertIsString($json);
		return self::export(self::renderer($withSources, $makers)->render((int)$fixture, (new RecipeParser())->parseRecipe($json), $parent)->asDocument());
	}

	private static function renderJson(string $json): string {
		return self::export(self::renderer()->render(1, (new RecipeParser())->parseRecipe($json))->asDocument());
	}

	private static function renderForQl(string $json, int $ql): string {
		$recipe = (new RecipeParser())->parseRecipe($json);
		return self::export(self::renderer()->render(1, $recipe, null, QlResolver::resolve($recipe, $ql))->asDocument());
	}

	private static function export(Document $document): string {
		return trim((new AoXmlSerializer())->export($document, new RenderContext(new ArrayPlaceholderProvider([]))));
	}

	/** @param array<int,list<int>> $makers The IDs of the recipes that make an item, by its low ID */
	private static function renderer(bool $withSources=false, array $makers=[]): RecipeRenderer {
		$items = [
			self::item(150_922, 150_922, 10, 10, 'Screwdriver'),
			self::item(257_959, 257_959, 250, 250, 'Inertial Adjustment Processing Unit'),
			self::item(165_168, 165_168, 200, 200, 'Diamondine Kick Pistol'),
			self::item(257_109, 257_109, 300, 300, 'Low Recoil Diamondine Kick Pistol'),
			self::item(301_901, 301_901, 300, 300, 'Perfected Diamondine Kick Pistol'),
			self::item(136_624, 136_625, 1, 200, 'Notum Fragment'),
			self::item(136_622, 136_623, 1, 200, 'Notum Chip'),
			self::item(205_738, 205_738, 20, 20, "Salesman's Hat"),
			self::item(161_699, 161_699, 1, 1, 'Nano Programming Interface'),
			self::item(164_557, 164_558, 1, 200, 'Field Quantum Physics All-Purpose Tool'),
			self::item(205_741, 205_741, 20, 20, "Transformed Salesman's Hat"),
			self::item(164_953, 164_954, 1, 200, 'Activated OT Metamorphing Liquid Nanobots'),
			self::item(164_955, 164_956, 1, 200, 'Stabilized OT Metamorphing Liquid Nanobots'),
			self::item(205_742, 205_743, 20, 50, "Repairman's Hat"),
		];
		$byId = [];
		foreach ($items as $item) {
			$byId[$item->lowid] = $item;
			$byId[$item->highid] = $item;
		}
		$json = file_get_contents(__DIR__ . '/fixtures/item_sources.json');
		self::assertIsString($json);
		$sources = [];
		foreach ($withSources ? (new RecipeParser())->parseItemSources($json) : [] as $entry) {
			$sources[$entry->lowId] = $entry;
		}
		return new RecipeRenderer(
			static fn (int $id): ?AODBEntry => $byId[$id] ?? null,
			static fn (string $aoxml): Document => (new AoXmlParser(WidgetRegistry::withBuiltins()))->parse($aoxml),
			static fn (int $lowId): ?ItemSources => $sources[$lowId] ?? null,
			static fn (string $aoxml): InlineContent => B::text('[', strip_tags($aoxml), ']'),
			static fn (int $lowId): array => $makers[$lowId] ?? [],
		);
	}

	private static function item(int $lowId, int $highId, int $lowQl, int $highQl, string $name): AODBEntry {
		return new AODBEntry(
			lowid: $lowId,
			highid: $highId,
			lowql: $lowQl,
			highql: $highQl,
			name: $name,
			icon: 0,
			slot: 0,
			flags: 0,
			in_game: true,
			type: AodbType::Misc,
			froob_friendly: true,
			properties: 0,
		);
	}
}
