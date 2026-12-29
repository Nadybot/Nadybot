<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\NEWS_MODULE;

use function Safe\{file_get_contents, glob};

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\PlainExporter;
use AO\Markup\Parser\AoXmlParser;
use Nadybot\Core\Attributes\NewsTile;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** The examples of all news tiles are valid AoXML */
#[CoversClass(NewsTile::class)]
class NewsTileExamplesTest extends TestCase {
	/** @return iterable<string,array{string}> */
	public static function examples(): iterable {
		$src = dirname(__DIR__, 3) . '/src';
		foreach ([...glob("{$src}/Core/Modules/*/*.php"), ...glob("{$src}/Modules/*/*.php")] as $file) {
			if (!str_contains(file_get_contents($file), 'NCA\NewsTile(')) {
				continue;
			}

			/** @var class-string */
			$class = 'Nadybot\\' . str_replace('/', '\\', substr($file, strlen($src) + 1, -4));
			foreach ((new ReflectionClass($class))->getMethods() as $method) {
				foreach ($method->getAttributes(NewsTile::class) as $attribute) {
					$tile = $attribute->newInstance();
					yield $tile->name => [$tile->example];
				}
			}
		}
	}

	#[Test]
	#[DataProvider('examples')]
	public function theExampleHasNoUnknownTags(string $example): void {
		$text = (new PlainExporter())->export(
			(new AoXmlParser())->parse($example),
			new RenderContext(new ArrayPlaceholderProvider([]))
		);
		$this->assertNotSame('', trim($text));
		// Unknown tags are shown as text
		$this->assertDoesNotMatchRegularExpression('/[<>]/', $text);
	}
}
