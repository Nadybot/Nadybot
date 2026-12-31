<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\PlainExporter;
use AO\Markup\Node\{Align, ItemShow};
use Closure;
use Nadybot\Core\Safe;
use Nadybot\Modules\ITEMS_MODULE\AODBEntry;

/** Turns the BBCode of AO-Universe guides into AoXML */
class AOUConverter {
	public const string HOMEPAGE = 'https://www.ao-universe.com';

	/** Tables with more characters in a line don't fit into a window of the game */
	private const int MAX_TABLE_WIDTH = 120;

	/** Characters between two columns of a table without spacing */
	private const int COLUMN_GAP = 2;

	/** Characters between two columns of a table with spacing="1" */
	private const int SPACED_COLUMN_GAP = 6;

	/** An icon is as wide as this many characters */
	private const int ICON_WIDTH = 7;

	private BBCodeParser $parser;

	/** @param Closure(int): ?AODBEntry $findItem Looks an item up by its id */
	public function __construct(
		private readonly Closure $findItem,
	) {
		$this->parser = new BBCodeParser();
	}

	/**
	 * Convert the text of a guide
	 *
	 * @return list<Content>
	 */
	public function convert(string $bbcode): array {
		$flow = new AOUFlow();
		$this->walk($this->parser->parse($bbcode), new AOUStyle(), $flow);
		return $flow->blocks();
	}

	/** Convert a short text, like the name of the author */
	public function convertInline(string $bbcode): InlineContent {
		$flow = new AOUFlow(sections: false, tables: false);
		$this->walk($this->parser->parse($bbcode), new AOUStyle(), $flow);
		return $flow->inline();
	}

	/** The AoXML content of an [item], [itemname] or [itemicon] that we know */
	public static function itemContent(string $type, AODBEntry $row): InlineContent {
		$show = match ($type) {
			'itemicon' => ItemShow::Icon,
			'itemname' => ItemShow::Text,
			default => ItemShow::Both,
		};
		return B::item($row->lowid, $row->highid, $row->highql, $row->name, icon: $row->icon, show: $show);
	}

	/** @param list<string|BBCodeNode> $nodes */
	private function walk(array $nodes, AOUStyle $style, AOUFlow $flow): void {
		foreach ($nodes as $i => $node) {
			if (is_string($node)) {
				$this->text($node, $style, $flow);
				continue;
			}
			switch ($node->name) {
				case 'br':
				case 'cttr':
					$flow->newLine();
					break;
				case 'cttd':
					$flow->add(' | ', $style);
					break;
				case 'ts_ts':
					$flow->add(' + ', $style);
					break;
				case 'ts_ts2':
					$flow->add(' = ', $style);
					break;
				case 'anchor':
					break;
				case 'center':
					$old = $flow->setCentered(true);
					$this->walk($node->children, $style, $flow);
					$flow->endLine();
					$flow->setCentered($old);
					break;
				case 'ct':
					$this->table($node, $style, $flow);
					break;
				case 'list':
					$this->list($node, $style, $flow);
					break;
				case 'quote':
					$blocks = $this->blocks($node->children, $style)->blocks();
					if ($blocks !== []) {
						$flow->addBlock(B::quote(...$blocks));
					}
					break;
				case 'spoiler':
					$title = trim($this->decode(Safe::pregReplace('/\[[^\]]*\]/', '', $node->param)));
					$flow->addBlock(
						B::section($title === '' ? 'Spoiler' : "Spoiler: {$title}")
							->add(...$this->blocks($node->children, $style)->blocks())
					);
					break;
				case 'img':
				case 'imgthumb':
					$flow->add($this->image($node->text(), null), $style);
					break;
				case 'url':
				case 'localurl':
					$flow->add($this->link($node), $style);
					break;
				case 'waypoint':
					$this->waypoint($node, $style, $flow);
					break;
				case 'item':
				case 'itemname':
				case 'itemicon':
					$this->item($node, $style, $flow);
					// The icon is above the name, so there is often no space behind it
					$next = $nodes[$i + 1] ?? null;
					if ($node->name === 'item' && is_string($next) && Safe::pregMatch('/^[\pL\pN(]/u', $next) !== []) {
						$flow->newLine();
					}
					break;
				default:
					$this->walk($node->children, $style->with($node), $flow);
			}
		}
	}

	/**
	 * Convert the content of a tag on its own
	 *
	 * @param list<string|BBCodeNode> $nodes
	 */
	private function blocks(array $nodes, AOUStyle $style, bool $tables=true): AOUFlow {
		$flow = new AOUFlow(sections: false, tables: $tables);
		$this->walk($nodes, $style, $flow);
		$flow->endParagraph();
		return $flow;
	}

	private function text(string $text, AOUStyle $style, AOUFlow $flow): void {
		foreach (explode("\n", str_replace("\r", '', $this->decode($text))) as $i => $line) {
			if ($i > 0) {
				$flow->newLine();
			}
			$flow->add($line, $style);
		}
	}

	private function decode(string $text): string {
		return html_entity_decode($text, \ENT_QUOTES|\ENT_HTML5);
	}

	private function list(BBCodeNode $node, AOUStyle $style, AOUFlow $flow): void {
		$items = $node->tags('*');
		$loose = array_values(array_filter(
			$node->children,
			static fn (string|BBCodeNode $child): bool => is_string($child) || $child->name !== '*',
		));
		// Without items, authors use lists to indent text
		$before = $this->blocks($loose, $style);
		if (!$before->isEmpty()) {
			$flow->addBlock(B::indent(...$before->blocks()));
		}
		$isOrdered = in_array(strtolower($node->param), ['o', '1', 'a'], true);
		$list = $isOrdered ? B::ol() : B::ul();
		$hasItems = false;
		foreach ($items as $item) {
			$content = $this->blocks($item->children, $style);
			if (!$content->isEmpty()) {
				$list->add(B::li()->add(...$content->blocks()));
				$hasItems = true;
			}
		}
		if ($hasItems) {
			$flow->addBlock($list);
		}
	}

	/**
	 * Show a table, unless it is only there for the layout or too wide
	 *
	 * Tables with a single column are only used for the layout of the website.
	 */
	private function table(BBCodeNode $table, AOUStyle $style, AOUFlow $flow): void {
		$rows = $this->rows($table, $style);
		$numCells = 0;
		$numColumns = 0;
		foreach ($rows as $row) {
			$numCells = max($numCells, count($row));
			$numColumns = max($numColumns, $this->countColumns($row));
		}
		if ($numCells < 2) {
			// Tables cannot be centered, so don't center only the text between them
			$wasCentered = $flow->setCentered(false);
			$flow->endParagraph();
			foreach ($rows as $row) {
				$this->walk($this->trim($row[0]->node->children), $style, $flow);
				$flow->endLine();
			}
			$flow->endParagraph();
			$flow->setCentered($wasCentered);
			return;
		}
		$numHeaders = 0;
		while ($numHeaders < count($rows) - 1 && $this->isHeader($rows[$numHeaders])) {
			$numHeaders++;
		}
		$widths = $this->columnWidths($rows, $numColumns);
		$numGaps = max(0, count($widths) - 1);
		$width = array_sum($widths);
		if ($width + self::COLUMN_GAP * $numGaps > self::MAX_TABLE_WIDTH) {
			$this->stackedTable($rows, $style, $flow);
			return;
		}

		$aligns = $this->columnAligns(array_slice($rows, $numHeaders));
		// Cells often have several lines, so give them some space, unless the table only fits without
		$isSpaced = $width + self::SPACED_COLUMN_GAP * $numGaps <= self::MAX_TABLE_WIDTH;
		$result = B::table(spacing: $isSpaced ? 1 : 0);
		foreach ($rows as $y => $row) {
			$tr = B::tr();
			$column = 0;
			foreach ($row as $x => $cell) {
				// The last cell of a short row, e.g. a title above everything, takes the rest
				$span = $x === count($row) - 1 ? $numColumns - $column : $cell->colspan;
				$columnAlign = $span === 1 ? ($aligns[$column] ?? Align::Left) : Align::Left;
				if ($y < $numHeaders) {
					$align = $span === 1 ? $columnAlign : $cell->align;
					$td = B::th(null, $align === Align::Left ? null : $align, $span);
				} else {
					$isDefault = $cell->align === ($numHeaders > 0 ? $columnAlign : Align::Left);
					$td = B::td(null, $isDefault ? null : $cell->align, $span);
				}
				$content = $y < $numHeaders
					? $this->blocks($this->trim($cell->node->children), new AOUStyle(plain: true))
					: $cell->content;
				$tr->add($td->add(...$content->blocks()));
				$column += $span;
			}
			$result->add($tr);
		}
		$flow->addBlock($result);
	}

	/**
	 * Show every row of a table as a paragraph with one line per cell
	 *
	 * The cells get the names of their columns. Long tables of the website sometimes
	 * have several parts with a header of their own.
	 *
	 * @param list<non-empty-list<AOUCell>> $rows
	 */
	private function stackedTable(array $rows, AOUStyle $style, AOUFlow $flow): void {
		$labels = [];
		$wasCentered = $flow->setCentered(false);
		$flow->endParagraph();
		foreach ($rows as $y => $row) {
			if (count($row) > 1 && $y < count($rows) - 1 && $this->isHeader($row)) {
				$labels = [];
				$column = 0;
				foreach ($row as $cell) {
					$labels[$column] = trim($this->decode($cell->node->text()));
					$column += $cell->colspan;
				}
				continue;
			}
			$column = 0;
			foreach ($row as $cell) {
				$label = $labels[$column] ?? '';
				$column += $cell->colspan;
				if ($cell->content->isEmpty()) {
					continue;
				}
				if ($label !== '') {
					$flow->add(rtrim($label, ':') . ': ', new AOUStyle(bold: true));
				}
				$this->walk($this->trim($cell->node->children), $style, $flow);
				$flow->endLine();
			}
			$flow->endParagraph();
		}
		$flow->setCentered($wasCentered);
	}

	/**
	 * The rows of a table that are not just empty space
	 *
	 * @return list<non-empty-list<AOUCell>>
	 */
	private function rows(BBCodeNode $table, AOUStyle $style): array {
		$rows = [];
		foreach ($table->tags('cttr') as $tr) {
			$cells = [];
			$isEmpty = true;
			foreach ($tr->tags('cttd') as $td) {
				$content = $this->blocks($this->trim($td->children), $style, tables: false);
				$isEmpty = $isEmpty && $content->isEmpty();
				$cells []= new AOUCell($td, $content);
			}
			if (!$isEmpty && $cells !== []) {
				$rows []= $cells;
			}
		}
		return $rows;
	}

	/** @param list<AOUCell> $row */
	private function countColumns(array $row): int {
		// The span of the last cell does not matter, it always takes the rest
		return array_sum(array_map(static fn (AOUCell $cell): int => $cell->colspan, array_slice($row, 0, -1))) + 1;
	}

	/** @param list<AOUCell> $row */
	private function isHeader(array $row): bool {
		$hasText = false;
		foreach ($row as $cell) {
			if (!$cell->content->isEmpty() && !$cell->content->isBold()) {
				return false;
			}
			$hasText = $hasText || $cell->content->isBold();
		}
		return $hasText;
	}

	/**
	 * How the first cell of every column is aligned
	 *
	 * @param list<list<AOUCell>> $rows
	 *
	 * @return array<int,Align>
	 */
	private function columnAligns(array $rows): array {
		$aligns = [];
		foreach ($rows as $row) {
			$column = 0;
			foreach ($row as $cell) {
				if ($cell->colspan === 1) {
					$aligns[$column] ??= $cell->align;
				}
				$column += $cell->colspan;
			}
		}
		return $aligns;
	}

	/**
	 * The number of characters in the widest line of every column of a table
	 *
	 * @param list<list<AOUCell>> $rows
	 *
	 * @return array<int,int>
	 */
	private function columnWidths(array $rows, int $numColumns): array {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$exporter = new PlainExporter();
		$columns = [];
		foreach ($rows as $row) {
			$column = 0;
			foreach ($row as $x => $cell) {
				// The last cell of a short row spans the other columns
				if ($cell->colspan === 1 && ($x < count($row) - 1 || $column === $numColumns - 1)) {
					$text = $exporter->export(B::document(...$cell->content->blocks()), $context);
					// The game only shows the label of a link
					$text = Safe::pregReplace('~ \(https?://[^\s)]+\)~', '', $text);
					$width = max(array_map(mb_strlen(...), explode("\n", $text)));
					if ($cell->node->contains('itemicon')) {
						$width += self::ICON_WIDTH;
					}
					$columns[$column] = max($columns[$column] ?? 0, $width);
				}
				$column += $cell->colspan;
			}
		}
		return $columns;
	}

	/**
	 * Remove the line breaks at the start and end, they are only there to make the BBCode readable
	 *
	 * @param list<string|BBCodeNode> $nodes
	 *
	 * @return list<string|BBCodeNode>
	 */
	private function trim(array $nodes): array {
		$last = count($nodes) - 1;
		if ($last >= 0 && is_string($nodes[0])) {
			$nodes[0] = ltrim($nodes[0]);
		}
		if ($last >= 0 && is_string($nodes[$last])) {
			$nodes[$last] = rtrim($nodes[$last]);
		}
		return $nodes;
	}

	/** A link to a guide opens it in the game, everything else in the browser */
	private function link(BBCodeNode $node): InlineContent {
		$label = trim($this->decode($node->text()));
		$target = trim($this->decode($node->param));
		$images = [...$node->tags('img'), ...$node->tags('imgthumb')];
		if ($images !== []) {
			return $this->image($images[0]->text(), $target);
		}
		if ($target === '') {
			$target = $label;
		}
		$guide = Safe::pregMatch('~[?&]pid=(\d+)|^https?://(?:www\.)?ao-universe\.com/guides/(\d+)/?(?:$|[?#])~', $target);
		if ($guide !== []) {
			$id = ($guide[1] ?? '') !== '' ? $guide[1] : ($guide[2] ?? '');
			return B::cmd("aou {$id}", $label === '' ? "Guide {$id}" : $label);
		}
		$url = $this->absoluteUrl($target);
		return $url === null ? B::text($label) : B::url($url, $label === '' ? $url : $label);
	}

	/** Icons of items are shown everywhere, all other pictures are links where they cannot be shown */
	private function image(string $source, ?string $target): InlineContent {
		$source = trim($this->decode($source));
		$icon = Safe::pregMatch('~/aoicons/(\d+)\.\w+$~', $source);
		if ($icon !== []) {
			return B::text(B::icon((int)$icon[1]));
		}
		$url = $this->absoluteUrl($source);
		$link = $this->absoluteUrl($target ?? '');
		$image = $url === null ? null : B::img($url, alt: 'Image');
		if ($image !== null) {
			return $link === null ? B::text($image) : B::text(B::url($link, $image));
		}
		// Only images with https can be shown
		$link ??= $url;
		return $link === null ? B::text('[Image]') : B::text('[', B::url($link, 'Image'), ']');
	}

	/** The full URL of a link that can be relative to the website, or null if it is none */
	private function absoluteUrl(string $url): ?string {
		if (Safe::pregMatch('~^https?://\S+$~i', $url) !== []) {
			return $url;
		}
		if ($url === '' || Safe::pregMatch('~^[a-z][a-z0-9+.-]*:|\s~i', $url) !== []) {
			return null;
		}
		if (str_starts_with($url, '//')) {
			return "https:{$url}";
		}
		return self::HOMEPAGE . '/' . ltrim(Safe::pregReplace('~^\./~', '', $url), '/');
	}

	private function waypoint(BBCodeNode $node, AOUStyle $style, AOUFlow $flow): void {
		$params = [];
		foreach (explode(' ', $node->param) as $param) {
			$parts = explode('=', $param, 2);
			$params[strtolower($parts[0])] = $parts[1] ?? '';
		}
		$x = $params['x'] ?? '';
		$y = $params['y'] ?? '';
		$pf = $params['pf'] ?? '';
		if (!is_numeric($x) || !is_numeric($y) || !is_numeric($pf)) {
			$this->walk($node->children, $style, $flow);
			return;
		}
		$label = trim($this->decode($node->text()));
		$flow->add(B::waypoint(
			x: (int)round((float)$x),
			y: (int)round((float)$y),
			pf: (int)$pf,
			label: ltrim("{$label} ({$x}x{$y})"),
		), $style);
	}

	/** An item, "id" or "id;icon;name". Only items that we know can be a link */
	private function item(BBCodeNode $node, AOUStyle $style, AOUFlow $flow): void {
		$parts = explode(';', $this->decode($node->text()), 3);
		$id = trim($parts[0]);
		$row = ctype_digit($id) ? ($this->findItem)((int)$id) : null;
		if ($row !== null && strtolower($node->param) !== 'nolink') {
			$item = self::itemContent($node->name, $row);
			if ($node->name === 'item' && $row->icon > 0) {
				$name = B::item($row->lowid, $row->highid, $row->highql, $row->name);
				$flow->addItem($item, $row->icon, $name, $style);
			} else {
				$flow->add($item, $style);
			}
			return;
		}
		$name = $row->name ?? trim($parts[2] ?? '');
		$icon = $row->icon ?? (int)($parts[1] ?? 0);
		if ($name === '') {
			$name = $id;
		}
		if ($icon < 1 || $node->name === 'itemname') {
			$flow->add(B::text($name), $style);
		} elseif ($node->name === 'itemicon') {
			$flow->add(B::text(B::icon($icon)), $style);
		} else {
			$flow->addItem(B::text(B::icon($icon), ' ', $name), $icon, B::text($name), $style);
		}
	}
}
