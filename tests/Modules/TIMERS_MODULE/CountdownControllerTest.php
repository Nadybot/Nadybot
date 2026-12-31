<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\TIMERS_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\TIMERS_MODULE\CountdownController;
use PHPUnit\Framework\Attributes\{CoversClass, Test, TestWith};
use PHPUnit\Framework\TestCase;

#[CoversClass(CountdownController::class)]
class CountdownControllerTest extends TestCase {
	#[Test]
	#[TestWith([5, '[<red>-------&gt; 5 &lt;-------</red>]'])]
	#[TestWith([4, '[<red>-------&gt; 4 &lt;-------</red>]'])]
	#[TestWith([3, '[<orange>-------&gt; 3 &lt;-------</orange>]'])]
	#[TestWith([2, '[<orange>-------&gt; 2 &lt;-------</orange>]'])]
	#[TestWith([1, '[<yellow>-------&gt; 1 &lt;-------</yellow>]'])]
	public function coloursTheLastSecondsDifferently(int $remaining, string $expected): void {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$this->assertSame(
			$expected,
			trim((new AoXmlSerializer())->export(B::document(B::p(CountdownController::countdownLine($remaining))), $context)),
		);
	}
}
