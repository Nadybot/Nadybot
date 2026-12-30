<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\WEBSERVER_MODULE;

use function Amp\async;

use Amp\ByteStream\ReadableIterableStream;
use Amp\{Cancellation, CancelledException};
use Amp\Http\Client\{ApplicationInterceptor, DelegateHttpClient, HttpClientBuilder, Request, Response};
use Nadybot\Core\Filesystem;
use Nadybot\Modules\WEBSERVER_MODULE\WebUiController;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{RequiresPhpExtension, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[RequiresPhpExtension('zip')]
final class WebUiDownloadTest extends TestCase {
	use CreatesMarkup;

	#[Test]
	public function theFileIsDownloaded(): void {
		$file = $this->download(200, static function (): iterable {
			yield 'some ';
			yield 'data';
		});
		$this->assertSame('some data', file_get_contents($file));
		unlink($file);
	}

	#[Test]
	public function aTimeoutInTheMiddleOfTheFileIsExplained(): void {
		$before = $this->tempFiles();
		try {
			$this->download(200, static function (): iterable {
				yield 'some ';
				throw new CancelledException();
			});
			$this->fail('The timeout was ignored');
		} catch (\Exception $e) {
			$this->assertStringStartsWith('Downloading the WebUI took too long.', $e->getMessage());
		}
		$this->assertSame($before, $this->tempFiles());
	}

	#[Test]
	public function aMissingReleaseIsExplained(): void {
		$this->expectExceptionMessage('No release found for abc.');
		$this->download(404, static fn (): iterable => ['Not found']);
	}

	/** @param \Closure():iterable<string> $body */
	private function download(int $status, \Closure $body): string {
		$interceptor = new class ($status, $body) implements ApplicationInterceptor {
			/** @param \Closure():iterable<string> $body */
			public function __construct(private int $status, private \Closure $body) {
			}

			public function request(Request $request, Cancellation $cancellation, DelegateHttpClient $httpClient): Response {
				return new Response('1.1', $this->status, null, [], new ReadableIterableStream(($this->body)()), $request);
			}
		};
		$controller = new WebUiController();
		$this->setProperties($controller, [
			'fs' => new Filesystem(\Amp\File\filesystem()),
			'builder' => (new HttpClientBuilder())->retry(0)->intercept($interceptor),
		]);
		$method = new ReflectionMethod($controller, 'downloadBuildArtifact');
		return (string)async(static fn (): mixed => $method->invoke($controller, 'abc'))->await();
	}

	/** @return list<string> */
	private function tempFiles(): array {
		return glob(sys_get_temp_dir() . '/nadyui-*') ?: [];
	}
}
