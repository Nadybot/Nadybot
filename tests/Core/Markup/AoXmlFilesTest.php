<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversNothing, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversNothing]
class AoXmlFilesTest extends TestCase {
	use CreatesMarkup;

	/** @return iterable<string,array{string}> */
	public static function files(): iterable {
		$src = dirname(__DIR__, 3) . '/src';
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file instanceof \SplFileInfo && $file->getExtension() === 'aoxml') {
				yield substr($file->getPathname(), strlen($src) + 1) => [$file->getPathname()];
			}
		}
	}

	/** The parser shows what it does not know as text, so a mistake is only seen by players */
	#[Test]
	#[DataProvider('files')]
	public function filesOfTheBotAreValid(string $file): void {
		$content = file_get_contents($file);
		$this->assertIsString($content);
		$content = trim($content);
		if (str_contains($file, '/guides/')) {
			// The bot shows guides like this, so they can have a <footer>
			$content = "<window id=\"guide\" title=\"Guide\">{$content}</window>";
		}
		$this->assertNotNull($this->createMarkup()->parseValid($content));
	}
}
