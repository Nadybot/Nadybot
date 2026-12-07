<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\GUILD_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\GUILD_MODULE\{OrgHistory, OrgHistoryController};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(OrgHistoryController::class)]
class OrgHistoryControllerTest extends TestCase {
	/** @return iterable<string,array{OrgHistory,string}> */
	public static function actions(): iterable {
		yield 'kick' => [
			new OrgHistory('Nady', 'Nadya', 'kicked', 'Troet', 1_700_000_000),
			'<strong>Nady</strong> kicked <strong>Nadya</strong>. [Troet] <datetime value="2023-11-14T22:13:20Z"/>',
		];
		yield 'leave has no actee' => [
			new OrgHistory('Nady', '', 'left', 'Troet', 1_700_000_000),
			'<strong>Nady</strong> left. [Troet] <datetime value="2023-11-14T22:13:20Z"/>',
		];
		yield 'unknown time' => [
			new OrgHistory('Nady', 'Nadya', 'invited', 'Troet', null),
			'<strong>Nady</strong> invited <strong>Nadya</strong>. [Troet] Unknown time',
		];
	}

	#[Test]
	#[DataProvider('actions')]
	public function formatsAnOrgAction(OrgHistory $row, string $expected): void {
		$this->assertSame($expected, $this->render((new OrgHistoryController())->formatOrgAction($row)));
	}

	private function render(InlineContent $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(B::p($content)), $context));
	}
}
