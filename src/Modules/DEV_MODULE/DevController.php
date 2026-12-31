<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Builder\ListBuilder;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	BotRunner,
	CmdContext,
	CommandAlias,
	CommandHandler,
	CommandManager,
	DB,
	ModuleInstance,
	Registry,
	Safe,
	SubcommandManager,
	Types\AccessLevel,
	Types\Status,
	Util,
};
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, ItemsController};
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionException;

use ReflectionMethod;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'showcmdregex',
		accessLevel: AccessLevel::Admin,
		description: 'View regex masks used to match commands',
	),
	NCA\DefineCommand(
		command: 'intransaction',
		accessLevel: AccessLevel::Admin,
		description: 'Check if a DB transaction is open',
	),
	NCA\DefineCommand(
		command: 'rollbacktransaction',
		accessLevel: AccessLevel::Admin,
		description: 'Rollback an open DB transaction',
	),
	NCA\DefineCommand(
		command: 'stacktrace',
		accessLevel: AccessLevel::Admin,
		description: 'Show a stacktrace',
	),
	NCA\DefineCommand(
		command: 'cmdhandlers',
		accessLevel: AccessLevel::Admin,
		description: 'Show command handlers for a command',
	),
	NCA\DefineCommand(
		command: 'createblob',
		accessLevel: AccessLevel::Admin,
		description: 'Creates a blob of random characters',
	),
	NCA\DefineCommand(
		command: 'makeitem',
		accessLevel: AccessLevel::Guest,
		description: 'Creates an item link',
	)
]
class DevController extends ModuleInstance {
	#[NCA\Logger]
	private LoggerInterface $logger;
	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private SubcommandManager $subcommandManager;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandAlias->register($this->moduleName, 'querysql select', 'select');
	}

	/** Log the memory usage once per minute */
	#[NCA\Timer(interval: '1m', defaultStatus: Status::Disabled)]
	public function logMemoryUsage(): void {
		$this->logger->notice('Current memory usage: {usage}MB / {real}MB', [
			'usage' => number_format(memory_get_usage(false) / (1_024 * 1_024), 1),
			'real' => number_format(memory_get_usage(true) / (1_024 * 1_024), 1),
		]);
	}

	/**
	 * Get a list of regular expressions for either all commands
	 * or only the command and sub-commands of &lt;cmd&gt;
	 */
	#[NCA\HandlesCommand('showcmdregex')]
	public function showcmdregexCommand(CmdContext $context, ?string $cmd): void {
		if (!isset($context->permissionSet)) {
			return;
		}
		if (isset($cmd) && ($alias = $this->commandAlias->get($cmd)) !== null) {
			$cmd = $alias->cmd;
		}
		// get all command handlers
		$handlers = $this->getAllCommandHandlers($cmd, $context->permissionSet);

		// filter command handlers by access level
		$accessManager = $this->accessManager;
		$handlers = array_filter($handlers, static function (CommandHandler $handler) use ($context, $accessManager): bool {
			return $accessManager->checkAccess($context->char->name, $handler->access_level);
		});

		// get calls for handlers
		/** @var list<string> */
		$initial = [];

		/** @var list<string> */
		$calls = array_reduce(
			$handlers,
			/** @param list<string> $handlers */
			static function (array $handlers, CommandHandler $handler): array {
				return array_merge($handlers, $handler->files);
			},
			$initial
		);

		$calls = $this->commandManager->sortCalls($calls);

		// get regular expressions for calls
		$regexes = [];
		foreach ($calls as $call) {
			[$name, $method] = explode('.', $call);
			[$method, $line] = explode(':', $method);
			$instance = Registry::tryGetInstance($name);
			if (!isset($instance)) {
				continue;
			}
			try {
				$reflectedMethod = new ReflectionMethod($instance, $method);
				$commands = $reflectedMethod->getAttributes(NCA\HandlesCommand::class);
				if (!count($commands)) {
					continue;
				}

				$commandObj = $commands[0]->newInstance();
				$command = $commandObj->command;
				$command = explode(' ', $command)[0];
				$regexes[$command] ??= [];
				$regexes[$command] = array_merge($regexes[$command], $this->commandManager->retrieveRegexes($reflectedMethod));
			} catch (ReflectionException $e) {
				continue;
			}
		}
		ksort($regexes);

		$count = count($regexes);
		if ($count === 0) {
			$context->reply(B::formatError('No regexes found for command <kbd>{command}</kbd>.', command: $cmd ?? ''));
			return;
		}
		$window = B::window('Regexes for ' . ($cmd ?? 'commands') . " ({$count})");
		foreach ($regexes as $command => $list) {
			$lines = B::ul();
			foreach ($list as $regex) {
				$lines->add(B::li(self::readableRegex($regex->match)));
			}
			$window->add(B::section($command, $lines));
		}
		$context->reply($window->asDocument());
	}

	/** A regex with its modifiers in front, and without the names of its groups */
	public static function readableRegex(string $regex): string {
		if (!count($matches = Safe::pregMatch('/^(.)(.+?)\\1([a-z]*)$/', $regex))) {
			return $regex;
		}
		return Safe::pregReplace("/\(\?<.+?>/", '(', "(?{$matches[3]})  {$matches[2]}");
	}

	/** @return list<CommandHandler> */
	public function getAllCommandHandlers(?string $command, string $channel): array {
		$handlers = [];
		if (!isset($command)) {
			$cmds = array_keys($this->commandManager->commands[$channel]);
		} else {
			$cmds = (array)$command;
		}
		foreach ($cmds as $cmd) {
			if (isset($this->subcommandManager->subcommands[$cmd])) {
				foreach ($this->subcommandManager->subcommands[$cmd] as $handler) {
					if (isset($handler->permissions[$channel])) {
						$handlers []= new CommandHandler($handler->permissions[$channel]->access_level, ...explode(',', $handler->file));
					}
				}
			}
			if (isset($this->commandManager->commands[$channel][$cmd])) {
				$handlers []= $this->commandManager->commands[$channel][$cmd];
			}
		}
		return $handlers;
	}

	/** Check if there is currently a open database transaction */
	#[NCA\HandlesCommand('intransaction')]
	public function inTransactionCommand(CmdContext $context): void {
		if ($this->db->inTransaction()) {
			$msg = 'There is an active transaction.';
			$opened = $this->db->getTransactionOpener();
			if (isset($opened)) {
				$msg .= " It was opened in {$opened}.";
			}
		} else {
			$msg = 'There is no active transaction.';
		}
		$context->reply(B::text($msg));
	}

	/** Rollback the currently open database transaction (if any) */
	#[NCA\HandlesCommand('rollbacktransaction')]
	#[NCA\Untestable]
	public function rollbackTransactionCommand(CmdContext $context): void {
		$this->db->rollback();

		$context->reply(B::formatSuccess('The active transaction has been rolled back.'));
	}

	/** Print a stacktrace */
	#[NCA\HandlesCommand('stacktrace')]
	public function stacktraceCommand(CmdContext $context): void {
		$stacktrace = trim(Util::getStackTrace());
		$lines = explode("\n", $stacktrace);
		$count = count($lines);
		$calls = [];
		foreach ($lines as $i => $line) {
			$calls []= B::text(B::strong(B::number($count - $i, width: 2)), ". {$line}");
		}
		$context->reply(
			B::window("Current Stacktrace ({$count})")
				->add(B::section('Current call stack', B::p(B::join($calls, B::br()))))
				->asDocument()
		);
	}

	/** Print all command handlers for a command, grouped by permission set */
	#[NCA\HandlesCommand('cmdhandlers')]
	public function cmdhandlersCommand(CmdContext $context, string $command): void {
		$cmdArray = explode(' ', $command, 2);
		$cmd = $cmdArray[0];

		$window = B::window("Command Handlers for '{$cmd}'");

		// command
		foreach ($this->commandManager->commands as $channelName => $channel) {
			if (isset($channel[$cmd])) {
				$handlers = array_map(
					static function (string $handler): string {
						$parts = explode(':', $handler);
						$subParts = explode('.', $parts[0]);
						$instance = Registry::tryGetInstance($subParts[0]);
						if (!is_object($instance)) {
							return $handler;
						}
						$refClass = new ReflectionClass($instance);
						try {
							$refMethod = $refClass->getMethod($subParts[1]);
						} catch (\Throwable) {
							return $handler;
						}
						$handler = $refClass->getShortName() . '::' . $refMethod->getName() . '()';
						$refFile = $refMethod->getFileName();
						$refLine = $refMethod->getStartLine();
						if (is_string($refFile) && is_int($refLine)) {
							$refFile = substr($refFile, strlen(BotRunner::getBasedir()) + 1);
							$handler .= " @ {$refFile}#{$refLine}";
						}
						return $handler;
					},
					$channel[$cmd]->files
				);

				$window->add(B::section("{$channelName} ({$cmd})", self::list($handlers)));
			}
		}

		// subcommand
		foreach ($this->subcommandManager->subcommands[$cmd] ?? [] as $row) {
			foreach ($row->permissions as $permission) {
				$window->add(B::section("{$permission->permission_set} ({$row->cmd})", self::list(explode(',', $row->file))));
			}
		}

		$context->reply($window->asDocument());
	}

	/**
	 * Create a custom item link
	 *
	 * Without a name, the name the item has at this QL is taken from the item database
	 */
	#[NCA\HandlesCommand('makeitem')]
	#[NCA\Help\Example('makeitem 85738 21793 150')]
	#[NCA\Help\Example('makeitem 85738 21793 150 Some sleeves')]
	public function makeItemCommand(CmdContext $context, int $lowId, int $highId, int $ql, ?string $name): void {
		if (isset($name)) {
			$context->reply(B::item($lowId, $highId, $ql, $name));
			return;
		}
		$item = $this->itemsController->getByIDs($lowId, $highId)
			->first(static function (AODBEntry $item) use ($lowId, $highId, $ql): bool {
				return $item->lowid === $lowId
					&& $item->highid === $highId
					&& $item->lowql <= $ql
					&& $item->highql >= $ql;
			});
		if (!isset($item)) {
			$context->reply(B::formatError(
				'There is no item <kbd>{ids}</kbd> at QL <kbd>{ql}</kbd> in the item database, please give a name.',
				ids: "{$lowId}/{$highId}",
				ql: $ql,
			));
			return;
		}
		$context->reply($item->itemLink($ql));
	}

	/** Create 1 or &lt;num blobs&gt; blobs of &lt;length&gt; characters */
	#[NCA\HandlesCommand('createblob')]
	public function createBlobCommand(CmdContext $context, int $length, ?int $numBlobs): void {
		$numBlobs ??= 1;

		for ($i = 0; $i < $numBlobs; $i++) {
			$context->reply(B::window("Blob {$i}")->add(B::pre($this->randString($length)))->asDocument());
		}
	}

	public function randString(int $length, string $charset='ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789 \n'): string {
		$str = '';
		$count = strlen($charset);
		while ($length--) {
			$str .= $charset[mt_rand(0, $count-1)];
		}
		return $str;
	}

	/** @param array<string> $lines */
	private static function list(array $lines): ListBuilder {
		return B::ul()->add(...array_map(B::li(...), array_values($lines)));
	}
}
