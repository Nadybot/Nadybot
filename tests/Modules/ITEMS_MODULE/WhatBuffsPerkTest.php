<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\ITEMS_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\Skill;
use Nadybot\Modules\ITEMS_MODULE\{PerkBuffSearchResult, WhatBuffsController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WhatBuffsController::class)]
class WhatBuffsPerkTest extends TestCase {
	#[Test]
	public function aiPerkProfsAreGreenAndOtherPerkProfsAreLightRed(): void {
		$controller = new WhatBuffsController();
		$rendered = $controller->formatPerkBuffs(
			[
				self::perk('Mountaineer', 'ai', 80, 'Enf,Keeper'),
				self::perk('Enhance DNA', 'sl', 74, 'Adv,MP'),
			],
			Skill::Strength,
		);
		$aoxml = self::render($rendered->content);
		$this->assertStringContainsString('<aicolor>Enf</aicolor>', $aoxml);
		$this->assertStringContainsString('<aicolor>Keeper</aicolor>', $aoxml);
		$this->assertStringContainsString('<slcolor>Adv</slcolor>', $aoxml);
		$this->assertStringContainsString('<slcolor>MP</slcolor>', $aoxml);
		$this->assertStringContainsString('<td>Mountaineer (', $aoxml);
		$this->assertStringContainsString('<td>Enhance DNA (', $aoxml);
	}

	#[Test]
	public function anAllProfsPerkUsesTheSameExpansionColours(): void {
		$controller = new WhatBuffsController();
		$rendered = $controller->formatPerkBuffs(
			[self::perk('Fury', 'ai', 3, 'Adv,Agent,Crat,Doc,Enf,Engi,Fix,Keep,MA,MP,NT,Shade,Sol,Tra')],
			Skill::Strength,
		);
		$aoxml = self::render($rendered->content);
		$this->assertStringContainsString('<aicolor>All</aicolor>', $aoxml);
	}

	private static function perk(string $name, string $expansion, int $amount, string $profs): PerkBuffSearchResult {
		return new PerkBuffSearchResult(
			amount: $amount,
			perk_level: 10,
			profs: $profs,
			expansion: $expansion,
			name: $name,
		);
	}

	private static function render(Content $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($content), $context));
	}
}
