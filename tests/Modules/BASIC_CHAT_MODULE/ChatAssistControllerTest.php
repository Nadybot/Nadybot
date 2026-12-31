<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\BASIC_CHAT_MODULE\ChatAssistController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(ChatAssistController::class)]
class ChatAssistControllerTest extends TestCase {
	/** @return iterable<string,array{list<string>,string}> */
	public static function names(): iterable {
		yield 'one' => [['Nady'], '<strong>Nady</strong>'];
		yield 'two' => [['Nady', 'Nadya'], '<strong>Nady</strong> and <strong>Nadya</strong>'];
		yield 'three' => [
			['Nady', 'Nadya', 'Nadyb'],
			'<strong>Nady</strong>, <strong>Nadya</strong> and <strong>Nadyb</strong>',
		];
	}

	/** @param list<string> $names */
	#[Test]
	#[DataProvider('names')]
	public function enumeratesNames(array $names, string $expected): void {
		$text = (new ReflectionMethod(ChatAssistController::class, 'enumerate'))->invoke(null, ...$names);
		$this->assertInstanceOf(InlineContent::class, $text);
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$this->assertSame($expected, trim((new AoXmlSerializer())->export(B::document(B::p($text)), $context)));
	}
}
