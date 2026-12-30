<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONSOLE;

use function Amp\{
	ByteStream\splitLines,
	delay,
};
use Amp\{
	File\FilesystemException,
	Socket,
	Socket\ResourceSocket,
	Socket\ServerSocket,
};

use AO\Markup\Build as B;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandManager,
	Config\BotConfig,
	Events\ConnectEvent,
	Exceptions\UserException,
	Filesystem,
	ModuleInstance,
	Nadybot,
	Registry,
	Routing\Source,
	Safe,
};
use Nadybot\Core\CommandText;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;

#[NCA\Instance]
class MgmtInterfaceController extends ModuleInstance {
	public const string TYPE_NONE = 'None';

	/**
	 * The type and path of the management interface.
	 * Accepts unix://&lt;filename&gt; and tcp://&lt;ip&gt;:&lt;port&gt;
	 */
	#[NCA\Setting\Text]
	public string $mgmtInterface = self::TYPE_NONE;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private CommandManager $commandManager;

	private ?ServerSocket $server = null;
	private ?string $socketPath = null;

	public function __destruct() {
		if (isset($this->socketPath)) {
			$this->fs->deleteFile($this->socketPath);
		}
	}

	/** Start the interface */
	#[NCA\HandlesEvent]
	public function onConnect(ConnectEvent $event): void {
		if ($this->mgmtInterface === self::TYPE_NONE) {
			return;
		}
		$this->start();
	}

	#[NCA\SettingChangeHandler('mgmt_interface')]
	public function interfaceChanged(string $setting, string $old, string $new): void {
		if ($new === self::TYPE_NONE) {
			$this->stop();
			return;
		}
		if (!Safe::pregMatches('#^(unix|tcp)://.#', $new)) {
			throw new UserException(B::format(
				'<kbd>{value}</kbd> is neither a UNIX domain socket (format: {unix}), '.
				'nor a TCP socket (format: {tcp}).',
				value: $new,
				unix: B::strong('unix://<file>'),
				tcp: B::strong('tcp://<ip address to listen to>:<port>'),
			));
		}
		$scheme = strstr($new, '://', true);
		if (!in_array($scheme, stream_get_transports(), true)) {
			throw new UserException(
				'Your operating system or PHP installation does not support '.
				"{$scheme}-sockets."
			);
		}
		$this->stop();
		EventLoop::queue($this->start(...));
	}

	public function start(): void {
		EventLoop::queue($this->internalStart(...));
	}

	public function stop(): void {
		if (!isset($this->server)) {
			return;
		}
		$this->server->close();
		$this->server = null;
	}

	private function internalStart(): void {
		if (isset($this->server) && $this->mgmtInterface === self::TYPE_NONE) {
			return;
		}
		$parts = explode('://', $this->mgmtInterface, 2);
		if (count($parts) !== 2) {
			throw new Exception("Invalid URL {$this->mgmtInterface} found");
		}
		[$scheme, $path] = $parts;
		if ($scheme === 'unix') {
			$this->handleExistingUnixSocket($path);
		}
		$this->server = $server = Socket\listen($this->mgmtInterface);
		if ($scheme === 'unix') {
			$this->socketPath = $path;
			EventLoop::onSignal(\SIGTERM, function (string $token, int $signal): void {
				$this->onShutdown();
			});
		}
		$this->logger->notice('Management Interface listening on {addr}', [
			'addr' => $this->mgmtInterface,
		]);
		register_shutdown_function($this->onShutdown(...));
		while ($socket = $server->accept()) {
			EventLoop::queue($this->handleConnection(...), $socket);
		}
		if ($scheme === 'unix') {
			try {
				$this->fs->deleteFile($path);
			} catch (FilesystemException) {
			}
			if ($this->socketPath === $path) {
				$this->socketPath = null;
			}
		}
		$this->logger->notice('Management Interface on {addr} shutdown', [
			'addr' => "{$scheme}://{$path}",
		]);
	}

	private function handleExistingUnixSocket(string $path): void {
		if ($this->fs->exists($path)) {
			$this->logger->error(
				'Cannot start management interface on {addr}, because '.
				'another process is using it. Will retry until available',
				[
					'addr' => $this->mgmtInterface,
				]
			);
		}
		while ($this->fs->exists($path)) {
			delay(1);
			clearstatcache();
		}
	}

	private function onShutdown(): void {
		if (isset($this->socketPath)) {
			$this->fs->deleteFile($this->socketPath);
		}
	}

	private function handleConnection(ResourceSocket $socket): void {
		$reader = splitLines($socket);
		$this->logger->notice('New connection on management interface from {remote_addr}', [
			'remote_addr' => $socket->getRemoteAddress(),
		]);
		foreach ($reader as $line) {
			$this->processLine($socket, $line);
		}
		$socket->end();
		$this->logger->notice('Connection closed');
	}

	private function processLine(ResourceSocket $socket, string $line): void {
		if (trim($line) === '') {
			return;
		}
		$name = $this->config->general->superAdmins[0]??'<no superadmin set>';
		$uid = $this->chatBot->getUid($name);
		$replyTo = new SocketCommandReply($socket);
		Registry::injectDependencies($replyTo);
		$context = new CmdContext(
			charName: $name,
			charId: $uid,
			message: CommandText::fromPlain($line),
			source: Source::CONSOLE,
			sendto: $replyTo,
			isDM: true,
		);
		$this->commandManager->checkAndHandleCmd($context);
	}
}
