<?php declare(strict_types=1);

namespace Nadybot\Core;

use function Safe\{inflate_add, inflate_init};

use Amp\{CancelledException, TimeoutCancellation};
use Amp\File\FilesystemException;
use Amp\Http\Client\{HttpClientBuilder, HttpException, Request, Response};
use Generator;
use Nadybot\Core\Exceptions\ExportDownloadException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Downloads a data export and the small files next to it
 *
 * An export comes from an http(s) URL. For tests and development it can also
 * be a local file; its `.version` and the `SHA256SUMS` are looked for in the
 * same directory then.
 *
 * Downloads are verified against a `SHA256SUMS` file next to the export. It
 * is read in the format of `sha256sum(1)`, with one entry per file, matched
 * by file name. If the host doesn't serve the file or has no entry for a
 * file, the data cannot be verified and a warning is logged instead.
 */
final class ExportDownloader {
	/** Number of bytes passed on at once when a compressed export is decoded */
	public const int CHUNK_SIZE = 65_536;

	/** Maximum size of the small files next to an export */
	public const int MAX_SIDECAR_SIZE = 16 * 1_024 * 1_024;

	/** Seconds after which a download is given up */
	public const int TIMEOUT = 300;

	/** Seconds after which the download of a small file is given up */
	public const int SIDECAR_TIMEOUT = 30;

	/** @var array<string,?array<string,string>> The checksums per directory, null if not served */
	private array $checksums = [];

	public function __construct(
		private HttpClientBuilder $builder,
		private Filesystem $fs,
		private LoggerInterface $logger,
	) {
	}

	/** Forget the checksum files read so far: the next verification asks for them again */
	public function reset(): void {
		$this->checksums = [];
	}

	/** Whether the export is a local file, not one to download */
	public static function isLocal(string $location): bool {
		return count(Safe::pregMatch('~^https?://~i', $location)) === 0;
	}

	/**
	 * Read an export, compressed as it was transferred
	 *
	 * @return array{string,?string} The body and its content encoding
	 *
	 * @throws ExportDownloadException on error
	 */
	public function read(string $location, int $maxSize): array {
		if (self::isLocal($location)) {
			return [$this->readLocal($location), null];
		}
		$request = new Request($location);
		$request->setHeader('Accept-Encoding', extension_loaded('zlib') ? 'gzip, deflate' : 'identity');
		$request->setBodySizeLimit($maxSize);
		$request->setTransferTimeout(self::TIMEOUT);
		$request->setInactivityTimeout(self::SIDECAR_TIMEOUT);
		$response = $this->request($request, $this->builder->skipAutomaticCompression(), self::TIMEOUT);
		try {
			$body = $response->getBody()->buffer(new TimeoutCancellation(self::TIMEOUT));
		} catch (Throwable $e) {
			throw new ExportDownloadException("Unable to download {$location}: " . $e->getMessage(), 0, $e);
		}
		$encoding = $response->getHeader('content-encoding');
		return [$body, isset($encoding) ? strtolower(trim($encoding)) : null];
	}

	/**
	 * Read a small file next to an export, like its version or the checksums
	 *
	 * @throws ExportDownloadException on error
	 */
	public function readSidecar(string $location): string {
		if (self::isLocal($location)) {
			return $this->readLocal($location);
		}
		$request = new Request($location);
		$request->setTransferTimeout(self::SIDECAR_TIMEOUT);
		$request->setBodySizeLimit(self::MAX_SIDECAR_SIZE);
		$response = $this->request($request, $this->builder, self::SIDECAR_TIMEOUT);
		try {
			return $response->getBody()->buffer(new TimeoutCancellation(self::SIDECAR_TIMEOUT));
		} catch (Throwable $e) {
			throw new ExportDownloadException("Unable to download {$location}: " . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * The version of an export: the content of the `.version` file next to it
	 *
	 * @throws ExportDownloadException if the file cannot be read, verified or is empty
	 */
	public function version(string $location): string {
		$versionLocation = "{$location}.version";
		$raw = $this->readSidecar($versionLocation);
		$this->verifyChecksum($versionLocation, $raw);
		$version = trim($raw);
		if ($version === '') {
			throw new ExportDownloadException("{$versionLocation} is empty.");
		}
		return $version;
	}

	/**
	 * Verify a small file against the SHA256SUMS file next to it
	 *
	 * @throws ExportDownloadException on a checksum mismatch
	 */
	public function verifyChecksum(string $location, string $body): void {
		$this->compareChecksum($location, hash('sha256', $body));
	}

	/**
	 * Verify the decompressed data of a compressed export against the
	 * SHA256SUMS file next to it
	 *
	 * The hashes in `SHA256SUMS` are checksums of the uncompressed files,
	 * while the export is transferred in whatever encoding the server picks,
	 * so the body has to be decoded for hashing. An importer iterates the
	 * decompressed data again, so it is calculated twice.
	 *
	 * @throws ExportDownloadException on a checksum mismatch
	 */
	public function verifyDecodedChecksum(string $location, string $body, ?string $encoding): void {
		$hashContext = hash_init('sha256');
		foreach (self::decode($body, $encoding) as $chunk) {
			hash_update($hashContext, $chunk);
		}
		$this->compareChecksum($location, hash_final($hashContext));
	}

	/**
	 * Decompress the body of an export in chunks
	 *
	 * @return Generator<int,string>
	 *
	 * @throws ExportDownloadException for an encoding that is not supported
	 */
	public static function decode(string $body, ?string $encoding): Generator {
		$context = match ($encoding) {
			null, '', 'identity' => null,
			'gzip', 'x-gzip' => inflate_init(\ZLIB_ENCODING_GZIP),
			'deflate' => inflate_init(\ZLIB_ENCODING_DEFLATE),
			default => throw new ExportDownloadException("Unsupported content encoding '{$encoding}'."),
		};
		$length = strlen($body);
		for ($offset = 0; $offset < $length; $offset += self::CHUNK_SIZE) {
			$chunk = substr($body, $offset, self::CHUNK_SIZE);
			yield isset($context) ? inflate_add($context, $chunk, \ZLIB_SYNC_FLUSH) : $chunk;
		}
		if (isset($context)) {
			yield inflate_add($context, '', \ZLIB_FINISH);
		}
	}

	/** @throws ExportDownloadException on a checksum mismatch */
	private function compareChecksum(string $location, string $hash): void {
		$sums = $this->checksums($location);
		if (!isset($sums)) {
			return;
		}
		$fileName = basename($location);
		$expected = $sums[$fileName] ?? null;
		if ($expected === null) {
			$this->logger->warning(
				'"{url}" has no entry for {file}, cannot verify the download.',
				['url' => self::directory($location) . 'SHA256SUMS', 'file' => $fileName]
			);
			return;
		}
		if (!hash_equals($expected, $hash)) {
			throw new ExportDownloadException(
				"Checksum mismatch for {$location}: expected {$expected}, got {$hash}. ".
				'Please retry later and/or check the source of the data.'
			);
		}
	}

	/**
	 * Read the SHA256SUMS file next to an export
	 *
	 * @return null|array<string,string> hash per file name, null if not served
	 */
	private function checksums(string $location): ?array {
		$directory = self::directory($location);
		if (array_key_exists($directory, $this->checksums)) {
			return $this->checksums[$directory];
		}
		$local = self::isLocal($location);
		if ($local && !$this->fs->exists("{$directory}SHA256SUMS")) {
			return $this->checksums[$directory] = null;
		}
		try {
			$sumsBody = $this->readSidecar("{$directory}SHA256SUMS");
		} catch (ExportDownloadException) {
			if (!$local) {
				$this->logger->warning(
					'The host of {url} does not serve "{sumsUrl}", downloads cannot be verified.',
					['url' => $location, 'sumsUrl' => "{$directory}SHA256SUMS"]
				);
			}
			return $this->checksums[$directory] = null;
		}
		$sums = [];
		foreach (explode("\n", trim($sumsBody)) as $line) {
			$matches = Safe::pregMatch('/^([0-9a-f]{64})\s+\*?(.+)$/i', $line);
			if (!isset($matches[1], $matches[2])) {
				continue;
			}
			$sums[trim($matches[2])] = strtolower($matches[1]);
		}
		return $this->checksums[$directory] = $sums === [] ? null : $sums;
	}

	/** The directory an export is in, with the slash at its end */
	private static function directory(string $location): string {
		$slashPos = strrpos($location, '/');
		return $slashPos === false ? '' : substr($location, 0, $slashPos + 1);
	}

	/** @throws ExportDownloadException if the file cannot be read */
	private function readLocal(string $path): string {
		try {
			return $this->fs->read($path);
		} catch (FilesystemException $e) {
			throw new ExportDownloadException("Unable to read {$path}: " . $e->getMessage(), 0, $e);
		}
	}

	/** @throws ExportDownloadException on error */
	private function request(Request $request, HttpClientBuilder $builder, int $timeout): Response {
		$url = (string)$request->getUri();
		try {
			$response = $builder->build()->request($request, new TimeoutCancellation($timeout));
		} catch (CancelledException $e) {
			throw new ExportDownloadException("Timeout downloading {$url}.", 0, $e);
		} catch (HttpException $e) {
			throw new ExportDownloadException("Unable to download {$url}: " . $e->getMessage(), 0, $e);
		}
		if ($response->getStatus() !== 200) {
			throw new ExportDownloadException("Unable to download {$url}: HTTP status " . $response->getStatus() . '.');
		}
		return $response;
	}
}
