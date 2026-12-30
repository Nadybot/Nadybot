<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

use Amp\Http\Client\{HttpClientBuilder, Request};
use AO\Markup\{Build as B, Content, Document};
use DateInterval;
use DOMDocument;
use DOMElement;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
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
	public const string AOU_HOMEPAGE = AOUConverter::HOMEPAGE;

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
			// Name and icon of the items, for those we don't know
			'fullitem' => 'true',
		];

		$cacheKey = "full-{$guideId}";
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
				return;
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

		$converter = new AOUConverter($this->itemAt(...));

		$blocks = [
			B::p(B::url(
				$this->nodeValue($dom, 'url') ?? self::AOU_HOMEPAGE . "/guides/{$guideId}",
				'Guide on AO-Universe'
			)),
			B::dl()
				->addField('Updated', $this->nodeValue($content, 'update') ?? '-')
				->addField('Profession', $this->nodeValue($content, 'class') ?? '-')
				->addField('Faction', $this->nodeValue($content, 'faction') ?? '-')
				->addField('Level', $this->nodeValue($content, 'level') ?? '-')
				->addField('Author', $converter->convertInline($this->nodeValue($content, 'author') ?? '-')),
		];
		$text = $this->nodeValue($content, 'text') ?? 'No content';
		array_push($blocks, ...$converter->convert($text));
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

	/** Look an item id up in the item database; a seam for tests */
	protected function itemAt(int $id): ?AODBEntry {
		return $this->itemsController->findById($id);
	}

	private function searchAndGetAOUGuide(string $search, bool $searchGuideText): Content {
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
			return B::error('An error occurred while trying to search the AOU guides.');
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
	private function nodeValue(DOMDocument|DOMElement $element, string $name): ?string {
		return $element->getElementsByTagName($name)->item(0)?->nodeValue;
	}
}
