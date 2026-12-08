<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\WHATLOCKS_MODULE;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Types\Skill;
use Nadybot\Modules\WHATLOCKS_MODULE\WhatLocksController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WhatLocksController::class)]
class WhatLocksControllerTest extends TestCase {
	/** @return iterable<string,array{int,string}> */
	public static function durations(): iterable {
		yield 'seconds' => [5, '5s'];
		yield 'minutes' => [5 * 60, '5m 00s'];
		yield 'hours' => [2 * 3_600 + 3 * 60 + 4, '2h 03m 04s'];
		yield 'days' => [3 * 86_400 + 60, '3d, 00h 01m 00s'];
	}

	#[Test]
	#[DataProvider('durations')]
	public function shortensDurations(int $seconds, string $expected): void {
		$this->assertSame($expected, WhatLocksController::shortDuration($seconds));
	}

	#[Test]
	public function letsTheUserChooseBetweenMatchingSkills(): void {
		$dialog = (new WhatLocksController())->getSkillChoiceDialog(Skill::Stamina, Skill::Strength);
		$this->assertInstanceOf(Document::class, $dialog);
		$rendered = (new AoXmlSerializer())->export($dialog, new RenderContext(new ArrayPlaceholderProvider([])));
		$this->assertMatchesRegularExpression(
			'#<window id="window1" title="WhatLocks - Choose Skill">\s*<ul>\s*'.
				'<li><cmd label="Stamina">whatlocks Stamina</cmd></li>\s*'.
				'<li><cmd label="Strength">whatlocks Strength</cmd></li>\s*</ul>#',
			$rendered,
		);
	}
}
