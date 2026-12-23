<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use function Safe\file_put_contents;
use Amp\File\Driver\BlockingFilesystemDriver;
use Amp\File\Filesystem as AmpFilesystem;
use Amp\Http\Client\HttpClientBuilder;

use Nadybot\Core\Exceptions\ExportDownloadException;
use Nadybot\Core\{ExportDownloader, Filesystem};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(ExportDownloader::class)]
class ExportDownloaderTest extends TestCase {
	private string $dir;
	private ExportDownloader $downloader;

	#[Test]
	public function aLocalFileIsReadWithoutDownloading(): void {
		file_put_contents("{$this->dir}/export.json", '{"format":1}');
		$this->assertTrue(ExportDownloader::isLocal("{$this->dir}/export.json"));
		$this->assertFalse(ExportDownloader::isLocal('https://example.org/export.json'));
		$this->assertSame(['{"format":1}', null], $this->downloader->read("{$this->dir}/export.json", 1_024));
	}

	#[Test]
	public function aLocalFileThatIsMissingIsAnError(): void {
		$this->expectException(ExportDownloadException::class);
		$this->expectExceptionMessage('Unable to read');
		$this->downloader->read("{$this->dir}/missing.json", 1_024);
	}

	#[Test]
	public function theVersionIsTheFileNextToTheExport(): void {
		file_put_contents("{$this->dir}/export.json", '{}');
		file_put_contents("{$this->dir}/export.json.version", "2026.12.22.1\n");
		$this->assertSame('2026.12.22.1', $this->downloader->version("{$this->dir}/export.json"));
	}

	#[Test]
	public function anEmptyVersionIsAnError(): void {
		file_put_contents("{$this->dir}/export.json", '{}');
		file_put_contents("{$this->dir}/export.json.version", " \n");
		$this->expectException(ExportDownloadException::class);
		$this->expectExceptionMessage('is empty');
		$this->downloader->version("{$this->dir}/export.json");
	}

	#[Test]
	public function aSumsFileVerifiesTheExport(): void {
		$body = '{"format":1}';
		file_put_contents("{$this->dir}/export.json", $body);
		file_put_contents("{$this->dir}/export.json.version", "v1\n");
		file_put_contents(
			"{$this->dir}/SHA256SUMS",
			hash('sha256', $body) . "  export.json\n" . hash('sha256', "v1\n") . " *export.json.version\n",
		);
		$this->downloader->verifyChecksum("{$this->dir}/export.json", $body);
		$this->downloader->verifyDecodedChecksum("{$this->dir}/export.json", gzencode($body), 'gzip');
		$this->assertSame('v1', $this->downloader->version("{$this->dir}/export.json"));
		$this->addToAssertionCount(3);
	}

	#[Test]
	public function aChangedExportDoesNotMatchItsSumsFile(): void {
		file_put_contents("{$this->dir}/export.json", '{"format":1}');
		file_put_contents("{$this->dir}/SHA256SUMS", hash('sha256', '{"format":2}') . "  export.json\n");
		$this->expectException(ExportDownloadException::class);
		$this->expectExceptionMessage('Checksum mismatch');
		$this->downloader->verifyChecksum("{$this->dir}/export.json", '{"format":1}');
	}

	#[Test]
	public function withoutASumsFileNothingIsVerified(): void {
		$this->downloader->verifyChecksum("{$this->dir}/export.json", '{"format":1}');
		$this->downloader->verifyDecodedChecksum("{$this->dir}/export.json", '{"format":1}', null);
		$this->addToAssertionCount(2);
	}

	#[Test]
	public function anEncodingThatIsNotSupportedIsAnError(): void {
		$this->expectException(ExportDownloadException::class);
		$this->expectExceptionMessage("Unsupported content encoding 'br'");
		iterator_to_array(ExportDownloader::decode('x', 'br'));
	}

	#[Test]
	public function anExportIsDecodedInChunks(): void {
		$body = str_repeat('0123456789abcdef', ExportDownloader::CHUNK_SIZE * 2);
		$decoded = '';
		foreach (ExportDownloader::decode($body, null) as $chunk) {
			$decoded .= $chunk;
		}
		$this->assertSame($body, $decoded);
		$decoded = '';
		foreach (ExportDownloader::decode(gzencode($body), 'gzip') as $chunk) {
			$decoded .= $chunk;
		}
		$this->assertSame($body, $decoded);
	}

	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/export-' . bin2hex(random_bytes(6));
		mkdir($this->dir);
		$this->downloader = new ExportDownloader(
			new HttpClientBuilder(),
			new Filesystem(new AmpFilesystem(new BlockingFilesystemDriver())),
			new NullLogger(),
		);
	}

	protected function tearDown(): void {
		foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $name) {
			unlink("{$this->dir}/{$name}");
		}
		rmdir($this->dir);
	}
}
