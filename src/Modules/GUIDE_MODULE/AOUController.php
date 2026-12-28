<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{Build as B, Content, Document, InlineContent, Node\ItemShow};
use DateInterval;
use DOMDocument;
use DOMElement;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Modules\ITEMS_MODULE\{
	AODBEntry,
	ItemsController,
};
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'aou',
		accessLevel: AccessLevel::Guest,
		description: 'Search for or view a guide from AO-Universe',
	)
]
class AOUController extends ModuleInstance {
	public const string AOU_URL = 'https://www.ao-universe.com/mobile/parser.php?bot=nadybot';
	public const string AOU_HOMEPAGE = 'https://www.ao-universe.com';

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Cache(prefix: 'guide')]
	private CacheInterface $cache;

	public function isValidXML(?string $data): bool {
		if (!isset($data) || !strlen($data)) {
			return false;
		}

		/** @phpstan-var non-empty-string $data */
		try {
			$dom = new DOMDocument();
			return $dom->loadXML($data) !== false;
		} catch (Throwable) {
			return false;
		}
	}

	/** View a specific guide on AO-Universe */
	#[NCA\HandlesCommand('aou')]
	public function aouView(CmdContext $context, int $guideId): void {
		$params = [
			'mode' => 'view',
			'id' => $guideId,
		];

		$cacheKey = (string)$guideId;
		$body = $this->cache->get($cacheKey);

		if ($body === null) {
			$client = $this->builder->build();

			$response = $client->request(new Request(
				self::AOU_URL . '&' . http_build_query($params)
			));
			$body = $response->getBody()->buffer();
			if ($response->getStatus() !== 200 || $body === '' || !$this->isValidXML($body)) {
				$context->reply(B::formatError(
					'An error occurred while trying to retrieve AOU guide with id <kbd>{id}</kbd>.',
					id: $guideId
				));
			}
			$this->cache->set($cacheKey, $body, new DateInterval('PT24H'));
		}
		try {
			/** @phpstan-var non-empty-string $body */
			$msg = $this->renderAOUGuide($body, $guideId);
		} catch (Exception $e) {
			$context->reply(B::formatError(
				'Error with AOU guide <kbd>{id}</kbd>: {error}',
				id: $guideId,
				error: $e->getMessage()
			));
			return;
		}
		$context->reply($msg);
	}

	/** @phpstan-param non-empty-string $body */
	public function renderAOUGuide(string $body, int $guideId): Document {
		$dom = new DOMDocument();
		$dom->loadXML($body);

		if ($dom->getElementsByTagName('error')->length > 0) {
			throw new Exception(
				$dom->getElementsByTagName('text')->item(0)->nodeValue ?? 'Unknown error'
			);
		}

		$content = $dom->getElementsByTagName('content')->item(0);
		if (!($content instanceof DOMElement)) { // @phpstan-ignore-line
			throw new Exception('Invalid XML structure');
		}
		$title = $content->getElementsByTagName('name')->item(0)->nodeValue ?? 'No Title';

		$blocks = [
			B::p(B::url(
				"https://www.ao-universe.com/main.php?site=knowledge&id={$guideId}",
				'Guide on AO-Universe'
			)),
			B::dl()
				->addField('Updated', $this->nodeValue($content, 'update') ?? '-')
				->addField('Profession', $this->nodeValue($content, 'class') ?? '-')
				->addField('Faction', $this->nodeValue($content, 'faction') ?? '-')
				->addField('Level', $this->nodeValue($content, 'level') ?? '-')
				->addField('Author', $this->processInline($this->nodeValue($content, 'author') ?? '-')),
		];
		$text = $this->nodeValue($content, 'text') ?? 'No content';
		array_push($blocks, ...$this->processInput($text));
		$blocks []= B::footer('Powered by ', B::url(self::AOU_HOMEPAGE, 'AO-Universe'));

		return B::window($title)->add(...$blocks)->asDocument();
	}

	/**
	 * Search for an AO-Universe guide and include guides that have the search terms in the guide text
	 *
	 * Note: this will search the name, category, and description as well as the guide body for matches.
	 */
	#[NCA\HandlesCommand('aou')]
	public function aouAllSearch(
		CmdContext $context,
		#[NCA\Parameter\Str('all')] string $action,
		string $search
	): void {
		$msg = $this->searchAndGetAOUGuide($search, true);
		$context->reply($msg);
	}

	/**
	 * Search for an AO-Universe guide
	 *
	 * Note: this will search the name, category, and description for matches
	 */
	#[NCA\HandlesCommand('aou')]
	public function aouSearch(CmdContext $context, string $search): void {
		$msg = $this->searchAndGetAOUGuide($search, false);
		$context->reply($msg);
	}

	/** @phpstan-param non-empty-string $body */
	public function renderAOUGuideList(string $body, bool $searchGuideText, string $search): Document {
		$searchTerms = explode(' ', $search);

		$dom = new DOMDocument();
		$dom->loadXML($body);

		$sections = $dom->getElementsByTagName('section');
		$blocks = [];
		$count = 0;
		foreach ($sections as $section) {
			$category = $this->getSearchResultCategory($section);

			$guides = $section->getElementsByTagName('guide');
			$list = B::ul();
			$found = false;
			foreach ($guides as $guide) {
				$guideObj = $this->getGuideObject($guide);
				// since aou returns guides that have keywords in the guide body, we filter the results again
				// to only include guides that contain the keywords in the category, name, or description
				if ($searchGuideText || $this->striposarray($category . ' ' . $guideObj->name . ' ' . $guideObj->description, $searchTerms)) {
					$count++;
					$list->addItem(B::p(
						B::cmd("aou {$guideObj->id}", $guideObj->name),
						' - ',
						$guideObj->description,
					));
					$found = true;
				}
			}

			if ($found) {
				if ($blocks !== []) {
					$blocks []= B::pagebreak();
				}
				$blocks []= B::section(title: $category)->add($list);
			}
		}

		$blocks []= B::footer('Powered by ', B::url(self::AOU_HOMEPAGE, 'AO-Universe.com'));

		if ($count > 0) {
			if ($searchGuideText) {
				$title = "All AO-Universe Guides containing '{$search}' ({$count})";
			} else {
				$title = "AO-Universe Guides containing '{$search}' ({$count})";
			}
			return B::window($title)->add(...$blocks)->asDocument();
		}
		if ($searchGuideText) {
			return B::document(B::formatError(
				'Could not find any guides containing: {search}.',
				search: B::kbd($search)
			));
		}
		return B::document(B::formatError(
			'Could not find any guides containing: {search}. '.
				'Try including all results with <strong>!aou all {raw}</strong>.',
			search: B::kbd($search),
			raw: $search
		));
	}

	/** @return list<Content> */
	public function processInput(string $input): array {
		$blocks = [];
		$paragraphLines = [];

		/** @var ?bool $centered */
		$centered = null;
		foreach ($this->processLines($input) as $line) {
			$centered ??= $line[1];
			if ($centered !== $line[1] || $line[0] === []) {
				$this->flushParagraph($blocks, $paragraphLines, $centered);
				if ($line[0] === []) {
					continue;
				}
			}
			if ($centered === null) {
				$centered = $line[1];
			}
			$paragraphLines[] = $line[0];
		}
		$this->flushParagraph($blocks, $paragraphLines, $centered);
		return $blocks;
	}

	/** Convert the BBCode of a single-line piece of an AOU guide into inline content */
	public function processInline(string $input): InlineContent {
		$pieces = [];
		foreach ($this->processLines($input) as $i => $line) {
			if ($i > 0) {
				$pieces []= B::br();
			}
			array_push($pieces, ...$line[0]);
		}
		return B::text(...$pieces);
	}

	/** The AoXML content of an [item], [itemname] or [itemicon] replacement */
	public static function itemContent(string $type, AODBEntry $row): InlineContent {
		return match ($type) {
			'itemicon' => B::item($row->lowid, $row->highid, $row->highql, $row->name, icon: $row->icon, show: ItemShow::Icon),
			'itemname' => B::item($row->lowid, $row->highid, $row->highql, $row->name, icon: $row->icon, show: ItemShow::Text),
			default => B::item($row->lowid, $row->highid, $row->highql, $row->name, icon: $row->icon),
		};
	}

	/** Look an item id up in the item database; a seam for tests */
	protected function itemAt(int $id): ?AODBEntry {
		return $this->itemsController->findById($id);
	}

	private function searchAndGetAOUGuide(string $search, bool $searchGuideText): Document|string {
		$params = [
			'mode' => 'search',
			'search' => $search,
		];
		$client = $this->builder->build();

		$response = $client->request(new Request(
			self::AOU_URL . '&' . http_build_query($params)
		));
		$body = $response->getBody()->buffer();
		if ($response->getStatus() !== 200 || $body === '' || !$this->isValidXML($body)) {
			return 'An error occurred while trying to search the AOU guides.';
		}

		/** @phpstan-var non-empty-string $body */
		return $this->renderAOUGuideList($body, $searchGuideText, $search);
	}

	/** @param iterable<string> $needles */
	private function striposarray(string $haystack, iterable $needles): bool {
		foreach ($needles as $needle) {
			if (stripos($haystack, $needle) === false) {
				return false;
			}
		}
		return true;
	}

	private function getSearchResultCategory(DOMElement $section): string {
		$folders = $section->getElementsByTagName('folder');
		$output = [];
		foreach ($folders as $folder) {
			$output []= $folder->getElementsByTagName('name')->item(0)->nodeValue ?? '-';
		}
		return implode(' - ', array_reverse($output));
	}

	private function getGuideObject(DOMElement $guide): AOUGuide {
		$id = $guide->getElementsByTagName('id')->item(0)?->nodeValue;
		$name = $guide->getElementsByTagName('name')->item(0)?->nodeValue;
		$description = $guide->getElementsByTagName('desc')->item(0)?->nodeValue;
		if (isset($id, $name, $description)) {
			return new AOUGuide(id: (int)$id, name: $name, description: $description);
		}
		throw new UserException('Unable to parse AOU page');
	}

	/** The value of the first element with the given tag name, or null */
	private function nodeValue(DOMElement $element, string $name): ?string {
		return $element->getElementsByTagName($name)->item(0)?->nodeValue;
	}

	/**
	 * Convert the BBCode of an AOU guide into lines of inline content
	 *
	 * @return list<array{0: list<InlineContent>, 1: bool}> The content of every line
	 *                                                      and whether it is centered
	 */
	private function processLines(string $input): array {
		// [size=…] and [color=…] right before [b] open a bold instead, like before
		$input = Safe::pregReplace("/(\[size.+?\])\[b\]/i", '[b]$1', $input);
		$input = Safe::pregReplace("/(\[color.+?\])\[b\]/i", '[b]$1', $input);

		$lines = [];
		$pieces = [];

		/** @var list<array{0: callable(string|InlineContent): InlineContent, 1: string}> */
		$styles = [];
		$centered = false;

		$tokens = Safe::pregSplit("/(\[.+?\])/", $input, -1, true);
		$numTokens = count($tokens);
		for ($i = 0; $i < $numTokens; $i++) {
			$token = $tokens[$i];
			if ($token === '') {
				continue;
			}
			if ($token[0] !== '[') {
				// Text: entities are decoded, every newline starts a new line
				foreach (explode("\n", html_entity_decode($token, \ENT_QUOTES)) as $partNum => $part) {
					if ($partNum > 0) {
						$lines []= [$pieces, $centered];
						$pieces = [];
					}
					if ($part !== '') {
						$pieces []= $this->wrapStyle($styles, $part);
					}
				}
				continue;
			}
			$tag = $this->tagInfo($token);
			if ($tag['closing']) {
				switch ($tag['name']) {
					case 'b':
					case 'i':
					case 'color':
						$this->popStyle($styles, $tag['name']);
						break;
					case 'center':
						// the close ends what is centered: the centered part of the line must
						// be pushed while the flag still says so
						if ($pieces !== []) {
							$lines []= [$pieces, $centered];
							$pieces = [];
						}
						$centered = false;
						break;
					default:
						break;
				}
				continue;
			}
			switch ($tag['name']) {
				case 'br':
				case 'cttr':
					$lines []= [$pieces, $centered];
					$pieces = [];
					break;
				case 'ts_ts':
					$pieces []= $this->wrapStyle($styles, ' + ');
					break;
				case 'ts_ts2':
					$pieces []= $this->wrapStyle($styles, ' = ');
					break;
				case 'cttd':
					$pieces []= $this->wrapStyle($styles, ' | ');
					break;
				case 'b':
					$styles []= [static fn (string|InlineContent $c): InlineContent => B::strong($c), $tag['name']];
					break;
				case 'i':
					$styles []= [static fn (string|InlineContent $c): InlineContent => B::i($c), $tag['name']];
					break;
				case 'color':
					$param = $tag['param'] ?? '';
					$styles []= [
						$param !== '' && $param[0] === '#'
							? static fn (string|InlineContent $c): InlineContent => B::color($param, $c)
							: static fn (string|InlineContent $c): InlineContent => B::style($param, $c),
						$tag['name'],
					];
					break;
				case 'center':
					if ($pieces !== []) {
						$lines []= [$pieces, $centered];
						$pieces = [];
					}
					$centered = true;
					break;
				case 'img':
					$closePos = $this->findClosing($tokens, $i + 1, 'img');
					if ($closePos !== null) {
						$pieces []= $this->wrapStyle($styles, '-image-');
						$i = $closePos;
					}
					break;
				case 'waypoint':
					$closePos = $this->findClosing($tokens, $i + 1, 'waypoint');
					if ($closePos === null || ($tag['param'] ?? '') === '') {
						// not a waypoint tag: like an unknown tag, it is dropped
						break;
					}
					$wp = $this->parseParams($tag['param'] ?? '');
					if (!isset($wp['x'], $wp['y'], $wp['pf'])
						|| !is_numeric($wp['x']) || !is_numeric($wp['y']) || !is_numeric($wp['pf'])) {
						// not a real waypoint: like before, only the label text stays
						break;
					}
					$label = $this->collectText($tokens, $i + 1, $closePos);
					$pieces []= $this->wrapStyle($styles, B::waypoint(
						x: (int)round((float)$wp['x']),
						y: (int)round((float)$wp['y']),
						pf: (int)$wp['pf'],
						label: B::text(...array_merge($label, [' (' . $wp['x'] . 'x' . $wp['y'] . ')'])),
					));
					$i = $closePos;
					break;
				case 'url':
				case 'localurl':
					$closePos = $this->findClosing($tokens, $i + 1, 'url', 'localurl');
					if ($closePos === null || ($tag['param'] ?? '') === '') {
						break;
					}
					$label = implode('', $this->collectText($tokens, $i + 1, $closePos));
					if (count($idArray = Safe::pregMatch('/pid=(\d+)/', $tag['param'] ?? ''))) {
						$pieces []= $this->wrapStyle($styles, B::cmd("aou {$idArray[1]}", $label));
					} else {
						$pieces []= $this->wrapStyle($styles, B::url(
							$tag['param'] ?? '',
							B::text($label)
						));
					}
					$i = $closePos;
					break;
				case 'item':
				case 'itemname':
				case 'itemicon':
					// The id is the digits directly after the tag, with the closing tag right after them
					$next = $tokens[$i + 1] ?? '';
					$close = $tokens[$i + 2] ?? '';
					if (ctype_digit($next) && $this->isItemFamily($close)) {
						$id = (int)$next;
						$row = $this->itemAt($id);
						$pieces []= $this->wrapStyle($styles, $row !== null
							? self::itemContent($tag['name'], $row)
							: (string)$id);
						$i += 2;
					}
					break;
				default:
					// [size=…] and tags of the BBCode that don't map to markup are dropped, like before
					break;
			}
		}
		$lines []= [$pieces, $centered];
		return $lines;
	}

	/**
	 * Collect the text between two tokens of the input, tags of the label dropped
	 *
	 * @param list<string> $tokens
	 *
	 * @return list<string>
	 */
	private function collectText(array $tokens, int $from, int $to): array {
		$pieces = [];
		for ($j = $from; $j < $to; $j++) {
			$token = $tokens[$j];
			if ($token === '' || $token[0] === '[') {
				continue;
			}
			$pieces []= html_entity_decode($token, \ENT_QUOTES);
		}
		return $pieces;
	}

	/**
	 * Find the token that closes the tag, or null when there is none
	 *
	 * @param list<string> $tokens
	 */
	private function findClosing(array $tokens, int $from, string ...$names): ?int {
		for ($j = $from, $n = count($tokens); $j < $n; $j++) {
			$token = $tokens[$j];
			if ($token === '' || $token[0] !== '[') {
				continue;
			}
			$tag = $this->tagInfo($token);
			if ($tag['closing'] && in_array($tag['name'], $names, true)) {
				return $j;
			}
		}
		return null;
	}

	/** Is this token a closing [item-], [itemname-] or [itemicon] tag? */
	private function isItemFamily(string $rawTag): bool {
		if ($rawTag === '' || $rawTag[0] !== '[') {
			return false;
		}
		$tag = $this->tagInfo($rawTag);
		return $tag['closing'] && in_array($tag['name'], ['item', 'itemname', 'itemicon'], true);
	}

	/**
	 * The name and parameter of a tag token, e.g. "color", "#FF0000"
	 *
	 * The name ends at the first space ([waypoint x=… pf=…]) or at the first equals
	 * sign ([color=#FF0000]); everything after it is the parameter.
	 *
	 * @return array{name: string, param: ?string, closing: bool}
	 */
	private function tagInfo(string $rawTag): array {
		$inner = substr($rawTag, 1, -1);
		$closing = str_starts_with($inner, '/');
		$inner = ltrim($inner, '/');
		$spacePos = strpos($inner, ' ');
		$cut = $spacePos === false ? strpos($inner, '=') : $spacePos;
		if ($cut === false) {
			return ['name' => strtolower($inner), 'param' => null, 'closing' => $closing];
		}
		return [
			'name' => strtolower(substr($inner, 0, $cut)),
			'param' => substr($inner, $cut + 1),
			'closing' => $closing,
		];
	}

	/**
	 * Parse the "name=value" parameters of a tag into an associative array
	 *
	 * @return array<string,string>
	 */
	private function parseParams(string $params): array {
		$pairs = [];
		foreach (explode(' ', $params) as $param) {
			$equalPos = strpos($param, '=');
			if ($equalPos === false) {
				continue;
			}
			$pairs[substr($param, 0, $equalPos)] = substr($param, $equalPos + 1);
		}
		return $pairs;
	}

	/**
	 * Remove the most recent style with the given name from the open styles
	 *
	 * @param list<array{0: callable(string|InlineContent): InlineContent, 1: string}> $styles
	 */
	private function popStyle(array &$styles, string $name): void {
		for ($i = count($styles) - 1; $i >= 0; $i--) {
			if ($styles[$i][1] === $name) {
				array_splice($styles, $i, 1);
				return;
			}
		}
	}

	/**
	 * Wrap a piece of inline content in the currently open styles
	 *
	 * @param list<array{0: callable(string|InlineContent): InlineContent, 1: string}> $styles
	 */
	private function wrapStyle(array $styles, string|InlineContent $piece): InlineContent {
		foreach (array_reverse($styles) as $style) {
			$piece = $style[0]($piece);
		}
		return is_string($piece) ? B::text($piece) : $piece;
	}

	/**
	 * Turn the consecutive lines of a paragraph into one block
	 *
	 * @param list<Content>             $blocks
	 * @param list<list<InlineContent>> $lines
	 */
	private function flushParagraph(array &$blocks, array &$lines, ?bool &$centered): void {
		if ($lines === []) {
			return;
		}
		$pieces = [];
		foreach ($lines as $i => $linePieces) {
			if ($i > 0) {
				$pieces []= B::br();
			}
			array_push($pieces, ...$linePieces);
		}
		$paragraph = B::p(...$pieces);
		$blocks []= $centered === true ? B::center($paragraph) : $paragraph;
		$lines = [];
		$centered = null;
	}
}
