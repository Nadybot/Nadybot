<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use AO\Markup\{Build as B, Content, InlineContent, Node\Align};
use Nadybot\Core\Safe;

/**
 * Collects the content of an AO-Universe guide while it is converted
 *
 * Pieces are put into lines, lines into paragraphs. Large text that has a line of its
 * own is the heading of a section with everything up to the next heading. Items have
 * their icon above the name, unless they are part of a sentence.
 */
class AOUFlow {
	/** @var list<array{content: Content, heading: int, centered: bool}> */
	private array $blocks = [];

	/** @var list<list<InlineContent>> The lines of the current paragraph */
	private array $lines = [];

	/** @var list<array{styled: InlineContent, plain: string|InlineContent, icon: int, name: ?InlineContent}> */
	private array $line = [];

	private bool $hasContent = false;

	/** The smallest size of all the text in the line, 0 if it is not a heading */
	private ?int $lineSize = null;

	private bool $allBold = true;

	private bool $isEmpty = true;

	private bool $centered = false;

	/**
	 * @param bool $sections Whether large text starts sections
	 * @param bool $tables   Whether several items in a line can be a table
	 */
	public function __construct(
		private readonly bool $sections=true,
		private readonly bool $tables=true,
	) {
	}

	/** Add text or a link to the current line */
	public function add(string|InlineContent $piece, AOUStyle $style): void {
		$this->addPiece($piece, $style);
	}

	/**
	 * Add an item that has its icon above the name if there are only items in the line
	 *
	 * @param InlineContent $inSentence The item with the icon next to the name
	 * @param InlineContent $name       The item without the icon
	 */
	public function addItem(InlineContent $inSentence, int $icon, InlineContent $name, AOUStyle $style): void {
		$this->addPiece($inSentence, $style, $icon, $style->apply($name));
	}

	/** End the line. An empty one ends the paragraph */
	public function newLine(): void {
		if (!$this->hasContent) {
			$this->line = [];
			$this->endParagraph();
			return;
		}
		$this->endLine();
	}

	/** End the line if there is something in it */
	public function endLine(): void {
		if ($this->hasContent) {
			$size = $this->lineSize ?? 0;
			if ($this->sections && $size > 0) {
				$title = B::text(...array_column($this->line, 'plain'));
				$this->flushLines();
				$this->push($title, heading: $size);
			} elseif (!$this->endItemLine()) {
				$this->lines []= array_column($this->line, 'styled');
			}
		}
		$this->line = [];
		$this->hasContent = false;
		$this->lineSize = null;
	}

	public function endParagraph(): void {
		$this->endLine();
		$this->flushLines();
	}

	/** Add a table, list, … */
	public function addBlock(Content $block): void {
		$this->endParagraph();
		$this->isEmpty = false;
		$this->allBold = false;
		$this->push($block);
	}

	/** Set whether the next paragraphs are centered, and return if they were until now */
	public function setCentered(bool $centered): bool {
		$old = $this->centered;
		if ($centered !== $old) {
			$this->endParagraph();
			$this->centered = $centered;
		}
		return $old;
	}

	/** Is there nothing to see at all? */
	public function isEmpty(): bool {
		return $this->isEmpty;
	}

	/** Is all the text bold? */
	public function isBold(): bool {
		return !$this->isEmpty && $this->allBold;
	}

	/**
	 * Everything that was added, with headings turned into sections
	 *
	 * @return list<Content>
	 */
	public function blocks(): array {
		$this->endParagraph();
		$sizes = array_values(array_filter(array_column($this->blocks, 'heading'), static fn (int $size): bool => $size > 0));
		$top = $sizes === [] ? 0 : max($sizes);
		$others = array_slice($sizes, 1);
		if ($others !== [] && $this->blocks[0]['heading'] > max($others)) {
			// Only the title of the whole guide has this size, don't indent everything else
			$top = max($others);
		}

		$result = [];
		$outer = null;
		$inner = null;
		foreach ($this->blocks as $block) {
			$content = $block['content'];
			if ($block['heading'] > 0 && $content instanceof InlineContent) {
				$inner = B::section($content);
				if ($block['heading'] >= $top || $outer === null) {
					$result []= $outer = $inner;
					$inner = null;
				} else {
					$outer->add($inner);
				}
				continue;
			}
			if ($block['centered']) {
				$content = B::center($content);
			}
			$section = $inner ?? $outer;
			if ($section !== null) {
				$section->add($content);
			} else {
				$result []= $content;
			}
		}
		return $result;
	}

	/** All the lines as inline content; blocks have no place in it */
	public function inline(): InlineContent {
		$this->endLine();
		return $this->joinLines($this->lines);
	}

	/** @param ?InlineContent $name For items: what to show below the icon */
	private function addPiece(string|InlineContent $piece, AOUStyle $style, int $icon=0, ?InlineContent $name=null): void {
		if ($piece === '') {
			return;
		}
		$this->line []= ['styled' => $style->apply($piece), 'plain' => $piece, 'icon' => $icon, 'name' => $name];
		if (is_string($piece) && trim($piece) === '') {
			return;
		}
		$this->hasContent = true;
		$this->isEmpty = false;
		$size = $style->isHeading() ? $style->size : 0;
		$this->lineSize = min($this->lineSize ?? $size, $size);
		$this->allBold = $this->allBold && $style->bold;
	}

	/** Put the icons above the names if there are only items in the line, and return if it was so */
	private function endItemLine(): bool {
		$numItems = 0;
		foreach ($this->line as $piece) {
			if ($piece['name'] !== null) {
				$numItems++;
			} elseif (!is_string($piece['plain']) || Safe::pregMatch('/[\pL\pN]/u', $piece['plain']) !== []) {
				return false;
			}
		}
		if ($numItems === 0 || ($numItems > 1 && !$this->tables)) {
			return false;
		}
		if ($numItems === 1) {
			$names = [];
			foreach ($this->line as $piece) {
				if ($piece['name'] !== null) {
					$this->lines []= [B::text(B::icon($piece['icon']))];
				}
				$names []= $piece['name'] ?? $piece['styled'];
			}
			$this->lines []= $names;
			return true;
		}
		$icons = B::tr();
		$names = B::tr();
		foreach ($this->line as $piece) {
			if ($piece['name'] !== null) {
				$icons->add(B::td(B::icon($piece['icon']), Align::Center));
				$names->add(B::td($piece['name'], Align::Center));
			} elseif (is_string($piece['plain']) && trim($piece['plain']) !== '') {
				$icons->add(B::td());
				$names->add(B::td(B::strong(trim($piece['plain']))));
			}
		}
		$this->flushLines();
		$this->push(B::table()->add($icons, $names));
		return true;
	}

	private function push(Content $content, int $heading=0, bool $centered=false): void {
		$this->blocks []= ['content' => $content, 'heading' => $heading, 'centered' => $centered];
	}

	private function flushLines(): void {
		if ($this->lines === []) {
			return;
		}
		$this->push(B::p($this->joinLines($this->lines)), centered: $this->centered);
		$this->lines = [];
	}

	/** @param list<list<InlineContent>> $lines */
	private function joinLines(array $lines): InlineContent {
		return B::join(array_map(static fn (array $line): InlineContent => B::text(...$line), $lines), B::br());
	}
}
