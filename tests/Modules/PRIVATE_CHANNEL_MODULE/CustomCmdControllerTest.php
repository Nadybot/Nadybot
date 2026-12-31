<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\PRIVATE_CHANNEL_MODULE;

use Amp\File\Driver\BlockingFilesystemDriver;
use Amp\File\Filesystem as AmpFilesystem;
use AO\Markup\Document;
use AO\Markup\Node\Fragment;
use Nadybot\Core\{Filesystem, Markup};
use Nadybot\Core\Markup\DocumentFiles;
use Nadybot\Modules\PRIVATE_CHANNEL_MODULE\CustomCmdController;
use Nadybot\Tests\Core\{CreatesMarkup, CreatesMessageHub};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(CustomCmdController::class)]
class CustomCmdControllerTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	/** @return iterable<string,array{string,string,?string,string}> */
	public static function files(): iterable {
		yield 'text' => ['txt', "Rules of <myname>\nBe <red>nice<end>", 'Rules of Nadybot', 'Be <red>nice</red>'];
		yield 'text with tags in the title' => ['txt', "<red>Rules<end>\nBe nice", 'Rules', "<red>Rules</red>\nBe nice"];
		yield 'AoXML' => ['aoxml', "<h1>Rules of <myname/></h1>\n\nBe <red>nice</red>", 'Rules of Nadybot', 'Be <red>nice</red>'];
		yield 'AoXML without title' => ['aoxml', 'Be <red>nice</red>', null, 'Be <red>nice</red>'];
		yield 'AoXML with a smaller heading' => ['aoxml', '<h2>Rules</h2>', null, '<h2>Rules</h2>'];
	}

	#[Test]
	#[DataProvider('files')]
	public function splitsTheTitleFromTheText(string $extension, string $content, ?string $title, string $text): void {
		$markup = $this->createMarkup();
		$controller = $this->createController($markup);
		$file = sys_get_temp_dir() . '/nadybot-cmd-' . bin2hex(random_bytes(6)) . ".{$extension}";
		file_put_contents($file, $content);
		try {
			[$fileTitle, $document] = (new ReflectionMethod($controller, 'loadFile'))->invoke($controller, $file, true);
		} finally {
			unlink($file);
		}
		$this->assertSame($title, $fileTitle);
		$this->assertInstanceOf(Document::class, $document);
		$this->assertSame($text, trim($markup->filterText($document)));
	}

	#[Test]
	public function putsAllFilesOfADirectoryInOnePopup(): void {
		$dir = sys_get_temp_dir() . '/nadybot-cmd-' . bin2hex(random_bytes(6));
		mkdir($dir);
		$files = [
			'part10.txt' => '<red>Last<end>',
			'part2.txt' => 'not used',
			'part2.aoxml' => "<h1>Guide</h1>\n\n<green>First</green>",
			'notes.md' => 'not used',
		];
		foreach ($files as $name => $content) {
			file_put_contents("{$dir}/{$name}", $content);
		}
		$markup = $this->createMarkup();
		$controller = $this->createController($markup);
		$render = new ReflectionMethod($controller, 'render');
		try {
			$document = $render->invoke($controller, $dir, 'guide');
			$missing = $render->invoke($controller, "{$dir}/part3", 'part3');
		} finally {
			array_map(unlink(...), array_map(static fn (string $name): string => "{$dir}/{$name}", array_keys($files)));
			rmdir($dir);
		}
		$this->assertNull($missing);
		$this->assertInstanceOf(Document::class, $document);
		$window = array_values($document->windows)[0];
		$this->assertSame('Guide', $window->title);
		$this->assertSame(
			"<green>First</green>\n\n<red>Last</red>",
			trim($markup->filterText(new Document(new Fragment(...$window->children))))
		);
	}

	private function createController(Markup $markup): CustomCmdController {
		$fs = new Filesystem(new AmpFilesystem(new BlockingFilesystemDriver()));
		$files = new DocumentFiles();
		$this->setProperties($files, ['fs' => $fs, 'markup' => $markup]);
		$controller = new CustomCmdController();
		$this->setProperties($controller, [
			'fs' => $fs,
			'markup' => $markup,
			'files' => $files,
			'config' => $this->configOf($markup),
		]);
		return $controller;
	}
}
