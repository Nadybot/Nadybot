<?php declare(strict_types=1);

namespace Nadybot\Core;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, DefaultTimeFormatter, LinkResolver, PlaceholderProvider, RenderContext, TemplateLinkResolver};
use AO\Markup\Export\{
	AnsiExporter,
	AoXmlSerializer,
	AomlExporter,
	BaseExporter,
	BbmlExporter,
	DiscordExporter,
	HtmlExporter,
	NativeRenderer,
	PlainExporter,
};
use AO\Markup\Import\{BbmlImporter, Fidelity};
use AO\Markup\Metric\AoFontMetric;
use AO\Markup\Node\{Fragment, Paragraph, Preformatted, StyleName};
use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Transform\{EmojiResolver, Paginator, WebImageResolver, WidgetExpander};
use AO\Markup\Widget\{AsWidget, Widget, WidgetRegistry};
use DateTimeZone;
use Nadybot\Core\{
	Markup\AsNativeRenderer,
	Markup\BotBinder,
	Markup\CommandSymbol,
	Markup\MessageStyles,
	Markup\NativeRendererFormat,
	Markup\ParserWarnings,
	Markup\PlaceholderLinkResolver,
	Markup\SettingTheme,
	Markup\WebBinder,
	Modules\COLORS\ColorsController,
	Modules\SYSTEM\StyleColors,
	Routing\RoutableMessage,
	Types\Dimension,
	Types\TemplateFormat,
};
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\Config\BotConfig;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use SplObjectStorage;
use Throwable;

/**
 * Render messages, no matter if BBML strings or AO Markup documents, for different targets
 *
 * Strings are read as BBML into a document at the sink that renders them; content and
 * documents travel unchanged. This is the one service that knows about Nadybot's settings,
 * so exporters stay target-specific and markup-independent of the bot.
 */
#[NCA\Instance]
final class Markup {
	/** Where items link to in HTML, like the web UI */
	public const string HTML_ITEM_WEBSITE = 'https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}';

	/** Where the icons of items come from on targets that show images from URLs, like the web UI */
	#[NCA\Setting\Template(
		format: TemplateFormat::Text,
		exampleValues: ['icon' => 41_157],
		options: [
			'auno' => 'https://u2.auno.org/res/aoicons/{icon}.gif',
			'aogalaxy' => 'https://icons.aogalaxy.com/{icon}.png',
			'tinkeritems' => 'https://cdn.tinkeringidiot.com/aoicons/{icon}.png',
		]
	)]
	public string $iconWebsite = 'https://icons.aogalaxy.com/{icon}.png'; // auno.org lacks many icons

	/** The widgets modules can extend with #[AsWidget] */
	public WidgetRegistry $widgetRegistry;

	/**
	 * The symbol of commands that are sent as a tell, like all links do,
	 * or `null` if it is the one from the `symbol` setting
	 */
	public ?string $tellSymbol = null;

	/**
	 * The native renderers of one export format, by widget class
	 *
	 * The SplObjectStorage is the outer level, holding one map per
	 * NativeRendererFormat; object keys, strong references.
	 *
	 * @var SplObjectStorage<NativeRendererFormat,array<class-string<Widget>,NativeRenderer<Widget>>>
	 */
	private SplObjectStorage $nativeRenderers;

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
		$this->nativeRenderers = new SplObjectStorage();
	}

	/** Make the builder report its warnings to the bot's log */
	#[NCA\Setup]
	public function setup(): void {
		B::setLogger($this->logger);
		$this->autoRegisterWidgets();
		$this->autoRegisterNativeRenderers();
	}

	/**
	 * One message as a document: a string is BBML and is imported,
	 * content is built and wrapped, a document is already one
	 */
	public function document(string|Content $message): Document {
		if ($message instanceof Document) {
			return $message;
		}
		if ($message instanceof Content) {
			return B::document($message);
		}
		return $this->importBbml($message);
	}

	/**
	 * A message as a document that shows commands with the given symbol
	 *
	 * Whatever is shown gets fixed here: showing the result with another symbol changes nothing.
	 *
	 * @param null|string $symbol The symbol of the channel where the message is
	 *                            shown, or `null` for the default symbol
	 */
	public function shown(string|Content $message, ?string $symbol=null): Document {
		return (new CommandSymbol($symbol ?? $this->defaultSymbol()))
			->transform($this->document($message), $this->context());
	}

	/**
	 * Import BBML that Nadybot wrote, with the configured fidelity
	 *
	 * This is for Nadybot's own strings, and for the ones other Nadybots relay.
	 */
	public function importBbml(string $bbml): Document {
		return $this->importer(fidelity: $this->bbmlFidelity(), literal: false)->import($bbml);
	}

	/**
	 * Import a message that someone else rendered, so it looks exactly as it came in
	 *
	 * This is for everything external: game chat, tradebots, Highnet and the
	 * relays of other bots. Their popups are imported as literal windows, which
	 * are neither decorated nor split into pages again.
	 */
	public function importExternal(string $aoml): Document {
		return $this->importer(fidelity: Fidelity::Exact, literal: true)->import($aoml);
	}

	/**
	 * Import a message that another Nadybot relayed as BBML
	 *
	 * Other Nadybots usually send BBML, but they also relay what they got
	 * from others. Popups that are already rendered start with their colour
	 * and are imported as external messages. A <header> after the colour means
	 * BBML: the popup is imported as our own, so it is split to our page size.
	 */
	public function importRelayed(string $bbml): Document {
		if (Safe::pregMatches("/<a href=[\"']text:\/\/<font color=[^>]*>(?!<header>)/s", $bbml)) {
			return $this->importExternal($bbml);
		}
		return $this->importBbml($bbml);
	}

	/**
	 * Create a message to route from a BBML string, inline content or a document
	 *
	 * Strings are imported as Nadybot's own BBML; use importExternal() first
	 * for messages that someone else rendered.
	 */
	public function routableMessage(string|Content $message): RoutableMessage {
		return new RoutableMessage(is_string($message) ? $this->importBbml($message) : $message);
	}

	/**
	 * Import a BBML snippet as inline content, e.g. a description to put on a line
	 *
	 * @return null|InlineContent The content, or `null` if the snippet is more than
	 *                            one line of text or has popups
	 */
	public function inlineBbml(string $bbml): ?InlineContent {
		return self::inline($this->importBbml($bbml));
	}

	/** Parse AoXML into a document */
	public function parse(string $aoxml): Document {
		return (new AoXmlParser($this->widgetRegistry, $this->logger))->parse($aoxml);
	}

	/**
	 * Parse AoXML that may be broken, e.g. because it was changed as text
	 *
	 * @return ?Document The document, or null if the parser had to repair anything
	 */
	public function parseValid(string $aoxml): ?Document {
		$problems = new ParserWarnings();
		$document = (new AoXmlParser($this->widgetRegistry, $problems))->parse($aoxml);
		return count($problems->warnings) ? null : $document;
	}

	/**
	 * One message as the AoXML that route filters see and change
	 *
	 * Unlike in aoxml(), widgets are replaced by what they look like, so a filter
	 * finds the text of a time or a duration. The styles keep their names.
	 */
	public function filterText(string|Content $message): string {
		$context = $this->context();
		$document = (new WidgetExpander(new AoFontMetric()))->transform($this->document($message), $context);
		return trim((new AoXmlSerializer())->export($document, $context));
	}

	/**
	 * Parse an AoXML snippet as inline content, e.g. a description to put on a line
	 *
	 * @return null|InlineContent The content, or `null` if the snippet is more than
	 *                            one paragraph or has popups
	 */
	public function inlineAoXml(string $aoxml): ?InlineContent {
		return self::inline($this->parse($aoxml));
	}

	/**
	 * One message as one or more AOML pages, ready to be sent to the game client
	 *
	 * Messages that do not fit on one page are split at their `<pagebreak/>` hints, or
	 * between blocks, into pages of the size of the `max_blob_size` setting.
	 *
	 * @param string|Content $message      The message to export
	 * @param bool           $renderColors Set to `false` to remove colours
	 *                                     from the exported pages
	 * @param null|int       $maxPageSize  Never make pages larger than this, even if
	 *                                     the setting allows it
	 *
	 * @return list<string>
	 */
	public function aoml(string|Content $message, bool $renderColors=true, ?int $maxPageSize=null): array {
		$pageSize = $this->pageSize($maxPageSize);
		if ($pageSize <= 0) {
			return [$this->aomlUnpaginated($message, renderColors: $renderColors)];
		}
		$exporter = $this->aomlExporter();
		$document = $this->styled($message);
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
	 * @param string|Content $message      The message to export
	 * @param bool           $renderColors Set to `false` to remove colours
	 */
	public function aomlUnpaginated(string|Content $message, bool $renderColors=true): string {
		return $this->aomlExporter()->export(
			$this->styled($message),
			$this->context(colorless: !$renderColors)
		);
	}

	/**
	 * One message as BBML: markup keeps its names, so the receiving bot applies its theme
	 *
	 * @param string|Content $message The message to export
	 *
	 * @return list<string>
	 */
	public function bbml(string|Content $message): array {
		return [
			(new BbmlExporter())->export($this->styled($message), $this->context()),
		];
	}

	/**
	 * One message as one or more BBML pages, for bots that apply their own theme
	 *
	 * Messages are split like in aoml().
	 *
	 * @param string|Content $message     The message to export
	 * @param null|int       $maxPageSize Never make pages larger than this, even if
	 *                                    the setting allows it
	 *
	 * @return list<string>
	 */
	public function bbmlPages(string|Content $message, ?int $maxPageSize=null): array {
		$pageSize = $this->pageSize($maxPageSize);
		if ($pageSize <= 0) {
			return $this->bbml($message);
		}
		$exporter = new BbmlExporter();
		$context = $this->context();
		return array_map(
			static fn (Document $page): string => $exporter->export($page, $context),
			(new Paginator())->paginate($this->styled($message), $exporter, $context, $pageSize)
		);
	}

	/**
	 * One message as AoXML: the lossless, target-less tree form of the message
	 *
	 * Strings are read as BBML, like they are at the sink; content and documents
	 * stay as they are. Use this for relays to other AoXML bots and for tests.
	 */
	public function aoxml(string|Content $message): string {
		return trim((new AoXmlSerializer())->export($this->styled($message), $this->context()));
	}

	/**
	 * One message as AoXML for other bots
	 *
	 * Unlike in aoxml(), commands and the name of the bot are those of this bot,
	 * no matter who shows the message, and the receiver styles errors on its own.
	 * Images from the web are links: other bots don't show those of a relay.
	 */
	public function relayAoXml(string|Content $message): string {
		$context = $this->context();
		return trim((new AoXmlSerializer())->export(
			(new WebImageResolver())->transform(
				(new BotBinder())->transform($this->shown($message), $context),
				$context
			),
			$context
		));
	}

	/**
	 * One message as AoXML for the web UI and other users of the API
	 *
	 * It only has core elements: widgets and placeholders are replaced by what they look
	 * like, and links of commands have a label. The result is well-formed XML once it is
	 * put in a root element, so any XML parser can read it.
	 */
	public function webAoXml(string|Content $message): string {
		$context = $this->context();
		$aoxml = trim((new AoXmlSerializer())->export(
			(new WebBinder())->transform($this->styled($message), $context),
			$context
		));
		// XML does not allow these characters, not even escaped
		return Safe::pregReplace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $aoxml);
	}

	/** The colours of the settings for the web UI, all other styles have colours of its own */
	public function webColors(): StyleColors {
		$theme = $this->context()->theme;
		$color = static fn (StyleName $style): string => $theme->colorOf($style) ?? $theme->windowColor();
		return new StyleColors(
			on: $color(StyleName::On),
			off: $color(StyleName::Off),
			neutral: $color(StyleName::Neutral),
			omni: $color(StyleName::Omni),
			clan: $color(StyleName::Clan),
			unknown: $color(StyleName::Unknown),
		);
	}

	/**
	 * One message as ANSI, e.g. for the console
	 *
	 * @param string|Content    $message         The message to export
	 * @param null|LinkResolver $links           Where to link items and nanos to,
	 *                                           or `null` for the default item database
	 * @param bool              $colors          Set to `false` for no colours at all
	 * @param bool              $blackBackground Set to `false` to keep the terminal's background
	 * @param bool              $consoleLayout   Set to `true` to lay out windows like Nadybot's
	 *                                           console always did: after a separator line,
	 *                                           indented, and with a divider between them
	 */
	public function ansi(
		string|Content $message,
		?LinkResolver $links=null,
		bool $colors=true,
		bool $blackBackground=true,
		bool $consoleLayout=false,
	): string {
		$exporter = new AnsiExporter(
			colors: $colors,
			blackBackground: $blackBackground,
			windowSeparator: $consoleLayout,
			windowIndent: $consoleLayout ? ' ' : '',
			windowDivider: $consoleLayout ? str_repeat('-', 75) : null,
		);
		return $exporter->export($this->styled($message), $this->context($links));
	}

	/** One message as HTML */
	public function html(string|Content $message): string {
		$links = new PlaceholderLinkResolver(self::HTML_ITEM_WEBSITE, $this->iconWebsite);
		return $this->htmlExporter()->export($this->styled($message), $this->context($links));
	}

	/**
	 * One message as Discord messages: JSON objects with `content`, `embeds` and `components`
	 *
	 * @param string|Content    $message The message to export
	 * @param null|LinkResolver $links   Where to link items and nanos to,
	 *                                   or `null` for the default item database
	 *
	 * @return list<array<string,mixed>>
	 */
	public function discord(string|Content $message, ?LinkResolver $links=null): array {
		return $this->discordExporter()->toMessages($this->styled($message), $this->context($links));
	}

	/**
	 * Register a native renderer for one widget in one export format
	 *
	 * The renderer's render() is called where the widget would be rendered, and
	 * its result is the output of that exporter at that position (e.g. Markdown
	 * for Discord). Renderers are shared across all messages, so render() must
	 * keep no per-message state. Registering a renderer for a widget that
	 * already has one in this format warns and the newer renderer wins.
	 *
	 * @param NativeRenderer<Widget> $renderer The renderer, bound to its widget class by getWidgetClass()
	 * @param NativeRendererFormat   $format   The export format: Discord, Html
	 */
	public function registerNativeRenderer(NativeRenderer $renderer, NativeRendererFormat $format): void {
		/** @var array<class-string<Widget>,NativeRenderer<Widget>> $byWidget */
		$byWidget = [];
		if (isset($this->nativeRenderers[$format])) {
			$byWidget = $this->nativeRenderers[$format];
		}
		$existing = $byWidget[$renderer->getWidgetClass()] ?? null;
		if (isset($existing) && $existing !== $renderer) {
			$this->logger->warning(
				'The native renderer for {format} of {class} overwrites the one of {existing}.',
				[
					'class' => $renderer::class,
					'format' => $format->name,
					'existing' => $existing::class,
				]
			);
		}
		$byWidget[$renderer->getWidgetClass()] = $renderer;
		$this->nativeRenderers[$format] = $byWidget;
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
				PlaceholderProvider::SYMBOL => $this->tellSymbol ?? $this->defaultSymbol(),
			]),
			theme: new SettingTheme($this->colors, colorless: $colorless),
			links: $links ?? new TemplateLinkResolver(),
			logger: $this->logger,
			time: self::timeFormatter(),
		);
	}

	/**
	 * A message as an error: inline content and BBML strings become <error>
	 *
	 * Documents cannot be put in an inline style, so they are returned as they are.
	 */
	public function error(string|Content $message): Content {
		$inline = is_string($message) ? ($this->inlineBbml($message) ?? null) : $message;
		if (!($inline instanceof InlineContent)) {
			return $this->document($message);
		}
		return B::error($inline);
	}

	/**
	 * Fill the placeholders of a template setting
	 *
	 * The syntax is the one of Text::renderPlaceholders(): {name}, and {?name:…}
	 * or {!name:…} for parts that are only shown if a placeholder is set or not.
	 * A string value is text, content is markup; null means "not set". The values
	 * are never parsed, so they need no escaping.
	 *
	 * @param array<string,null|string|int|float|InlineContent> $tokens The placeholders by name
	 */
	public function renderTemplate(string $template, TemplateFormat $format, array $tokens): InlineContent {
		if ($format === TemplateFormat::Text) {
			return B::text(Text::renderPlaceholders($template, array_map(
				fn (null|string|int|float|InlineContent $value): null|string|int => match (true) {
					$value instanceof InlineContent => $this->plain($value),
					is_float($value) => (string)$value,
					default => $value,
				},
				$tokens
			)));
		}

		// Every placeholder becomes a slot of B::format(); slot names may only contain [A-Za-z0-9_]
		$slots = [];
		$references = [];
		foreach ($tokens as $name => $value) {
			if (!isset($value)) {
				continue;
			}
			$slot = 's' . count($slots);
			$slots[$slot] = $value;
			$references[$name] = '{' . $slot . '}';
		}
		$filled = Text::renderPlaceholders($template, $references);

		// Only pass the slots that are left: B::format() warns about the others
		$used = Safe::pregMatchAll('/\{(s\d+)\}/', $filled)[1] ?? [];
		return B::format($filled, ...array_intersect_key($slots, array_flip($used)));
	}

	/** The text of a message, without any formatting */
	public function plain(string|Content $message): string {
		return trim((new PlainExporter())->export($this->shown($message), $this->context()));
	}

	/** The text of a message for places where the game cannot show emojis, e.g. the title of a window */
	public function plainWithoutEmoji(string|Content $message): string {
		return $this->plain((new EmojiResolver(false))->transform($this->document($message), $this->context()));
	}

	/**
	 * Add every declared AoXML widget of the core and all modules to the registry
	 *
	 * The core and the modules provide widgets by having a class implement
	 * `AO\Markup\Widget\Widget` with an `#[AsWidget]` attribute, like setting
	 * handlers provide `SettingHandler`s. No registration needed. A name
	 * collision warns and the later class wins.
	 */
	private function autoRegisterWidgets(): void {
		foreach (get_declared_classes() as $class) {
			if (!is_subclass_of($class, Widget::class)) {
				continue;
			}
			$reflection = new ReflectionClass($class);
			if (!$reflection->isInstantiable()) {
				continue;
			}
			$widgetAttrs = $reflection->getAttributes(AsWidget::class);
			if (count($widgetAttrs) === 0) {
				continue;
			}

			/** @var AsWidget */
			$widgetAttr = $widgetAttrs[0]->newInstance();
			$existing = $this->widgetRegistry->get($widgetAttr->name);
			if (isset($existing) && $existing !== $class) {
				$this->logger->warning(
					'The widget <{name}> of <{class}> overwrites the one of <{existing}>.',
					[
						'name' => $widgetAttr->name,
						'class' => $class,
						'existing' => $existing,
					]
				);
			}
			$this->widgetRegistry->register($class);
		}
	}

	/**
	 * Add every declared native renderer of the core and all modules to the registry
	 *
	 * Like widgets, renderers are provided by having a class implement
	 * `AO\Markup\Export\NativeRenderer` with an `#[AsNativeRenderer]` attribute;
	 * no registration needed. The attribute carries the export format, the widget
	 * class comes from getWidgetClass(). A collision warns and the later class
	 * wins. A renderer class whose constructor needs parameters cannot be
	 * auto-registered and warns.
	 */
	private function autoRegisterNativeRenderers(): void {
		foreach (get_declared_classes() as $class) {
			if (!is_subclass_of($class, NativeRenderer::class)) {
				continue;
			}
			$reflection = new ReflectionClass($class);
			if (!$reflection->isInstantiable()) {
				continue;
			}
			$rendererAttrs = $reflection->getAttributes(AsNativeRenderer::class);
			if (count($rendererAttrs) === 0) {
				continue;
			}

			/** @var AsNativeRenderer */
			$rendererAttr = $rendererAttrs[0]->newInstance();
			$constructor = $reflection->getConstructor();
			if (isset($constructor) && $constructor->getNumberOfRequiredParameters() > 0) {
				$this->logger->warning(
					'The native renderer {class} needs constructor arguments and cannot be auto-registered.',
					[
						'class' => $class,
					]
				);
				continue;
			}

			try {
				/** @var NativeRenderer<Widget> */
				$renderer = $reflection->newInstance();
			} catch (Throwable $e) {
				$this->logger->warning(
					'The native renderer {class} cannot be created: {error}',
					[
						'class' => $class,
						'error' => $e->getMessage(),
						'exception' => $e,
					]
				);
				continue;
			}
			$this->registerNativeRenderer($renderer, $rendererAttr->format);
		}
	}

	/**
	 * Show dates and times in the bot's time zone, like Util::date() does
	 *
	 * The bot sets PHP's default time zone from its timezone setting.
	 */
	private static function timeFormatter(): DefaultTimeFormatter {
		return new DefaultTimeFormatter(
			timezone: new DateTimeZone(date_default_timezone_get()),
			dateTimeFormat: Util::DATETIME,
			dateFormat: Util::DATE,
			timeFormat: 'H:i T',
		);
	}

	/** The only paragraph of a document as inline content, or null if it is more */
	private static function inline(Document $document): ?InlineContent {
		$first = $document->body->children[0] ?? null;
		if (count($document->body->children) !== 1
			|| count($document->windows) > 0
			|| !($first instanceof Paragraph || $first instanceof Preformatted)
		) {
			return null;
		}
		return new Fragment(...$first->children);
	}

	/** The message with <error> and <success> in the formats of the settings */
	private function styled(string|Content $message): Document {
		return (new MessageStyles(
			errorFormat: $this->colors->errorFormat,
			successFormat: $this->colors->successFormat,
		))->transform($this->shown($message), $this->context());
	}

	/** The prefix of commands, unless a permission set mapping says otherwise */
	private function defaultSymbol(): string {
		return $this->settingManager->getString('symbol') ?? '!';
	}

	/** The size of a page in bytes, or 0 for no limit */
	private function pageSize(?int $maxPageSize): int {
		$pageSize = max(0, $this->settingManager->getInt('max_blob_size') ?? 0);
		if (!isset($maxPageSize)) {
			return $pageSize;
		}
		return ($pageSize === 0) ? $maxPageSize : min($pageSize, $maxPageSize);
	}

	/** The AOML exporter for the bot's dimension: only Lost Eden can show emojis */
	private function aomlExporter(): AomlExporter {
		return new AomlExporter(emoji: $this->config->main->dimension === Dimension::LostEden->value);
	}

	/** The Discord exporter with the native renderers registered for Discord */
	private function discordExporter(): DiscordExporter {
		$exporter = new DiscordExporter();
		$this->addNativeRenderers($exporter, NativeRendererFormat::Discord);
		return $exporter;
	}

	/** The HTML exporter with the native renderers registered for Html */
	private function htmlExporter(): HtmlExporter {
		$exporter = new HtmlExporter();
		$this->addNativeRenderers($exporter, NativeRendererFormat::Html);
		return $exporter;
	}

	/** Add the native renderers registered for $format to a freshly built exporter */
	private function addNativeRenderers(BaseExporter $exporter, NativeRendererFormat $format): void {
		if (!isset($this->nativeRenderers[$format])) {
			return;
		}
		foreach ($this->nativeRenderers[$format] as $renderer) {
			$exporter->addNativeRenderer($renderer);
		}
	}

	/** The fidelity to import Nadybot's own BBML with, from the `markup_bbml_fidelity` setting */
	private function bbmlFidelity(): Fidelity {
		return ($this->settingManager->getString('markup_bbml_fidelity') === 'structured')
			? Fidelity::Structured
			: Fidelity::Exact;
	}

	/** The importer for BBML and AOML strings */
	private function importer(Fidelity $fidelity, bool $literal): BbmlImporter {
		$detectStructure = $this->settingManager->getBool('markup_detect_structure') ?? true;
		return new BbmlImporter(
			logger: $this->logger,
			botName: $this->config->main->character,
			symbol: $this->tellSymbol ?? $this->defaultSymbol(),
			detectTables: $detectStructure,
			detectLists: $detectStructure,
			fidelity: $fidelity,
			literal: $literal,
		);
	}
}
