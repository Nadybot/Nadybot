<?php declare(strict_types=1);

namespace Nadybot\Modules\PRIVATE_CHANNEL_MODULE;

use function Safe\preg_grep;
use Amp\File\FilesystemException;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	BotRunner,
	CmdContext,
	CommandManager,
	Config\BotConfig,
	DB,
	DBSchema\CmdCfg,
	DBSchema\CmdPermissionSet,
	Events\SettingEvent,
	Exceptions\UserException,
	Filesystem,
	Markup,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
	Types\Status,
};
use Psr\Log\LoggerInterface;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
]
class CustomCmdController extends ModuleInstance {
	public const string OFF = 'off';

	#[NCA\Setting\Text(
		options: [
			self::OFF,
			'data',
		]
	)]
	/** Directory in which to search for custom text file commands */
	public string $customCmdDir = self::OFF;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private CommandManager $cmdManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\SettingChangeHandler('custom_cmd_dir')]
	public function checkCustomCmdDir(string $setting, string $old, string $new): void {
		if ($new === self::OFF) {
			return;
		}
		if (str_contains($new, '..')) {
			throw new UserException(B::format('<kbd>..</kbd> is not allowed.'));
		}
		$dir = BotRunner::getBasedir() . '/' . $new;
		if (!$this->fs->exists($dir)) {
			throw new UserException(B::format("The directory <strong>{dir}</strong> doesn't exist.", dir: $dir));
		}
		if (!$this->fs->isDirectory($dir)) {
			throw new UserException(B::format('<strong>{dir}</strong> is not a directory', dir: $dir));
		}
	}

	/** Turn on/off commands */
	#[NCA\HandlesEvent(mask: 'setting(custom_cmd_dir)')]
	public function changeCustomCmdDir(SettingEvent $event): void {
		if ($event->oldValue->value !== self::OFF) {
			$this->db->table(CmdCfg::getTable())
				->where('file', 'CustomCmdController.executeCustomCmd:123')
				->asObj(CmdCfg::class)
				->each(function (CmdCfg $cfg): void {
					$this->cmdManager->getPermissionSets()
						->each(function (CmdPermissionSet $permSet) use ($cfg): void {
							$this->cmdManager->deactivate(
								$permSet->name,
								$cfg->file,
								$cfg->cmd,
							);
						});
				});
			$this->db->table(CmdCfg::getTable())
				->where('file', 'CustomCmdController.executeCustomCmd:123')
				->delete();
		}
		if ($event->newValue->value !== self::OFF && $event->newValue->value !== null) {
			$this->registerCustomCommands($event->newValue->value, true);
		}
	}

	#[NCA\Setup]
	public function setup(): void {
		if ($this->customCmdDir === self::OFF) {
			return;
		}
		$this->registerCustomCommands($this->customCmdDir);
	}

	#[NCA\HandlesAllCommands]
	public function executeCustomCmd(CmdContext $context): void {
		$baseDir = BotRunner::getBasedir() . '/' . $this->customCmdDir;
		if ($this->fs->isDirectory($baseDir . '/' . $context->getCommand())) {
			$content = $this->mergeDirTextFiles($baseDir . '/' . $context->getCommand());
		} else {
			$content = $this->fs->read($baseDir . '/' . $context->getCommand() . '.txt');
		}

		/** @psalm-var non-empty-list<string> */
		$lines = explode("\n", $content);
		$headerHadTags = false;
		$firstLine = Safe::pregReplaceCallback(
			'/(<.*?>)/',
			static function (array $match) use (&$headerHadTags): string {
				if ($match[1] === '<myname>') {
					return '<myname>';
				}
				$headerHadTags = true;
				return '';
			},
			array_shift($lines)
		);
		$window = B::window(
			str_replace('<myname>', $this->config->main->character, $firstLine)
		);
		$body = $headerHadTags ? $content : implode("\n", $lines);
		$context->reply($window->add($this->markup->importBbml($body))->asDocument());
	}

	private function registerCustomCommands(string $path, bool $activate=false): void {
		$baseDir = BotRunner::getBasedir() . '/' . $path;

		try {
			$fileList = $this->fs->listFiles($baseDir);
		} catch (FilesystemException $e) {
			$this->logger->warning('Unable to open {dir} to search for custom commands: {error}', [
				'dir' => $baseDir,
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			return;
		}
		foreach ($fileList as $fileName) {
			if (substr_count($fileName, '.') > 1) {
				continue;
			}
			if ($this->fs->isDirectory($baseDir . '/' . $fileName)) {
				$files = $this->fs->listFiles($baseDir . '/' . $fileName);
				if (!count(preg_grep('/\.txt$/', $files))) {
					continue;
				}
				$this->addDynamicCmd($fileName, $activate);
			} elseif (str_ends_with($fileName, '.txt')) {
				$this->addDynamicCmd(basename($fileName, '.txt'), $activate);
			}
		}
	}

	private function addDynamicCmd(string $cmdName, bool $activate=false): void {
		if ($this->cmdExists($cmdName)) {
			return;
		}

		$this->cmdManager->register(
			$this->getModuleName(),
			'CustomCmdController.executeCustomCmd:123',
			$cmdName,
			AccessLevel::Guest,
			"A dynamic command based on {$cmdName}",
			Status::Enabled,
		);
		if (!$activate) {
			return;
		}
		$this->cmdManager->getPermissionSets()
			->each(function (CmdPermissionSet $set) use ($cmdName): void {
				$this->cmdManager->activate(
					$set->name,
					'CustomCmdController.executeCustomCmd:123',
					$cmdName,
					AccessLevel::Guest,
				);
			});
	}

	/** Check if a given command is already defined somewhere else */
	private function cmdExists(string $cmd): bool {
		$exists = $this->db->table(CmdCfg::getTable())
			->where('cmd', $cmd)
			->where('file', '!=', 'CustomCmdController.executeCustomCmd:123')
			->count() > 0;
		return $exists;
	}

	/** Concatenate all .txt-files of a directory */
	private function mergeDirTextFiles(string $dirName): string {
		$fileList = $this->fs->listFiles($dirName);
		natcasesort($fileList);
		$content = [];
		foreach ($fileList as $fileName) {
			if (!str_ends_with($fileName, '.txt')) {
				continue;
			}
			$content []= $this->fs->read($dirName . '/' . $fileName);
		}
		return implode("\n\n", $content);
	}
}
