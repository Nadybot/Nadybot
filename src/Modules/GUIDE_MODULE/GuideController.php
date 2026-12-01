<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use function Amp\ByteStream\splitLines;

use Amp\File\FilesystemException;
use IteratorIterator;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandAlias,
	Filesystem,
	ModuleInstance,
	Safe,
	Text,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 * Guides compiled by Plugsz (RK1)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'guides',
		accessLevel: AccessLevel::Guest,
		description: 'Guides for AO',
		alias: 'guide'
	)
]
class GuideController extends ModuleInstance {
	private const string FILE_EXT = '.txt';

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	private string $path;

	#[NCA\Setup]
	public function setup(): void {
		$this->commandAlias->register($this->moduleName, 'guides healdelta', 'healdelta');
		$this->commandAlias->register($this->moduleName, 'guides lag', 'lag');
		$this->commandAlias->register($this->moduleName, 'guides nanodelta', 'nanodelta');
		$this->commandAlias->register($this->moduleName, 'guides stats', 'stats');
		$this->commandAlias->register($this->moduleName, 'aou 11', 'title');
		$this->commandAlias->register($this->moduleName, 'guides breed', 'breed');
		$this->commandAlias->register($this->moduleName, 'guides breed', 'breeds');
		$this->commandAlias->register($this->moduleName, 'guides doja', 'doja');
		$this->commandAlias->register($this->moduleName, 'guides gos', 'gos');
		$this->commandAlias->register($this->moduleName, 'guides gos', 'faction');
		$this->commandAlias->register($this->moduleName, 'guides gos', 'guardian');
		$this->commandAlias->register($this->moduleName, 'guides light', 'light');

		$this->path = __DIR__ . '/guides/';
	}

	/** See a list of all the guides in alphabetical order */
	#[NCA\HandlesCommand('guides')]
	public function guidesListCommand(CmdContext $context): void {
		/** @var array<string,string> */
		$topicList = [];
		try {
			$fileList = $this->fs->listFiles($this->path);
			foreach ($fileList as $fileName) {
				if (!str_ends_with($fileName, self::FILE_EXT)) {
					continue;
				}

				$handle = $this->fs->openFile($this->path . '/' . $fileName, 'r');

				$iter = new IteratorIterator(splitLines($handle));
				$iter->rewind();
				if (!$iter->valid()) {
					$handle->close();
					continue;
				}

				/** @psalm-var string */
				$firstLine = $iter->current();
				$firstLine = strip_tags(trim($firstLine));
				$topicList[$firstLine] = basename($fileName, self::FILE_EXT);
			}
		} catch (FilesystemException $e) {
			$msg = 'Error reading topics: ' . $e->getMessage();
			$context->reply($msg);
			return;
		}

		ksort($topicList);

		$linkContents = "<header2>Available guides<end>\n";
		foreach ($topicList as $topic => $file) {
			$linkContents .= '<tab>'.
				Text::makeChatcmd($topic, "/tell <myname> guides {$file}") . "\n";
		}

		if (count($topicList)) {
			$msg = Text::makeBlob('Topics (' . count($topicList) . ')', $linkContents);
		} else {
			$msg = 'No topics available.';
		}
		$context->reply($msg);
	}

	/** See a specific guide */
	#[NCA\HandlesCommand('guides')]
	#[NCA\Help\Epilogue(
		'<section title="Common guides"><dl>'.
		'<dt>To see information about the different breeds</dt><dd><syntax>guides breed</syntax> or <syntax>breed</syntax></dd>'.
		'<dt>To see information about healdelta</dt><dd><syntax>guides healdelta</syntax> or <syntax>healdelta</syntax></dd>'.
		'<dt>To see information about nanodelta</dt><dd><syntax>guides nanodelta</syntax> or <syntax>nanodelta</syntax></dd>'.
		'<dt>To see options for reducing client-side lag</dt><dd><syntax>guides lag</syntax> or <syntax>lag</syntax></dd>'.
		'<dt>To see hidden character stats</dt><dd><syntax>guides stats</syntax> or <syntax>stats</syntax></dd>'.
		'<dt>To see nanos and items that buff abilities and common skills</dt><dd><syntax>guides buffs</syntax> or <syntax>buffs</syntax></dd>'.
		'<dt>To see information about title levels</dt><dd><syntax>guides title</syntax> or <syntax>title</syntax></dd>'.
		'</dl></section>'
	)]
	public function guidesShowCommand(
		CmdContext $context,
		#[NCA\Parameter\FilenameStr] string $guideName
	): void {
		// get the filename and read in the file
		$fileName = strtolower($guideName);
		$file = $this->path . $fileName . self::FILE_EXT;
		$msg = "No guide named <highlight>{$fileName}<end> was found.";
		try {
			if (!$this->fs->exists($file)) {
				$context->reply($msg);
				return;
			}
			$info = $this->fs->read($file);

			/**
			 * @var list<string>
			 *
			 * @psalm-var non-empty-list<string>
			 */
			$lines = explode("\n", $info);

			$firstLine = Safe::pregReplace('/<header>(.+)<end>/', '$1', array_shift($lines));
			$info = trim(implode("\n", $lines));
			$msg = Text::makeBlob('Guide for "' . $firstLine . '"', $info, $firstLine);
		} catch (FilesystemException) {
		}
		$context->reply($msg);
	}
}
