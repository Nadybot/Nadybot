<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

use function Amp\ByteStream\splitLines;

use Amp\File\FilesystemException;
use Amp\Http\Client\{
	HttpClientBuilder,
	Interceptor\SetRequestHeader,
	Request,
};
use Amp\Parallel\Worker\TaskFailureException;
use AO\Markup\Build as B;
use AO\Markup\Builder\PopupBuilder;
use Exception;
use Monolog\{
	Formatter\JsonFormatter,
	Handler\AbstractHandler,
	Handler\StreamHandler,
	Logger,
	Processor\IntrospectionProcessor,
	Processor\PsrLogMessageProcessor,
};
use Nadybot\Core\{
	Attributes as NCA,
	BotRunner,
	CmdContext,
	CommandManager,
	Config\BotConfig,
	Filesystem,
	LegacyLogger,
	LoggerWrapper,
	ModuleInstance,
	Safe,
	SettingManager,
	Text,
	Types\AccessLevel,
};
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'logs',
		accessLevel: AccessLevel::Admin,
		description: 'View bot logs',
	),
	NCA\DefineCommand(
		command: 'loglevel',
		accessLevel: AccessLevel::Admin,
		description: 'Change loglevel for debugging',
	),
	NCA\DefineCommand(
		command: 'debug',
		accessLevel: AccessLevel::Admin,
		description: 'Create debug logs for a command',
	)
]
class LogsController extends ModuleInstance {
	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Filesystem $fs;

	/** View a list of log files */
	#[NCA\HandlesCommand('logs')]
	public function logsCommand(CmdContext $context): void {
		$logger = $this->logger;
		if (!($logger instanceof LoggerWrapper)) {
			$context->reply(B::error(B::format('Your current logging driver does not support this command')));
			return;
		}
		try {
			if (!$this->fs->exists($logger::getLoggingDirectory())) {
				$context->reply(B::format(
					'Your bot is either not configured to create log files, '.
					'lacks the logging directory, or has no permission to access it.'
				));
				return;
			}
			$files = $this->fs->listFiles($logger::getLoggingDirectory());
		} catch (FilesystemException $e) {
			$prev = $e->getPrevious();
			if (isset($prev)) {
				$msg = $prev->getMessage();
				if ($prev instanceof TaskFailureException) {
					$msg = $prev->getOriginalMessage();
				}
				$context->reply(B::format('{error}', error: $msg));
				return;
			}
			throw $e;
		}
		if (!count($files)) {
			$context->reply(B::format('Log Files (0)'));
			return;
		}
		sort($files);
		$list = B::ul();
		foreach ($files as $file) {
			$list->addItem(B::format(
				'{file} [{error}] [{chat}]',
				file: B::cmd("logs {$file}", $file),
				error: B::cmd("logs {$file} ERROR", 'ERROR'),
				chat: B::cmd("logs {$file} NOTICE", 'CHAT'),
			));
		}
		$context->reply(B::window('Log Files (' . count($files) . ')')->add($list)->asDocument());
	}

	/**
	 * View the content of a log file, optionally searching for text
	 *
	 * &lt;search&gt; is a regular expression (without delimiters) and case-insensitive
	 */
	#[NCA\HandlesCommand('logs')]
	public function logsFileCommand(
		CmdContext $context,
		#[NCA\Parameter\FilenameStr] string $file,
		?string $search
	): void {
		$logger = $this->logger;
		if (!($logger instanceof LoggerWrapper)) {
			$context->reply(B::error(B::format('Your current logging driver does not support this command')));
			return;
		}
		$filename = $logger::getLoggingDirectory() . \DIRECTORY_SEPARATOR . $file;
		$readsize = ($this->settingManager->getInt('max_blob_size')??10_000) - 500;

		try {
			if (!$this->fs->exists($filename)) {
				$context->reply(B::error(B::format("The file <kbd>{file}</kbd> doesn't exist.", file: $filename)));
				return;
			}

			$handle = $this->fs->openFile($filename, 'r');
			$reader = splitLines($handle);
			$lines = [];
			foreach ($reader as $line) {
				if (strlen($line) > 1_000) {
					$line = substr($line, 0, 997) . '[…]';
				}
				$lines []= $line;
			}
			$handle->close();
			$searchFunc = static function (string $line): bool {
				return true;
			};
			if (isset($search) && Safe::pregMatches('/^[a-zA-Z0-9_-]+$/', $search)) {
				$searchFunc = static function (string $line) use ($search): bool {
					return stripos($line, $search) !== false;
				};
			} elseif (isset($search)) {
				$searchFunc = static function (string $line) use ($search): bool {
					return Safe::pregMatches(chr(1) . $search . chr(1) .'i', $line);
				};
			}
			$lines = array_reverse($lines);
			$contents = '';
			$trace = [];
			foreach ($lines as $line) {
				if (isset($search) && !$searchFunc($line)) {
					if (Safe::pregMatches("/^(#\d+\s|\[stacktrace\])/", $line)) {
						array_unshift($trace, "    {$line}");
					} else {
						$trace = [];
					}
					continue;
				}
				if (count($trace)) {
					$line .= "\n" . implode("\n", $trace);
				}
				$line .= "\n";
				$trace = [];
				if (strlen($contents . $line) > $readsize) {
					break;
				}
				$contents .= $line;
			}

			if ($contents === '') {
				$msg = B::format('File is empty or nothing matched your search criteria.');
			} else {
				// Log lines are plain text, and their whitespace matters
				$window = B::window($file);
				if (isset($search)) {
					$window->add(B::format('Search: <kbd>{search}</kbd>', search: $search));
				}
				$msg = $window->add(B::pre(rtrim($contents)))->asDocument();
			}
		} catch (Exception $e) {
			$msg = B::error(B::format('{error}', error: $e->getMessage()));
		}
		$context->reply($msg);
	}

	/** View the current log levels */
	#[NCA\HandlesCommand('loglevel')]
	public function loglevelCommand(CmdContext $context): void {
		$loggers = LegacyLogger::getLoggers();
		$names = [];
		foreach ($loggers as $logger) {
			foreach ($logger->getHandlers() as $handler) {
				if ($handler instanceof AbstractHandler) {
					$names[$logger->getName()] = $logger::getLevelName($handler->getLevel());
				}
			}
		}
		if (!count($names)) {
			$context->reply(B::format('No loggers configured.'));
			return;
		}
		ksort($names);
		$loggers = B::dl();
		foreach ($names as $name => $logLevel) {
			$loggers->addField($name, $logLevel);
		}
		$context->reply(
			B::window('Configured loggers (' . count($names) . ')')
				->add(B::section('Configured loggers')->add($loggers))
				->asDocument()
		);
	}

	/** Reset your temporarily changed log levels back to your configuration */
	#[NCA\HandlesCommand('loglevel')]
	public function loglevelResetCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('reset')] string $action
	): void {
		$loggers = LegacyLogger::getLoggers();
		LegacyLogger::tempLogLevelRemove();
		// LegacyLogger::getConfig(true);
		$names = [];
		foreach ($loggers as $logger) {
			$changes = LegacyLogger::assignLogLevel($logger);
			if (isset($changes)) {
				$names[$logger->getName()] = $changes;
			}
		}
		if (!count($names)) {
			$context->reply(B::format('No loggers needed changing.'));
			return;
		}
		ksort($names);
		$context->reply(B::format('Changed {loggers}', loggers: $this->renderChanges($names)));
	}

	/** Temporarily change the log level of the loggers matching &lt;mask&gt; */
	#[NCA\HandlesCommand('loglevel')]
	#[NCA\Help\Example('<symbol>loglevel * warning')]
	#[NCA\Help\Example('<symbol>loglevel RELAY_MODULE/* debug')]
	#[NCA\Help\Example('<symbol>loglevel RELAY_MODULE/RelayProtocol/* debug')]
	#[NCA\Help\Example('<symbol>loglevel Core/Nadybot info')]
	public function loglevelFileCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $mask,
		#[NCA\Parameter\StrChoice('debug', 'info', 'notice', 'warning', 'error', 'emergency', 'alert')] string $logLevel
	): void {
		$logLevel = strtoupper($logLevel);
		$loggers = LegacyLogger::getLoggers();
		LegacyLogger::tempLogLevelOrderride($mask, $logLevel);
		$names = [];
		foreach ($loggers as $logger) {
			$changes = LegacyLogger::assignLogLevel($logger);
			if (isset($changes)) {
				$names[$logger->getName()] = $changes;
			}
		}
		if (!count($names)) {
			$context->reply(B::format('No loggers matching <kbd>{mask}</kbd> that need changing.', mask: $mask));
			return;
		}
		ksort($names);
		$context->reply(B::format(
			'Changed {loggers}{matching}',
			loggers: $this->renderChanges($names),
			matching: ($mask !== '*') ? B::format(' matching <kbd>{mask}</kbd>.', mask: $mask) : null,
		));
	}

	/** Debug a single command execution and upload the logs for inspection */
	#[NCA\HandlesCommand('debug')]
	#[NCA\Help\Example('<symbol>debug whois nady')]
	#[NCA\Untestable]
	public function debugCommand(
		CmdContext $context,
		string $command
	): void {
		$newContext = clone $context;
		$newContext->message = $command;
		$loggers = LegacyLogger::getLoggers();
		$formatter = new JsonFormatter(JsonFormatter::BATCH_MODE_JSON, true, true);
		$formatter->includeStacktraces(true);
		$debugFile = sys_get_temp_dir() . "/{$this->config->main->character}.debug.json";
		if ($this->fs->exists($debugFile)) {
			$this->fs->deleteFile($debugFile);
		}
		$handler = new StreamHandler($debugFile, Logger::DEBUG, true, 0o600);
		$handler->setFormatter($formatter);
		$processor = new IntrospectionProcessor(Logger::DEBUG, [], 1);
		$handler->pushProcessor($processor);
		$processor = new PsrLogMessageProcessor(null, false);
		$handler->pushProcessor($processor);
		foreach ($loggers as $logger) {
			$logger->pushHandler($handler);
		}
		$newContext->registerShutdownFunction(function () use ($context, $debugFile): void {
			$loggers = LegacyLogger::getLoggers();
			foreach ($loggers as $logger) {
				$logger->popHandler();
				$logger->popHandler();
			}
			EventLoop::queue($this->uploadDebugLog(...), $context, $debugFile);
		});

		$this->commandManager->syncProcessCmd($newContext);
	}

	public function uploadDebugLog(CmdContext $context, string $filename): void {
		try {
			$content = $this->fs->read($filename);
			$this->fs->deleteFile($filename);
		} catch (FilesystemException $e) {
			$context->reply(B::error(B::format(
				'Unable to open <kbd>{file}</kbd>: {error}.',
				file: $filename,
				error: $e->getMessage(),
			)));
			return;
		}
		$content = str_replace('"' . BotRunner::getBasedir() . '/', '', $content);
		$boundary = '--------------------------'.microtime(true);
		$client = $this->builder
			->intercept(new SetRequestHeader('Authorization', 'dRtXBMRnAH6AX2lx5ESiAQ=='))
			->intercept(new SetRequestHeader('Content-Type', "multipart/form-data; boundary={$boundary}"))
			->build();
		$postData = "--{$boundary}\r\n".
			'Content-Disposition: form-data; name="file"; filename="' . basename($filename) . "\"\r\n".
			"Content-Type: application/json\r\n\r\n".
			$content . "\r\n".
			"--{$boundary}--\r\n";
		$request = new Request('https://debug.nadybot.org', 'POST', $postData);
		try {
			$response = $client->request($request);
		} catch (Throwable $e) {
			$context->reply(B::error(B::format('Error uploading debug file: {error}', error: $e->getMessage())));
			return;
		}
		if ($response->getStatus() !== 200) {
			$context->reply(B::error(B::format(
				'Error uploading debug file. Code {code} ({reason})',
				code: $response->getStatus(),
				reason: $response->getReason(),
			)));
			return;
		}
		try {
			$body = $response->getBody()->buffer();
		} catch (Throwable $e) {
			$context->reply(B::error(B::format('Error uploading debug file: {error}', error: $e->getMessage())));
			return;
		}
		if ($body === '') {
			$context->reply(B::format('The file was uploaded successfully, but we did not receive a storage link.'));
			return;
		}
		$url = trim($body);
		$context->reply(B::format(
			'The debug log has been uploaded successfully to {url}.',
			url: B::url($url, B::strong($url)),
		));
	}

	/**
	 * A popup link with the loggers whose level changed
	 *
	 * @param array<string,array{0:string,1:string}> $changes Old and new level by logger
	 */
	private function renderChanges(array $changes): PopupBuilder {
		$loggers = B::dl();
		foreach ($changes as $name => [$old, $new]) {
			$loggers->addField($name, "{$old} -> {$new}");
		}
		$count = count($changes);
		return B::window("{$count} " . Text::pluralize('logger', $count))
			->add(B::section('Loggers changed')->add($loggers))
			->link("{$count} " . Text::pluralize('logger', $count));
	}
}
