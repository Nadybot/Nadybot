<?php declare(strict_types=1);

namespace Nadybot\Modules\PACKAGE_MODULE;

use Amp\File\FilesystemException;
use Amp\Http\Client\{HttpClientBuilder, Request};
use Amp\TimeoutCancellation;
use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\SectionBuilder;
use AO\Markup\Node\LineBreak;
use DateInterval;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	BotRunner,
	ClassLoader,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	Exceptions\UserException,
	Filesystem,
	Hydrator,
	ModuleInstance,
	Safe,
	SemanticVersion,
	Types\AccessLevel,
};
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Safe\Exceptions\{DirException, JsonException};

use SplFileInfo;
use Throwable;
use ZipArchive;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'package',
		accessLevel: AccessLevel::Admin,
		description: 'Install or update external packages',
		alias: ['packages', 'module'],
	)
]
class PackageController extends ModuleInstance {
	/** @var int */
	public const int EXTRA = 2;

	/** @var int */
	public const int BUILT_INT = 1;

	/** @var int */
	public const int UNINST = 0;

	/** @var string */
	public const string API = 'https://pkg.aobots.org/api';

	/** HTML elements that are blocks in a package description */
	private const array HTML_BLOCKS = [
		'p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'pre', 'blockquote', 'table', 'section',
	];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ClassLoader $classLoader;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Cache(prefix: 'PACKAGE_MODULE')]
	private CacheInterface $cache;

	#[NCA\Setup]
	public function setup(): void {
		$this->scanForUnregisteredExtraModules();
	}

	/** Return if a module id extra (2) built-in (1) or not installed (0) */
	public function getInstalledModuleType(string $module): int {
		$path = $this->classLoader->getModulePath($module) ?? null;
		if (!isset($path)) {
			return static::UNINST;
		}
		if ($this->fs->realPath(dirname($path)) === $this->fs->realPath(dirname(__DIR__))) {
			return static::BUILT_INT;
		}
		if ($this->fs->realPath(dirname($path)) === $this->fs->realPath(dirname(__DIR__, 2).'/Core/Modules')) {
			return static::BUILT_INT;
		}
		return static::EXTRA;
	}

	/** Get a full list of all available packages */
	#[NCA\HandlesCommand('package')]
	public function listPackagesCommand(
		CmdContext $context,
		#[Str('list')] string $action
	): void {
		$packages = $this->getPackages();
		$msg = $this->renderPackageList($packages);
		$context->reply($msg);
	}

	/** @param iterable<array-key,Package> $packages */
	public function renderPackageList(iterable $packages): Document {
		/** @var array<string,PackageGroup> */
		$groupedPackages = [];

		$packages = new Collection($packages);
		if (!count($packages)) {
			return B::document('There are currently no packages available for Nadybot.');
		}
		foreach ($packages as $package) {
			$pGroup = $groupedPackages[$package->name] ?? null;
			if (!isset($pGroup)) {
				$pGroup = new PackageGroup(name: $package->name);
				$groupedPackages[$package->name] = $pGroup;
			}
			$pGroup->highest ??= $package;
			if ($package->compatible) {
				$pGroup->highest_supported ??= $package;
			}
		}
		$window = B::window('Available Packages (' . count($groupedPackages) . ')');
		ksort($groupedPackages);
		$isFirst = true;
		foreach ($groupedPackages as $pGroup) {
			$package = $pGroup->highest;
			if (!isset($package)) {
				continue;
			}
			if (!$isFirst) {
				$window->add(B::pagebreak());
			}
			$isFirst = false;
			$window->add($this->renderPackageGroup($package, $pGroup));
		}
		return $window->asDocument();
	}

	/** Get information about a specific package */
	#[NCA\HandlesCommand('package')]
	public function packageInfoCommand(
		CmdContext $context,
		#[Str('info')] string $action,
		string $package
	): void {
		$packages = $this->getPackage($package);
		$msg = $this->getPackageDetail($packages);
		$context->reply($msg);
	}

	/**
	 * Render the package server's HTML description as an AoXML document
	 *
	 * `<h1>` opens a section, paragraphs, lists, pre-formatted text, block
	 * quotes and inline styles (em, code, strong, u, links) become their
	 * AoXML counterparts; unknown tags are treated as containers whose text
	 * is kept.
	 */
	public function renderHTML(string $html): Document {
		if (trim($html) === '') {
			return B::document();
		}
		$dom = new DOMDocument();
		$useInternalErrors = libxml_use_internal_errors(true);
		try {
			/** @phpstan-ignore-next-line */
			$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($useInternalErrors);
		}
		$body = $dom->getElementsByTagName('body')->item(0);
		return B::document(...$this->convertHtmlBody($body === null ? [] : $body->childNodes));
	}

	/**
	 * Parse a version-requirement string (>=5.0.0, <6.0.0)
	 * against our bot's version
	 *
	 * @return bool true if we match, false if not
	 */
	public function isVersionCompatible(string $version): bool {
		$parts = Safe::pregSplit("/\s*,\s*/", $version);
		$ourVersion = BotRunner::getVersion();

		foreach ($parts as $part) {
			if (Safe::pregMatches("/^<\d+\.0\.0$/", $part)) {
				$part .= '-0';
			}
			if (!count($matches = Safe::pregMatch('/^([!=<>^]+)(.+)$/', $part))) {
				return false;
			}
			if (!SemanticVersion::compareUsing($ourVersion, $matches[2], $matches[1])) {
				return false;
			}
		}
		return true;
	}

	/** Install a package */
	#[NCA\HandlesCommand('package')]
	#[NCA\Untestable]
	public function packageInstallCommand(
		CmdContext $context,
		#[Str('install')] string $action,
		#[WordStr] string $package,
		?string $version
	): void {
		if (!$this->config->general->enablePackageModule) {
			$context->reply(B::formatError(
				'In order to be allowed to install modules from within Nadybot, '.
				"you have to set <strong>\$vars['enable_package_module'] = 1;</strong> in your ".
				"bot's config file."
			));
			return;
		}
		$cmd = new PackageAction(
			package: $package,
			action: PackageAction::INSTALL,
			version: isset($version) ? new SemanticVersion($version) : null,
			sender: $context->char->name,
			sendto: $context,
		);
		$packages = $this->getPackage($package);
		if (!count($packages)) {
			$context->reply(B::formatError('<kbd>{package}</kbd> is not compatible with Nadybot.', package: $package));
			return;
		}
		$cmd->version = $this->getHighestCompatibleVersion($packages, $cmd);
		$data = $this->downloadPackage($cmd->package, $cmd->version);
		$msg = $this->installPackage($data, $cmd);
		$context->reply($msg);
	}

	/** Update an already installed package, optionally to a specific version */
	#[NCA\HandlesCommand('package')]
	#[NCA\Untestable]
	public function packageUpdateCommand(
		CmdContext $context,
		#[Str('update')] string $action,
		#[WordStr] string $package,
		?string $version
	): void {
		if (!$this->config->general->enablePackageModule) {
			$context->reply(B::formatError(
				'In order to be allowed to update modules from within Nadybot, '.
				"you have to set <strong>\$vars['enable_package_module'] = 1;</strong> in your ".
				"bot's config file."
			));
			return;
		}
		$cmd = new PackageAction(
			package: $package,
			action: PackageAction::UPGRADE,
			version: isset($version) ? new SemanticVersion($version) : null,
			sender: $context->char->name,
			sendto: $context,
		);
		$packages = $this->getPackage($package);
		if (!count($packages)) {
			$context->reply(B::formatError('<kbd>{package}</kbd> is not compatible with Nadybot.', package: $package));
			return;
		}
		$cmd->version = $this->getHighestCompatibleVersion($packages, $cmd);
		$data = $this->downloadPackage($cmd->package, $cmd->version);
		$msg = $this->installPackage($data, $cmd);
		$context->reply($msg);
	}

	/** Uninstall a package */
	#[NCA\HandlesCommand('package')]
	#[NCA\Untestable]
	public function packageUninstallCommand(
		CmdContext $context,
		#[Str('uninstall', 'delete', 'remove', 'erase', 'del', 'rm')] string $action,
		string $package
	): void {
		if (!$this->config->general->enablePackageModule) {
			$context->reply(B::formatError(
				'In order to be allowed to uninstall modules from within Nadybot, '.
				"you have to set <strong>\$vars['enable_package_module'] = 1;</strong> in your ".
				"bot's config file."
			));
			return;
		}
		$module = strtoupper($package);
		$instType = $this->getInstalledModuleType($module);
		if ($instType === static::UNINST) {
			$context->reply(B::formatError('<kbd>{module}</kbd> is not installed.', module: $module));
			return;
		}
		if ($instType === static::BUILT_INT) {
			$context->reply(B::formatError(
				'<kbd>{module}</kbd> is a built-in Nadybot module and cannot be uninstalled.',
				module: $module
			));
			return;
		}
		$modulePath = $this->classLoader->getModulePath($module);
		assert(isset($modulePath));
		try {
			$path = $this->fs->realPath($modulePath);
		} catch (FilesystemException $e) {
			$this->logger->error('Cannot determine absolute path of {module_path}', [
				'module_path' => $modulePath,
				'exception' => $e,
			]);
			$context->reply(B::formatError('Something is wrong with the path of this module.'));
			return;
		}
		$this->logger->info('Removing {module_path} ({path}) recursively', [
			'module_path' => $modulePath,
			'path' => $path,
		]);

		$dirIterator = new RecursiveDirectoryIterator($path);

		/** @var iterable<SplFileInfo> */
		$iterator = new RecursiveIteratorIterator(
			$dirIterator,
			RecursiveIteratorIterator::SELF_FIRST
		);

		$toDelete = [];
		foreach ($iterator as $file) {
			$this->logger->info('Encountered {filename} ({path})', [
				'filename' => $file->getFilename(),
				'path' => $file->getPathname(),
			]);

			/** @var SplFileInfo $file */
			if (in_array($file->getFilename(), ['.', '..'], true)) {
				$this->logger->info('Skipping, because . or ..');
				continue;
			}
			$relPath = substr($file->getPathname(), strlen($path) + 1);
			if (substr($relPath, 0, 2) === '..') {
				$this->logger->info('Skipping, because . or ..');
				continue;
			}
			$this->logger->info('Adding as {real_path}', ['real_path' => $file->getRealPath()]);
			$realPath = $file->getRealPath();
			if ($realPath !== false) {
				$toDelete []= $realPath;
			}
		}
		$toDelete []= $path;
		$this->logger->info('Sorting by path length descending');
		usort(
			$toDelete,
			static function (string $file1, string $file2): int {
				return strlen($file2) <=> strlen($file1);
			}
		);
		$baseDir = dirname($path) . '/';
		foreach ($toDelete as $file) {
			$this->logger->info('Removing {file}', ['file' => $file]);
			$relFile = substr($file, strlen($baseDir));
			if (!$this->fs->exists($file)) {
				$this->logger->info('{file} does not exist', ['file' => $file]);
				continue;
			}
			if ($this->fs->isDirectory($file)) {
				$this->logger->notice('rmdir {dir}', ['dir' => $relFile]);
				try {
					$this->fs->deleteFile($file);
				} catch (\Exception $e) {
					$context->reply(B::formatError(
						'Error deleting directory {file}: {error}',
						file: $relFile,
						error: $e->getMessage()
					));
					return;
				}
			} else {
				$this->logger->notice('del {file}', ['file' => $relFile]);
				try {
					$this->fs->deleteFile($file);
				} catch (\Exception $e) {
					$context->reply(B::formatError(
						'Error deleting {file}: {error}',
						file: $relFile,
						error: $e->getMessage()
					));
					return;
				}
			}
		}
		$this->logger->info('Deleting done');
		$context->reply(B::formatSuccess(
			'<kbd>{package}</kbd> uninstalled. Restart the bot for the changes to take effect.',
			package: $package
		));
		$this->classLoader->unregisterModule($module);
	}

	/**
	 * Get the latest installed version of $package
	 *
	 * @return ?string null if uninstalled, "" if unknown version, "x.y.z" otherwise
	 */
	public function getInstalledVersion(string $package, ?string $moduleDir): ?string {
		$moduleDir ??= $this->getExtraModulesDir();
		if (!isset($moduleDir)) {
			return null;
		}
		if (!$this->fs->exists("{$moduleDir}/{$package}")) {
			return null;
		}
		if (!$this->fs->exists("{$moduleDir}/{$package}/aopkg.toml")) {
			return '';
		}
		try {
			$content = $this->fs->read("{$moduleDir}/{$package}/aopkg.toml");
		} catch (FilesystemException) {
			return '';
		}
		if (!count($matches = Safe::pregMatch("/^\s*version\s*=\s*\"(.*?)\"/m", $content))) {
			return '';
		}
		return $matches[1];
	}

	/**
	 * Remove all files from the old version in the filesystem, excluding
	 * the module directory itself
	 */
	public function removePackageInstallation(PackageAction $cmd, string $targetDir): bool {
		$query = $this->db->table(PackageFile::getTable())
			->where('module', $cmd->package);
		$query->orderByColFunc('LENGTH', 'file', 'desc');

		$oldFiles = $query->asObj(PackageFile::class);
		foreach ($oldFiles as $oldFile) {
			$fullFilename = "{$targetDir}/{$oldFile->file}";
			if (!$this->fs->exists($fullFilename)) {
				continue;
			}
			if ($this->fs->isDirectory($fullFilename)) {
				$this->logger->notice('rmdir {dir}', ['dir' => $fullFilename]);
				$this->fs->deleteDirectory($fullFilename);
			} else {
				$this->logger->notice('del {file}', ['file' => $fullFilename]);
				$this->fs->deleteFile($fullFilename);
			}
		}
		return true;
	}

	/** Try to determine the directory where custom modules shall be installed */
	public function getExtraModulesDir(): ?string {
		$moduleDirs = array_map($this->fs->realPath(...), $this->config->paths->modules);
		$moduleDirs = array_diff($moduleDirs, [$this->fs->realPath('./src/Modules')]);
		$extraDir = end($moduleDirs);
		if ($extraDir === false) {
			return null;
		}
		return $extraDir;
	}

	/**
	 * Try to find out if all files in the ZIP are in a base
	 * directory (the module dir) or directly in /
	 */
	protected function getSubdir(ZipArchive $zip): string {
		$subdir = '';
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = $zip->getNameIndex($i);
			if ($name === false) {
				return '';
			}
			$slashPos = strpos($name, '/');
			if ($slashPos === false) {
				return '';
			}
			$subdir = substr($name, 0, $slashPos+1);
		}
		return $subdir;
	}

	/**
	 * Render one package entry of the package list as a section of
	 * description, newest version, compatible version and installed state
	 */
	private function renderPackageGroup(Package $package, PackageGroup $pGroup): SectionBuilder {
		$installedVersion = null;
		if ($package->state === static::EXTRA) {
			$installedVersion = (string)$this->db->table(PackageFile::getTable())
				->where('module', $package->name)
				->max('version');
		}
		$installLink = null;
		if (in_array($package->name, ClassLoader::INTEGRATED_MODULES, true)) {
			$installLink = B::i('Included in Nadybot now');
		} elseif (isset($pGroup->highest_supported) && $package->state !== static::BUILT_INT) {
			if (isset($installedVersion) && $installedVersion !== '') {
				if (SemanticVersion::compareUsing($installedVersion, $pGroup->highest_supported->version, '<')) {
					$installLink = B::text(
						'[',
						B::cmd("package update {$pGroup->highest_supported->name} {$pGroup->highest_supported->version}", 'update'),
						']'
					);
				}
			} else {
				$installLink = B::text(
					'[',
					B::cmd("package install {$pGroup->highest_supported->name} {$pGroup->highest_supported->version}", 'install'),
					']'
				);
			}
		} elseif ($package->state === static::BUILT_INT) {
			$installLink = B::i('Included in Nadybot now');
		}
		$isSame = is_object($pGroup->highest_supported)
			&& $pGroup->highest_supported->version === $package->version;
		$newestLine = [
			'Newest version: ',
			B::strong($package->version),
			' [', B::cmd("package info {$package->name}", 'details'), ']',
		];
		if ($isSame && isset($installLink)) {
			$newestLine []= ' ';
			$newestLine []= $installLink;
		}

		/** @var list<InlineContent> $lines */
		$lines = [
			B::text('Description: ', B::strong($package->short_description)),
			B::text(...$newestLine),
		];
		if (!$isSame && isset($pGroup->highest)) {
			$lines []= B::text(
				'Highest compatible version: ',
				isset($pGroup->highest_supported)
					? B::strong($pGroup->highest_supported->version)
					: B::red('none (needs Nadybot ' . $pGroup->highest->bot_version . ')'),
				isset($installLink) ? B::text(' ', $installLink) : null
			);
		}
		if (isset($installedVersion)) {
			$lines []= B::text(
				'Installed: ',
				$installedVersion !== '' ? B::strong($installedVersion) : null,
				' [',
				B::cmd("package uninstall {$package->name}", 'uninstall'),
				']'
			);
		}
		return B::section($package->name, B::p(B::join($lines, B::br())));
	}

	/**
	 * Convert the body nodes of the description HTML into AoXML blocks
	 *
	 * @param iterable<int,DOMNode> $nodes
	 *
	 * @return list<Content>
	 */
	private function convertHtmlBody(iterable $nodes): array {
		/** @var list<Content> */
		$blocks = [];

		/** @var ?SectionBuilder */
		$section = null;

		/** @var list<string|InlineContent> */
		$inline = [];

		$pushBlock = static function (Content $block) use (&$blocks, &$section): void {
			if (isset($section)) {
				$section->add($block);
			} else {
				$blocks []= $block;
			}
		};
		$flushParagraph = function () use (&$inline, $pushBlock): void {
			$this->trimTextPieces($inline);
			if (!count($inline)) {
				return;
			}
			$pushBlock(B::p(...$inline));
			$inline = [];
		};

		foreach ($nodes as $node) {
			if ($node instanceof DOMText) {
				$this->pushText($inline, $node->textContent);
				continue;
			}
			if (!$node instanceof DOMElement) {
				continue;
			}

			/** @var list<string|InlineContent> */
			$pieces = [];
			switch (strtolower($node->nodeName)) {
				case 'br':
					$this->pushLineBreak($inline);
					break;
				case 'h1':
					$flushParagraph();
					$this->collectInline($node->childNodes, $pieces);
					$this->trimTextPieces($pieces);
					$newSection = count($pieces)
						? B::section(B::text(...$pieces))
						: B::section();
					$blocks []= $newSection;
					$section = $newSection;
					break;
				case 'h2':
				case 'h3':
				case 'h4':
				case 'h5':
				case 'h6':
					$flushParagraph();
					$this->collectInline($node->childNodes, $pieces);
					$this->trimTextPieces($pieces);
					if (count($pieces)) {
						$pushBlock(B::p(B::u(...$pieces)));
					}
					break;
				case 'p':
					$flushParagraph();
					$this->collectInline($node->childNodes, $pieces);
					$this->trimTextPieces($pieces);
					if (count($pieces)) {
						$pushBlock(B::p(...$pieces));
					}
					break;
				case 'blockquote':
					$flushParagraph();
					$pieces = [];
					$this->collectInline($node->childNodes, $pieces);
					$this->trimTextPieces($pieces);
					if (count($pieces)) {
						$pushBlock(B::p('>> ', ...$pieces));
					}
					break;
				case 'pre':
					$flushParagraph();
					$pushBlock(B::pre(B::text(trim($node->textContent, "\n"))));
					break;
				case 'ul':
				case 'ol':
					$flushParagraph();
					$list = strtolower($node->nodeName) === 'ol' ? B::ol() : B::ul();
					foreach ($node->childNodes as $li) {
						if (!$li instanceof DOMElement || strtolower($li->nodeName) !== 'li') {
							continue;
						}
						// An item can hold paragraphs and lists of its own
						$itemBlocks = $this->convertHtmlBody($li->childNodes);
						if (count($itemBlocks)) {
							$list->add(B::li()->add(...$itemBlocks));
						}
					}
					$pushBlock($list);
					break;
				default:
					if (!self::hasBlockElements($node)) {
						$this->collectInline([$node], $inline);
						break;
					}
					// A container like <div> with blocks inside
					$flushParagraph();
					foreach ($this->convertHtmlBody($node->childNodes) as $block) {
						$pushBlock($block);
					}
			}
		}
		$flushParagraph();
		return $blocks;
	}

	/** Whether $element has elements inside that are blocks, not inline content */
	private static function hasBlockElements(DOMElement $element): bool {
		foreach ($element->getElementsByTagName('*') as $child) {
			if (in_array(strtolower($child->nodeName), self::HTML_BLOCKS, true)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Collect the inline pieces of $nodes into $inline, recursing into
	 * containers and dropping tags unknown to AoXML
	 *
	 * @param iterable<int,DOMNode>      $nodes
	 * @param list<InlineContent|string> $inline
	 * @param bool                       $keepLines Keep the line breaks of
	 *                                              the text, like in <code>
	 *
	 * @param-out list<InlineContent|string>         $inline
	 */
	private function collectInline(iterable $nodes, array &$inline, bool $keepLines=false): void {
		foreach ($nodes as $node) {
			if ($node instanceof DOMText) {
				if (!$keepLines) {
					$this->pushText($inline, $node->textContent);
					continue;
				}
				foreach (explode("\n", $node->textContent) as $i => $line) {
					if ($i > 0) {
						$this->pushLineBreak($inline);
					}
					$this->pushText($inline, $line);
				}
				continue;
			}
			if (!$node instanceof DOMElement) {
				continue;
			}

			/** @var list<InlineContent|string> */
			$pieces = [];
			switch (strtolower($node->nodeName)) {
				case 'br':
					$this->pushLineBreak($inline);
					break;
				case 'em':
					$this->collectInline($node->childNodes, $pieces, $keepLines);
					if (count($pieces)) {
						$inline []= B::i(...$pieces);
					}
					break;
				case 'code':
					$this->collectInline($node->childNodes, $pieces, true);
					$this->trimTextPieces($pieces);
					if (count($pieces)) {
						$inline []= B::strong(...$pieces);
					}
					break;
				case 'strong':
					$this->collectInline($node->childNodes, $pieces, $keepLines);
					if (count($pieces)) {
						$inline []= B::strong(...$pieces);
					}
					break;
				case 'a':
					$this->collectInline($node->childNodes, $pieces);
					if (count($pieces)) {
						$inline []= B::u(B::blue(...$pieces));
					}
					break;
				case 'u':
					$this->collectInline($node->childNodes, $pieces);
					if (count($pieces)) {
						$inline []= B::u(...$pieces);
					}
					break;
				default:
					$this->collectInline($node->childNodes, $inline, $keepLines);
			}
		}
	}

	/**
	 * Add a text run to $inline, collapsing all whitespace to single spaces
	 *
	 * @param list<InlineContent|string> $inline
	 *
	 * @param-out list<InlineContent|string> $inline
	 */
	private function pushText(array &$inline, string $text): void {
		$inline []= Safe::pregReplace('/\s+/u', ' ', $text);
	}

	/**
	 * Add a line break to $inline, dropping trailing spaces of the last text
	 *
	 * @param list<InlineContent|string> $inline
	 *
	 * @param-out list<InlineContent|string> $inline
	 */
	private function pushLineBreak(array &$inline): void {
		$last = count($inline) - 1;
		$lastPiece = ($inline[$last] ?? null);
		if ($last < 0 || !is_string($lastPiece)) {
			$inline []= B::br();
			return;
		}
		$trimmed = rtrim($lastPiece);

		/** @var list<InlineContent|string> */
		$newInline = $trimmed === ''
			? [...array_slice($inline, 0, $last), B::br()]
			: [...$inline, B::br()];
		$inline = $newInline;
	}

	/**
	 * Trim whitespace at the edges and around the line breaks of $inline,
	 * dropping text pieces that become empty
	 *
	 * @param list<InlineContent|string> $inline
	 *
	 * @param-out list<InlineContent|string> $inline
	 */
	private function trimTextPieces(array &$inline): void {
		$last = count($inline) - 1;

		/** @var list<InlineContent|string> */
		$trimmed = [];
		for ($i = 0; $i <= $last; $i++) {
			$piece = $inline[$i];
			if (is_string($piece)) {
				$trimStart = $i === 0 || ($inline[$i - 1] ?? null) instanceof LineBreak;
				$trimEnd = $i === $last || ($inline[$i + 1] ?? null) instanceof LineBreak;
				$piece = $trimStart ? ltrim($piece) : $piece;
				$piece = $trimEnd ? rtrim($piece) : $piece;
				if ($piece === '') {
					continue;
				}
			}
			$trimmed []= $piece;
		}
		$inline = $trimmed;
	}

	/** Scan for and add all unregistered extra modules into the database */
	private function scanForUnregisteredExtraModules(): void {
		$targetDir = $this->getExtraModulesDir();
		if ($targetDir === null) {
			return;
		}
		try {
			$files = $this->fs->listFiles($targetDir);
			foreach ($files as $file) {
				if (!$this->fs->isDirectory($file)) {
					continue;
				}
				$this->scanExtraModule($targetDir, $file);
			}
		} catch (DirException) {
		}
	}

	/** Scan for and add all files of $module into the database */
	private function scanExtraModule(string $targetDir, string $module): void {
		$exists = $this->db->table(PackageFile::getTable())
			->where('module', $module)
			->exists();
		if ($exists) {
			return;
		}

		$version = $this->getInstalledVersion($module, $targetDir);
		$dirIterator = new RecursiveDirectoryIterator(
			"{$targetDir}/{$module}"
		);
		$iterator = new RecursiveIteratorIterator(
			$dirIterator,
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			if (in_array($file->getFilename(), ['.', '..'], true)) {
				continue;
			}
			$relPath = substr($file->getPathname(), strlen($targetDir) + 1);
			if (substr($relPath, 0, 2) === '..') {
				continue;
			}
			$this->db->insert(new PackageFile(
				module: $module,
				version: $version ?? '',
				file: $relPath,
			));
		}
	}

	/**
	 * Download and parse the full package index
	 *
	 * @return list<Package>
	 */
	private function getPackages(): array {
		if (null !== ($body = $this->cache->get('packages')) && is_string($body)) {
			return $this->parsePackages($body);
		}
		$client = $this->builder->build();

		$response = $client->request(new Request(static::API . '/packages'), new TimeoutCancellation(5));
		if ($response->getStatus() !== 200) {
			throw new UserException('There was an error retrieving the list of available packages.');
		}
		$body = $response->getBody()->buffer();
		if ($body === '') {
			throw new UserException('Empty response while retrieving the list of available packages.');
		}
		$packages = $this->parsePackages($body);
		$this->cache->set('packages', $body, new DateInterval('PT1H'));
		return $packages;
	}

	/**
	 * Download and parse the package index for $package
	 *
	 * @return list<Package>
	 */
	private function getPackage(string $package): array {
		if (null !== ($body = $this->cache->get($package)) && is_string($body)) {
			return $this->parsePackages($body);
		}
		$client = $this->builder->build();

		$response = $client->request(new Request(static::API . "/packages/{$package}"));
		if ($response->getStatus() === 404) {
			throw new UserException(B::format('No such module <kbd>{package}</kbd>.', package: $package));
		} elseif ($response->getStatus() !== 200) {
			throw new UserException("HTTP error retrieving the data for {$package}.");
		}
		$body = $response->getBody()->buffer();
		if ($body === '') {
			throw new UserException('Empty response received from HTTP server.');
		}
		$packages = $this->parsePackages($body);
		$this->cache->set($package, $body, new DateInterval('PT1H'));
		return $packages;
	}

	/** @return list<Package> */
	private function parsePackages(string $body): array {
		try {
			$data = Safe::jsonDecode($body, Type\vec(Type\mixedDict()));
		} catch (JsonException $e) {
			throw new UserException('Package data contained invalid JSON', 0, $e);
		}

		$packages = new Collection(
			Hydrator::literalHydrateObjects(Package::class, $data)->toArray()
		);
		$packages = $packages->filter(static function (Package $package): bool {
			return $package->bot_type === 'Nadybot';
		})->each(function (Package $package): void {
			$package->compatible = $this->isVersionCompatible($package->bot_version);
			$package->state = $this->getInstalledModuleType($package->name);
		})->values()
		->toList();
		return $packages;
	}

	/** @param iterable<array-key,Package> $packages */
	private function getPackageDetail(iterable $packages): Document {
		$installedVersion = null;
		$packages = new Collection($packages);
		$firstPackage = $packages->first();
		if (!isset($firstPackage)) {
			return B::document('This package is not compatible with Nadybot.');
		}
		if ($firstPackage->state === static::EXTRA) {
			$installedVersion = (string)$this->db->table(PackageFile::getTable())
				->where('module', $firstPackage->name)
				->max('version');
		}
		$window = B::window("Details for {$firstPackage->name}");
		$window->add($this->renderHTML($firstPackage->description));
		$details = B::dl()
			->addField('Name', $firstPackage->name)
			->addField('Author', $firstPackage->author);
		if ($firstPackage->state === static::BUILT_INT) {
			$details->addField('Status', 'Included in Nadybot now');
		} elseif (isset($installedVersion)) {
			$details->addField(
				'Installed',
				B::text(
					$installedVersion !== '' ? $installedVersion : 'yes, unknown version',
					' [',
					B::cmd("package uninstall {$firstPackage->name}", 'uninstall'),
					']'
				)
			);
		}
		$window->add(B::section('Details', $details));

		/** @var list<string|InlineContent> $pieces */
		$pieces = [];

		/** @var list<InlineContent> $lines */
		$lines = [];
		foreach ($packages as $package) {
			$pieces = [B::strong($package->version)];
			if ($package->compatible) {
				if ($package->state === static::EXTRA) {
					$installedVersion ??= '';
					if ($installedVersion !== '' && SemanticVersion::compareUsing($installedVersion, $package->version, '<')) {
						$pieces []= ' [';
						$pieces []= B::cmd("package update {$package->name} {$package->version}", 'update');
						$pieces []= ']';
					} elseif ($installedVersion !== '' && SemanticVersion::compareUsing($installedVersion, $package->version, '==')) {
						$pieces []= ' ';
						$pieces []= B::i('Installed');
					} elseif ($installedVersion === '') {
						$pieces []= ' [';
						$pieces []= B::cmd("package install {$package->name} {$package->version}", 'install');
						$pieces []= ']';
					}
				}
			} else {
				$pieces []= ' ';
				$pieces []= B::i('incompatible with your version');
			}
			$lines []= B::text(...$pieces);
		}
		$window->add(B::section('Available versions', B::p(B::join($lines, B::br()))));
		return $window->asDocument();
	}

	/**
	 * Check if the package is compatible with our Bot
	 *
	 * @param iterable<array-key,Package> $packages
	 */
	private function getHighestCompatibleVersion(iterable $packages, PackageAction $cmd): SemanticVersion {
		$packages = new Collection($packages);
		$package = $packages->firstOrFail();
		if ($package->state === static::BUILT_INT) {
			throw new UserException(B::format(
				'<kbd>{package}</kbd> is a built-in module in Nadybot {version} and cannot be managed with this command.',
				package: $cmd->package,
				version: BotRunner::getVersion(),
			));
		}
		$missingExtensions = [];
		foreach ($packages[0]->requires as $requirement) {
			if (count($matches = Safe::pregMatch('/^ext-(.+)$/', $requirement->name)) === 2) {
				if (
					!array_key_exists(1, $matches)
					|| $matches[1] === ''
					|| !extension_loaded($matches[1])
				) {
					$missingExtensions[$matches[1]] = true;
				}
			}
		}
		if (count($missingExtensions)) {
			throw new UserException(B::format(
				'<kbd>{package}</kbd> needs the following missing PHP {extension}: <strong>{extensions}</strong>.',
				package: $cmd->package,
				extension: (count($missingExtensions) > 1) ? 'extensions' : 'extension',
				extensions: implode(', ', array_keys($missingExtensions)),
			));
		}
		if (isset($cmd->version)) {
			$version = $cmd->version;
			$packages = $packages->filter(
				static function (Package $package) use ($version): bool {
					return $version->cmp($package->version) === 0;
				}
			)->values();

			if (!count($packages)) {
				throw new UserException(B::format(
					'<kbd>{package}</kbd> does not exist in version <kbd>{version}</kbd>.',
					package: $cmd->package,
					version: (string)$cmd->version,
				));
			}
			if (!$packages->firstOrFail()->compatible) {
				// The requested version exists, but not for this bot; installing
				// it is still allowed, so no exception is raised here
			}
			return $cmd->version;
		}
		$packages = $packages->filter(
			static function (Package $package): bool {
				return $package->compatible;
			}
		)->values();

		$newestPackage = $packages->first();
		if (!isset($newestPackage)) {
			throw new UserException(B::format(
				'No version of <kbd>{package}</kbd> found that is compatible with Nadybot {version}.',
				package: $cmd->package,
				version: BotRunner::getVersion(),
			));
		}
		return new SemanticVersion($newestPackage->version);
	}

	private function downloadPackage(string $package, SemanticVersion $version): string {
		$url = static::API . "/packages/{$package}/{$version}/download";
		$client = $this->builder->build();

		$response = $client->request(new Request($url));
		if ($response->getStatus() === 404) {
			throw new UserException(B::format(
				'No package <kbd>{package}</kbd> found in version <kbd>{version}</kbd>.',
				package: $package,
				version: $version,
			));
		} elseif ($response->getStatus() !== 200) {
			throw new UserException('Error downloading the package.');
		}
		if ($response->getHeader('content-type') !== 'application/zip') {
			throw new UserException('The downloaded data was not a package');
		}
		$body = $response->getBody()->buffer();
		if ($body === '') {
			throw new UserException('The server returned an empty reply when downloading the package.');
		}
		return $body;
	}

	/** Try to get a ZipArchive from a HttpResponse */
	private function getZip(string $data): ZipArchive {
		try {
			$temp = $this->fs->tempnam(sys_get_temp_dir(), 'nadybot-module');
			$this->fs->write($temp, $data);
		} catch (FilesystemException $e) {
			throw new UserException(
				'Error writing to temporary file: ' . $e->getMessage(),
				0,
				$e
			);
		}
		$zip = new ZipArchive();
		$openResult = $zip->open($temp);
		$this->fs->deleteFile($temp);
		if ($openResult !== true) {
			throw new UserException('The downloaded file was corrupt.');
		}
		if ($zip->numFiles < 1) {
			throw new UserException("The package didn't contain any data.");
		}
		return $zip;
	}

	/** Install a requested package that comes as a callback */
	private function installPackage(string $data, PackageAction $cmd): InlineContent {
		if (!extension_loaded('zip')) {
			throw new UserException(
				'Your PHP version does not have the "zip" extension installed. '.
				'If you want to be able to use this command, make sure to add that '.
				'extension on your system.'
			);
		}
		$zip = $this->getZip($data);
		$targetDir = $this->getExtraModulesDir();

		if ($targetDir === null) {
			throw new UserException(
				'Your Bot configuration does not have an extra modules dir defined. '.
				'If you want to be able to install additional, user-provided modules, '.
				'please add one.'
			);
		}
		$oldVersion = $this->getInstalledVersion($cmd->package, $targetDir);
		$cmd->oldVersion = isset($oldVersion) ? new SemanticVersion($oldVersion) : null;
		$this->checkCanInstallVersion($cmd);

		$this->logger->notice('Installing module {package} into {dir}', [
			'package' => $cmd->package,
			'dir' => $targetDir . \DIRECTORY_SEPARATOR . $cmd->package,
		]);
		if (!$this->fs->exists("{$targetDir}/{$cmd->package}/")) {
			try {
				$this->fs->createDirectoryRecursively("{$targetDir}/{$cmd->package}", 0o700);
			} catch (\Exception $e) {
				$this->logger->error('Error on mkdir of {dir}: {error}', [
					'dir' => $targetDir . \DIRECTORY_SEPARATOR . $cmd->package,
					'error' => $e->getMessage(),
					'exception' => $e,
				]);
				throw new UserException(
					B::format('There was an error creating <strong>{dir}</strong>.', dir: "{$targetDir}/{$cmd->package}"),
					0,
					$e
				);
			}
		}
		$this->removePackageInstallation($cmd, $targetDir);

		$this->db->table(PackageFile::getTable())
			->where('module', $cmd->package)
			->delete();
		$this->installAndRegisterZip($zip, $cmd, $targetDir);

		$this->classLoader->setModulePath($cmd->package, $targetDir . '/' . $cmd->package);
		if ($cmd->action === $cmd::INSTALL) {
			return B::formatSuccess(
				'<kbd>{package}</kbd> <strong>{version}</strong> installed successfully. '.
				'Restart the bot for the changes to take effect.',
				package: $cmd->package,
				version: (string)$cmd->version,
			);
		}
		return B::formatSuccess(
			'<kbd>{package}</kbd> successfully upgraded {upgrade}to {version}. '.
			'Restart the bot for the changes to take effect.',
			package: $cmd->package,
			version: (string)$cmd->version,
			upgrade: (string)$cmd->oldVersion === '' ? null : "from {$cmd->oldVersion} ",
		);
	}

	/**
	 * Extract all files from the zip file according to spec
	 * and register them in the database for update
	 */
	private function installAndRegisterZip(ZipArchive $zip, PackageAction $cmd, string $targetDir): void {
		$subDir = $this->getSubdir($zip);
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$fileName = $zip->getNameIndex($i);
			if ($subDir === $fileName || $fileName === false) {
				continue;
			}
			$targetFile = "{$targetDir}/{$cmd->package}/" . substr($fileName, strlen($subDir));
			if (substr($targetFile, -1, 1) === '/') {
				try {
					if (!$this->fs->exists($targetFile)) {
						$this->fs->createDirectoryRecursively($targetFile, 0o700);
					}
				} catch (Throwable $e) {
					$this->logger->error('Error on mkdir of {dir}: {error}', [
						'dir' => $targetFile,
						'error' => $e->getMessage(),
						'exception' => $e,
					]);
					throw new UserException(
						B::format('There was an error creating <strong>{file}</strong>.', file: $targetFile),
						0,
						$e
					);
				}
			} else {
				try {
					$fileData = $zip->getFromIndex($i);
					if ($fileData === false) {
						continue;
					}
					$this->fs->write($targetFile, $fileData);
				} catch (Throwable $e) {
					$this->logger->error('Error on extraction of {file}: {error}', [
						'file' => $targetFile,
						'error' => $e->getMessage(),
						'exception' => $e,
					]);
					throw new UserException(
						B::format('There was an error extracting <strong>{file}</strong>.', file: $targetFile),
						0,
						$e
					);
				}
			}
			$index = $zip->getNameIndex($i);
			if ($index === false) {
				continue;
			}
			$this->logger->notice('unzip -> {file}', ['file' => $targetFile]);
			$this->db->insert(new PackageFile(
				module: $cmd->package,
				version: (string)$cmd->version,
				file: "{$cmd->package}/" . substr($index, strlen($subDir)),
			));
		}
	}

	/** Check if the action in $cmd can be done version-wise */
	private function checkCanInstallVersion(PackageAction $cmd): true {
		if (!isset($cmd->version)) {
			throw new UserException(B::format(
				"<kbd>{package}</kbd> is not installed and doesn't provide proper version info.",
				package: $cmd->package,
			));
		}
		if (!isset($cmd->oldVersion) && $cmd->action === $cmd::UPGRADE) {
			throw new UserException(B::format(
				'<kbd>{package}</kbd> is not installed, nothing to upgrade.',
				package: $cmd->package,
			));
		}
		if (!isset($cmd->oldVersion)) {
			return true;
		}
		// Installed in unknown (pre-aopkg format) version
		if ((string)$cmd->oldVersion === '') {
			return true;
		}
		$cmp = $cmd->oldVersion->cmp($cmd->version);
		if ($cmp < 0 && $cmd->action !== $cmd::UPGRADE) {
			throw new UserException(B::format(
				'You have <kbd>{package}</kbd> <strong>{old}</strong> installed. Use {update} to update this installation.',
				package: $cmd->package,
				old: (string)$cmd->oldVersion,
				update: B::syntax("package update {$cmd->package} {$cmd->version}"),
			));
		} elseif ($cmp === 0) {
			throw new UserException(B::format(
				'<kbd>{package}</kbd> <strong>{old}</strong> is already installed.',
				package: $cmd->package,
				old: (string)$cmd->oldVersion,
			));
		} elseif ($cmp > 0) {
			throw new UserException(B::format(
				'You cannot downgrade to <kbd>{package} {version}</kbd>.',
				package: $cmd->package,
				version: (string)$cmd->version,
			));
		}
		return true;
	}
}
