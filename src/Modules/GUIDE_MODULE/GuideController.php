<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use function Amp\ByteStream\splitLines;

use Amp\File\FilesystemException;
use AO\Markup\{Build as B, Document};
use IteratorIterator;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandAlias,
	Filesystem,
	Markup,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 * Guides compiled by Plugsz (RK1)
 *
 * The guides in guides/ are AoXML files: the old BBML files were converted once with the
 * library's `BbmlImporter` (botName 'Nadybot', symbol '!', detectTables/detectLists on,
 * Fidelity::Exact). The old `<header>` first line became the `<h1>` line in front of the
 * serialised body:
 *
 * ```php
 * // <h1>{topic}</h1>\n\n . trim((new AoXmlSerializer())->export($importer->import($body), $context)) . "\n"
 * ```
 *
 * The first line of a file is the `<h1>` with the topic; the rest of the file is the guide
 * and may freely use `<section>`, `<table>`, `<quote>`, `<footer>` and friends. A
 * `<window>` element of its own is not allowed: the code wraps the body into the window,
 * and a `<footer>` of the file is hoisted to the end of it.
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
	private const string FILE_EXT = '.aoxml';

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private Markup $markup;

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
				// The first line is the <h1> with the topic that guides2aoxml wrote around the guide
				$firstLine = html_entity_decode(strip_tags(trim($firstLine)));
				$topicList[$firstLine] = basename($fileName, self::FILE_EXT);
			}
		} catch (FilesystemException $e) {
			$context->reply(B::text('Error reading topics: ', $e->getMessage()));
			return;
		}

		ksort($topicList);

		if (count($topicList)) {
			$topics = B::ul();
			foreach ($topicList as $topic => $file) {
				$topics->addItem(B::cmd("guides {$file}", $topic));
			}
			$msg = B::window('Topics (' . count($topicList) . ')')
				->add(B::section(title: 'Available guides')->add($topics))
				->asDocument();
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
		$msg = B::formatError('No guide named <kbd>{name}</kbd> was found.', name: $fileName);
		try {
			if (!$this->fs->exists($file)) {
				$context->reply($msg);
				return;
			}
			$msg = $this->guideReply($fileName, $this->fs->read($file));
		} catch (FilesystemException) {
			// reading the file failed: like before the conversion, the not-found reply stands
		}
		$context->reply($msg);
	}

	/**
	 * Parse one guide file into its reply
	 *
	 * The first line of a file is the `<h1>` with the topic; the rest is the guide. The rest
	 * is parsed inside a window, so that `<footer>` elements of the file are legal and
	 * hoisted to the end of the window (parse warns about a `<footer>` outside a window,
	 * like the reply would otherwise show it as a paragraph).
	 */
	private function guideReply(string $fileName, string $content): Document {
		/**
		 * @var list<string>
		 *
		 * @psalm-var non-empty-list<string>
		 */
		$lines = explode("\n", $content);

		// The h1 of the file is the topic of the guide: the window title, which the game
		// renderer shows as the window's header line, so like makeBlob()'s third
		// parameter did
		$topic = html_entity_decode(strip_tags(trim(array_shift($lines))));
		// An empty file (or a first line of only tags) falls back to the file name,
		// like makeBlob()'s third parameter did
		if ($topic === '') {
			$topic = $fileName;
		}
		$guide = $this->markup->parse(
			'<window id="guide" title="' . htmlspecialchars($topic, \ENT_QUOTES) . '">'.
			"\n".implode("\n", $lines)."\n</window>"
		)->getWindow('guide');
		if (!isset($guide)) {
			return B::document(B::formatError('No guide named <kbd>{name}</kbd> was found.', name: $fileName));
		}
		$window = B::window($guide->title);
		if ($guide->children === []) {
			$window->add(' ');
		} else {
			$window->add(...$guide->children);
		}
		return $window->asDocument(link: "Guide for \"{$guide->title}\"");
	}
}
