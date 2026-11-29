<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use function Amp\async;
use function Safe\json_encode;

use AO\Markup\{Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	Filesystem,
	Markup,
	Registry,
	Safe,
	Types\CommandReply
};
use Psr\Log\LoggerInterface;
use Throwable;

class MockCommandReply implements CommandReply {
	/** @var list<string> */
	public array $output = [];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Filesystem $fs;

	public function __construct(
		public string $command,
		public ?string $logFile=null
	) {
	}

	public function __destruct() {
		if (!isset($this->logFile)) {
			return;
		}
		$logEntry = json_encode(
			[
				'command' => $this->command,
				'output' => $this->output,
			],
			\JSON_UNESCAPED_SLASHES|\JSON_INVALID_UTF8_SUBSTITUTE|\JSON_UNESCAPED_UNICODE
		) . \PHP_EOL;
		async(
			static function (string $logFile, Filesystem $fs, string $logEntry): void {
				try {
					$file = $fs->openFile($logFile, 'a');
					$file->write($logEntry);
				} catch (Throwable) {
				} finally {
					if (isset($file)) {
						$file->close();
					}
				}
			},
			$this->logFile,
			$this->fs,
			$logEntry,
		)->ignore();
	}

	/** @param string|Content|Document|list<string|Content|Document> $msg */
	public function reply(string|array|Content|Document $msg): void {
		$markup = Registry::getInstance(Markup::class);
		foreach (is_array($msg) ? $msg : [$msg] as $result) {
			if ($result instanceof Content || $result instanceof Document) {
				$result = $markup->bbml($result)[0];
			}
			if (isset($this->logger)) {
				$this->logger->notice('{result}', ['result' => $result]);
			}
			$result = Safe::pregReplace("/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}( [A-Z]{3,4})?/", '1970-01-01 00:00:00\\1', $result);
			$result = Safe::pregReplace("/\d\d-[A-Z][a-z]{2}-\d{4} \d{2}:\d{2}:\d{2}( [A-Z]{3,4})?/", '01-Jan-1970 00:00:00\\1', $result);
			$result = Safe::pregReplace("/\d\d-[A-Z][a-z]{2}-\d{4} \d{2}:\d{2}( [A-Z]{3,4})?/", '01-Jan-1970 00:00\\1', $result);
			$result = Safe::pregReplace("/\d\d-[A-Z][a-z]{2}-\d{4}/", '01-Jan-1970', $result);
			$result = Safe::pregReplace("/\d\d?(st|nd|rd) [A-Z][a-z]{2}, \d{2}:\d{2}/", '1st Jan, 00:00', $result);
			$result = Safe::pregReplace("/\b[12]\d{9}\b/", '1234567890', $result);
			$result = Safe::pregReplace("/\b[0-9a-fA-F]{40}\b/", 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeef', $result);
			$result = Safe::pregReplace("/\b[0-9a-fA-F]{32}\b/", 'deadbeefdeadbeefdeadbeefdeadbeef', $result);
			$result = Safe::pregReplace("/(\s*\d+ (days|hrs|mins|secs))+/", '<duration>', $result);
			$this->output []= $result;
		}
	}
}
