<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\BASIC_CHAT_MODULE\ChatGroupingController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(ChatGroupingController::class)]
class ChatGroupingControllerTest extends TestCase {
	#[Test]
	public function rendersOneSectionPerGroup(): void {
		$sections = (new ReflectionMethod(ChatGroupingController::class, 'renderGroups'))
			->invoke(null, [['Nady', 'Nadya'], ['Nadyb']]);
		$this->assertIsArray($sections);
		$content = [];
		foreach ($sections as $section) {
			$this->assertInstanceOf(Content::class, $section);
			$content []= $section;
		}
		$this->assertSame(
			<<<'AOXML'
				<section title="Group 1">
					<ul>
						<li>Nady</li>
						<li>Nadya</li>
					</ul>
				</section>

				<section title="Group 2">
					<ul>
						<li>Nadyb</li>
					</ul>
				</section>
				AOXML,
			$this->render(...$content),
		);
	}

	private function render(Content ...$content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document(...$content), $context));
	}
}
