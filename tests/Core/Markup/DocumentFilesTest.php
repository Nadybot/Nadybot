<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use Amp\File\Driver\BlockingFilesystemDriver;
use Amp\File\Filesystem as AmpFilesystem;
use Nadybot\Core\Filesystem;
use Nadybot\Core\Markup\DocumentFiles;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(DocumentFiles::class)]
class DocumentFilesTest extends TestCase {
	use CreatesMarkup;

	private string $dir;

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/nadybot-files-' . bin2hex(random_bytes(6));
		mkdir($this->dir);
	}

	protected function tearDown(): void {
		array_map(unlink(...), glob("{$this->dir}/*") ?: []);
		rmdir($this->dir);
	}

	#[Test]
	public function findsNothingWithoutAFile(): void {
		$this->assertNull($this->createFiles()->find("{$this->dir}/rules"));
	}

	#[Test]
	public function prefersTheAoXmlFile(): void {
		file_put_contents("{$this->dir}/rules.txt", 'old');
		$this->assertSame("{$this->dir}/rules.txt", $this->createFiles()->find("{$this->dir}/rules"));
		file_put_contents("{$this->dir}/rules.aoxml", 'new');
		$this->assertSame("{$this->dir}/rules.aoxml", $this->createFiles()->find("{$this->dir}/rules"));
	}

	#[Test]
	public function parsesAFileAsItsExtensionSays(): void {
		file_put_contents("{$this->dir}/a.txt", '<highlight>Be nice<end> & fair');
		file_put_contents("{$this->dir}/a.aoxml", '<strong>Be nice</strong> &amp; <red>fair</red>');
		$files = $this->createFiles();
		$markup = $this->createMarkup();
		$this->assertSame(
			'<strong>Be nice</strong> &amp; fair',
			trim($markup->filterText($files->load("{$this->dir}/a.txt")))
		);
		$this->assertSame(
			'<strong>Be nice</strong> &amp; <red>fair</red>',
			trim($markup->filterText($files->load("{$this->dir}/a.aoxml")))
		);
	}

	#[Test]
	public function namesEveryFileOnceInNaturalOrder(): void {
		$this->assertSame(
			['part2', 'part10'],
			DocumentFiles::names(['part10.txt', 'part2.aoxml', 'part2.txt', 'nadybot.db', 'README'])
		);
	}

	private function createFiles(): DocumentFiles {
		$files = new DocumentFiles();
		$this->setProperties($files, [
			'fs' => new Filesystem(new AmpFilesystem(new BlockingFilesystemDriver())),
			'markup' => $this->createMarkup(),
		]);
		return $files;
	}
}
