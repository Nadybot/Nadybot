<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Widget\WidgetRegistry;
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, AodbType};
use Nadybot\Modules\RECIPE_MODULE\Format\RecipeParser;
use Nadybot\Modules\RECIPE_MODULE\RecipeRenderer;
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
		$this->assertStringContainsString('Skills: <skill id="158">Weapon Smithing</skill> <strong>2250</strong>, <skill id="125">Mechanical Engineering</skill> <strong>2175</strong>', $result);
	}

	#[Test]
	public function showsAlternativesAndSkillsWithoutValue(): void {
		$result = self::render('102.json');
		$this->assertStringContainsString('For step 3: 1× <item id="136624/136625" ql="200">Notum Fragment</item> (QL 1-200) or 1× <item id="136622/136623" ql="200">Notum Chip</item> (QL 1-200)', $result);
		$this->assertStringContainsString('One of these ways:', $result);
		$this->assertStringContainsString('Skills: <skill id="160">Nano Programming</skill>, <skill id="163">Chemistry</skill>', $result);
		$this->assertStringContainsString('<section title="Notes">', $result);
	}

	#[Test]
	public function marksItemsThatAreNotInTheGame(): void {
		$this->assertStringContainsString(
			'1× Item 164952 <error>(Item not in game!)</error>',
			self::render('102.json'),
		);
	}

	private static function render(string $fixture): string {
		$json = file_get_contents(__DIR__ . "/fixtures/{$fixture}");
		self::assertIsString($json);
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
		$renderer = new RecipeRenderer(
			static fn (int $id): ?AODBEntry => $byId[$id] ?? null,
			static fn (string $aoxml): Document => (new AoXmlParser(WidgetRegistry::withBuiltins()))->parse($aoxml),
		);
		$document = $renderer->render((int)$fixture, (new RecipeParser())->parse($json))->asDocument();
		return trim((new AoXmlSerializer())->export($document, new RenderContext(new ArrayPlaceholderProvider([]))));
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
