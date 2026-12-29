<?php declare(strict_types=1);

namespace Nadybot\Modules\PRIVATE_CHANNEL_MODULE;

use Amp\File\FilesystemException;

use AO\Markup\{Build as B, Document};
use AO\Markup\Node\{Fragment, Heading};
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
	Markup\DocumentFiles,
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

	#[NCA\Inject]
	private DocumentFiles $files;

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
		$command = $context->getCommand();
		$path = BotRunner::getBasedir() . '/' . $this->customCmdDir . '/' . $command;
		$context->reply(
			$this->render($path, $command)
				?? B::error('The file of this command does not exist anymore.')
		);
	}

	/**
	 * The popup of a command
	 *
	 * @param string $path    Its directory, or its file without extension
	 * @param string $command The command, which is the title if the files have none
	 *
	 * @return ?Document The popup, or null if there is no file
	 */
	private function render(string $path, string $command): ?Document {
		$files = $this->fs->isDirectory($path)
			? array_map(
				fn (string $name): ?string => $this->files->find("{$path}/{$name}"),
				DocumentFiles::names($this->fs->listFiles($path))
			)
			: [$this->files->find($path)];
		$title = null;
		$parts = [];
		foreach ($files as $file) {
			if (!isset($file)) {
				continue;
			}
			[$fileTitle, $part] = $this->loadFile($file, !isset($title));
			$title ??= $fileTitle ?? $command;
			$parts []= $part;
		}
		if (!isset($title)) {
			return null;
		}
		return B::window($title)->add(...$parts)->asDocument();
	}

	/**
	 * Read one file of a command
	 *
	 * The title of an AoXML file is the `<h1>` it starts with, the one of a text
	 * file its first line. This line is only repeated in the window if it has tags.
	 *
	 * @param bool $withTitle Take the title out of the text
	 *
	 * @return array{?string,Document} The title, if there is one, and the text
	 */
	private function loadFile(string $file, bool $withTitle): array {
		if (!$withTitle) {
			return [null, $this->files->load($file)];
		}
		if (DocumentFiles::isAoXml($file)) {
			return $this->splitTitle($this->files->load($file));
		}

		/** @psalm-var non-empty-list<string> */
		$lines = explode("\n", $this->fs->read($file));
		$content = implode("\n", $lines);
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
		return [
			str_replace('<myname>', $this->config->main->character, $firstLine),
			$this->markup->importBbml($headerHadTags ? $content : implode("\n", $lines)),
		];
	}

	/** @return array{?string,Document} The text of the `<h1>` at the start, if there is one, and the rest */
	private function splitTitle(Document $document): array {
		$blocks = $document->body->children;
		$first = array_shift($blocks);
		if (!($first instanceof Heading) || $first->level !== 1) {
			return [null, $document];
		}
		return [
			$this->markup->plain(new Document(new Fragment($first))),
			new Document(new Fragment(...$blocks)),
		];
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
		$commands = [];
		foreach ($fileList as $fileName) {
			if (substr_count($fileName, '.') > 1) {
				continue;
			}
			if (!$this->fs->isDirectory($baseDir . '/' . $fileName)) {
				array_push($commands, ...DocumentFiles::names([$fileName]));
			} elseif (count(DocumentFiles::names($this->fs->listFiles($baseDir . '/' . $fileName)))) {
				$commands []= $fileName;
			}
		}
		foreach (array_unique($commands) as $command) {
			$this->addDynamicCmd($command, $activate);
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
}
