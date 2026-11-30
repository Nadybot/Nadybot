<?php declare(strict_types=1);

namespace Nadybot\Core;

use AO\Markup\{Build as B, Content, Document};
use AO\Markup\Context\{ArrayPlaceholderProvider, LinkResolver, PlaceholderProvider, RenderContext, TemplateLinkResolver};
use AO\Markup\Export\{
	AnsiExporter,
	AomlExporter,
	BbmlExporter,
	DiscordExporter,
	HtmlExporter,
};
use AO\Markup\Import\BbmlImporter;
use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Transform\Paginator;
use AO\Markup\Widget\WidgetRegistry;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\Config\BotConfig;
use Nadybot\Core\{Markup\SettingTheme, Modules\COLORS\ColorsController};
use Psr\Log\LoggerInterface;

/**
 * Render messages, no matter if BBML strings or AO Markup documents, for different targets
 *
 * Strings are read as BBML into a document at the sink that renders them; content and
 * documents travel unchanged. This is the one service that knows about Nadybot's settings,
 * so exporters stay target-specific and markup-independent of the bot.
 */
#[NCA\Instance]
final class Markup {
	/** The widgets modules can extend with #[AsWidget] */
	public WidgetRegistry $widgetRegistry;
	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private ColorsController $colors;

	public function __construct() {
		$this->widgetRegistry = WidgetRegistry::withBuiltins();
	}

	/** Make the builder report its warnings to the bot's log */
	#[NCA\Setup]
	public function setup(): void {
		B::setLogger($this->logger);
	}

	/**
	 * One message as a document: a string is BBML and is imported,
	 * content is built and wrapped, a document is already one
	 */
	public function document(string|Content|Document $message): Document {
		if ($message instanceof Document) {
			return $message;
		}
		if ($message instanceof Content) {
			return B::document($message);
		}
		return $this->importer()->import($message);
	}

	/** Parse AoXML into a document */
	public function parse(string $aoxml): Document {
		return (new AoXmlParser($this->widgetRegistry, $this->logger))->parse($aoxml);
	}

	/**
	 * One message as one or more AOML pages, ready to be sent to the game client
	 *
	 * Messages that do not fit on one page are split at their `<pagebreak/>` hints, or
	 * between blocks, into pages of the size of the `max_blob_size` setting.
	 *
	 * @param string|Content|Document $message      The message to export
	 * @param bool                    $renderColors Set to `false` to remove colours
	 *                                              from the exported pages
	 *
	 * @return list<string>
	 */
	public function aoml(string|Content|Document $message, bool $renderColors=true): array {
		// if (is_string($message)) {
		// 	echo($message);
		// }
		$pageSize = $this->settingManager->getInt('max_blob_size') ?? 0;
		if ($pageSize <= 0) {
			return [$this->aomlUnpaginated($message, renderColors: $renderColors)];
		}
		$exporter = new AomlExporter();
		$document = $this->document($message);
		// $aoXML = (new \AO\Markup\Export\AoXmlSerializer())->export($document, new RenderContext(new ArrayPlaceholderProvider([])));
		// echo($aoXML . "\n");
		$context = $this->context(colorless: !$renderColors);
		$paginator = new Paginator();
		return array_map(
			static fn (Document $page): string => $exporter->export($page, $context),
			$paginator->paginate($document, $exporter, $context, $pageSize)
		);
	}

	/**
	 * One message as a single AOML string, no matter how long it is
	 *
	 * Use this to inspect a message, e.g. its size; the game client
	 * needs the pages of aoml() instead.
	 *
	 * @param string|Content|Document $message      The message to export
	 * @param bool                    $renderColors Set to `false` to remove colours
	 */
	public function aomlUnpaginated(string|Content|Document $message, bool $renderColors=true): string {
		return (new AomlExporter())->export(
			$this->document($message),
			$this->context(colorless: !$renderColors)
		);
	}

	/**
	 * One message as BBML: markup keeps its names, so the receiving bot applies its own theme
	 *
	 * @param string|Content|Document $message The message to export
	 *
	 * @return list<string>
	 */
	public function bbml(string|Content|Document $message): array {
		return [
			(new BbmlExporter())->export($this->document($message), $this->context()),
		];
	}

	/**
	 * One message as ANSI, e.g. for the console
	 *
	 * @param string|Content|Document $message The message to export
	 * @param null|LinkResolver       $links   Where to link items and nanos to,
	 *                                         or `null` for the default item database
	 */
	public function ansi(string|Content|Document $message, ?LinkResolver $links=null): string {
		return (new AnsiExporter(blackBackground: true))->export($this->document($message), $this->context($links));
	}

	/** One message as HTML */
	public function html(string|Content|Document $message): string {
		return (new HtmlExporter())->export($this->document($message), $this->context());
	}

	/**
	 * One message as Discord messages: JSON objects with `content`, `embeds` and `components`
	 *
	 * @param string|Content|Document $message The message to export
	 * @param null|LinkResolver       $links   Where to link items and nanos to,
	 *                                         or `null` for the default item database
	 *
	 * @return list<array<string,mixed>>
	 */
	public function discord(string|Content|Document $message, ?LinkResolver $links=null): array {
		return (new DiscordExporter())->toMessages($this->document($message), $this->context($links));
	}

	/**
	 * The render context for the bot: its placeholders, colours and link resolver
	 *
	 * @param null|LinkResolver $links     Where to link items and nanos to,
	 *                                     or `null` for the default item database
	 * @param bool              $colorless Set to `true` to render named styles without a colour
	 */
	public function context(?LinkResolver $links=null, bool $colorless=false): RenderContext {
		return new RenderContext(
			placeholders: new ArrayPlaceholderProvider([
				PlaceholderProvider::MY_NAME => $this->config->main->character,
				PlaceholderProvider::MY_GUILD => $this->config->general->orgName,
				PlaceholderProvider::SYMBOL => $this->settingManager->getString('symbol') ?? '!',
			]),
			theme: new SettingTheme($this->colors, colorless: $colorless),
			links: $links ?? new TemplateLinkResolver(),
			logger: $this->logger,
		);
	}

	/** The importer that reads the BBML strings of the modules */
	private function importer(): BbmlImporter {
		return new BbmlImporter(
			logger: $this->logger,
			botName: $this->config->main->character,
			symbol: $this->settingManager->getString('symbol') ?? '!',
			detectLists: true,
			detectTables: true,
		);
	}
}
