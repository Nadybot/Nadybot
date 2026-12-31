<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\RenderContext;
use AO\Markup\Export\{ContentRenderer, NativeRenderer};
use AO\Markup\Node\{Node, Preformatted, Text};
use AO\Markup\Widget\{AsWidget, ExpansionContext, Widget, WidgetNode};
use Nadybot\Core\Attributes\Setting\Template;
use Nadybot\Core\Markup;
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Core\Markup\{AsNativeRenderer, NativeRendererFormat};
use Nadybot\Core\Markup\Widgets\{Frame, FrameDiscordRenderer, Gradient, GradientStyle};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(Markup::class)]
class MarkupTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	private const SETTINGS = [
		'symbol' => '!',
		'max_blob_size' => 800,
		'default_priv_color' => "<font color='#89D2E8'>",
		'default_tell_color' => "<font color='#89D2E8'>",
		'default_window_color' => "<font color='#89D2E8'>",
	];

	private Markup $markup;

	// ─── document() ──────────────────────────────────────────────

	#[Test]
	public function documentImportsBbmlStrings(): void {
		$bbml = '<a href="text://<header>Title<end>' . "\n\n" . 'Some <highlight>content<end>">Title</a>';
		$document = $this->markup->document($bbml);
		$this->assertInstanceOf(Document::class, $document);
		$this->assertCount(1, $document->windows);
		$this->assertSame('Title', $document->getWindow('window1')?->title);
	}

	#[Test]
	public function documentKeepsDocuments(): void {
		$original = B::window('Title')->asDocument();
		$document = $this->markup->document($original);
		$this->assertSame($original, $document);
	}

	#[Test]
	public function documentWrapsInlineContent(): void {
		$document = $this->markup->document(B::strong('Hello'));
		$this->assertInstanceOf(Document::class, $document);
		$this->assertCount(0, $document->windows);
		$this->assertCount(1, $document->body->children);
	}

	// ─── aoml() ─────────────────────────────────────────────────

	#[Test]
	public function aomlExportsBbmlPopupWithWindowColor(): void {
		$bbml = '<a href="text://<header>Title<end>' . "\n\n" . 'Some <highlight>content<end>">Title</a>';
		$pages = $this->markup->aoml($bbml);
		$this->assertCount(1, $pages);
		$this->assertStringContainsString('<a href="text://', $pages[0]);
		$this->assertStringContainsString('<font color=#89D2E8>', $pages[0]);
		$this->assertStringContainsString('<font color=#FFFF00>Title</font>', $pages[0]);
	}

	#[Test]
	public function aomlExportsInlineContentWithoutWindow(): void {
		$pages = $this->markup->aoml(B::text('Hello ', B::strong('world')));
		$this->assertCount(1, $pages);
		$this->assertSame('Hello <font color=#FFFFFF>world</font>', $pages[0]);
	}

	#[Test]
	public function aomlPaginatesLongWindows(): void {
		$markup = $this->createMarkup(['max_blob_size' => 120]);
		$window = B::window('Banlist');
		foreach (range(0, 39) as $i) {
			$window->add("Ban by Nady of character number {$i}, that is a longer line of text");
		}
		$pages = $markup->aoml($window->asDocument());
		$this->assertGreaterThan(1, count($pages));
		$this->assertStringContainsString('Banlist (Page 1 / ' . count($pages) . ')', $pages[0]);
		$this->assertStringContainsString('(Page ' . count($pages) . ' / ' . count($pages) . ')', $pages[count($pages)-1]);
	}

	#[Test]
	public function aomlHonoursPagebreakHints(): void {
		$markup = $this->createMarkup(['max_blob_size' => 120]);
		$lines = array_map(
			static fn (int $i): string => "Ban by Nady of character number {$i} with a long line of text",
			range(0, 19)
		);
		$window = B::window('Parts')->add(
			...[...array_slice($lines, 0, 10), B::pagebreak(), ...array_slice($lines, 10)],
		);
		$pages = $markup->aoml($window->asDocument());
		$this->assertCount(2, $pages);
		$this->assertStringContainsString($lines[0], $pages[0]);
		$this->assertStringNotContainsString($lines[19], $pages[0]);
		$this->assertStringContainsString($lines[19], $pages[1]);
		$this->assertStringNotContainsString($lines[0], $pages[1]);
	}

	// ─── bbml() ─────────────────────────────────────────────────

	#[Test]
	public function bbmlKeepsStylesAsNames(): void {
		$bbml = $this->markup->bbml(B::strong('Hello'))[0];
		$this->assertStringContainsString('<highlight>Hello<end>', $bbml);
	}

	// ─── discord() ──────────────────────────────────────────────

	#[Test]
	public function discordRendersWindowsAsEmbeds(): void {
		$document = B::window('Banlist')
			->add(B::section('Ban')->add(
				B::dl()->addField('Reason', 'spam')
			))
			->asDocument();
		$messages = $this->markup->discord($document);
		$this->assertCount(1, $messages);
		$this->assertSame('Banlist', $messages[0]['embeds'][0]['title']);
		$this->assertSame('Ban', $messages[0]['embeds'][0]['fields'][0]['name']);
	}

	// ─── native renderers ───────────────────────────────────────

	#[Test]
	public function discordFrameKeepsItemLinksAndEmphasis(): void {
		$markup = $this->createMarkup(self::SETTINGS);
		$markup->registerNativeRenderer(new FrameDiscordRenderer(), NativeRendererFormat::Discord);
		$content = $markup->discord(Frame::of(B::strong('2×'), ' ', B::item(275_909, 275_909, 1, 'Gelatinous Lump')))[0]['content'];
		$this->assertSame(
			FrameDiscordRenderer::RULE . "\n"
				. '**2×** [Gelatinous Lump](https://auno.org/ao/db.php?id=275909&ql=1)' . "\n"
				. FrameDiscordRenderer::RULE,
			$content
		);
	}

	#[Test]
	public function discordFrameShowsItsTitleInsteadOfTheRules(): void {
		$markup = $this->createMarkup(self::SETTINGS);
		$markup->registerNativeRenderer(new FrameDiscordRenderer(), NativeRendererFormat::Discord);
		$content = $markup->discord(B::widget(new Frame(title: 'AUC*TION'), 'Nady won.'))[0]['content'];
		$this->assertSame(
			FrameDiscordRenderer::TITLE_RULE . ' AUC\\*TION ' . FrameDiscordRenderer::TITLE_RULE . "\n" . 'Nady won.',
			$content
		);
	}

	#[Test]
	public function discordFramePutsTheRainbowAroundItsRules(): void {
		$markup = $this->createMarkup(self::SETTINGS);
		$markup->registerNativeRenderer(new FrameDiscordRenderer(), NativeRendererFormat::Discord);
		$rule = "\u{1F308} " . FrameDiscordRenderer::RULE . " \u{1F308}";
		$this->assertSame(
			"{$rule}\nNady won.\n{$rule}",
			$markup->discord(B::widget(new Frame(color: 'rainbow'), 'Nady won.'))[0]['content'],
		);
		$this->assertSame(
			"\u{1F308} " . FrameDiscordRenderer::TITLE_RULE . ' AUCTION ' . FrameDiscordRenderer::TITLE_RULE . " \u{1F308}\nNady won.",
			$markup->discord(B::widget(new Frame(color: 'rainbow', title: 'AUCTION'), 'Nady won.'))[0]['content'],
		);
	}

	#[Test]
	public function discordShowsTheEmojisOfAGradient(): void {
		$content = $this->markup->discord(B::text(B::widget(new Gradient(style: GradientStyle::Rainbow), 'Hi!'), ' Nady won.'))[0]['content'];
		$this->assertSame("\u{1F308} Hi! \u{1F308} Nady won.", $content);
	}

	/** The game shows the colours, and no space that goes with the emojis */
	#[Test]
	public function aomlShowsTheColoursOfAGradient(): void {
		$this->assertSame(
			'<font color=#FF0000>H</font><font color=#FFA500>i</font> Nady won.',
			$this->markup->aoml(B::text(B::widget(new Gradient(style: GradientStyle::Rainbow), 'Hi'), ' Nady won.'))[0],
		);
	}

	#[Test]
	public function discordRendersARegisteredWidgetNatively(): void {
		$this->markup->registerNativeRenderer(new TestFrameRendererA(), NativeRendererFormat::Discord);
		$messages = $this->markup->discord(Frame::of('hello'));
		$this->assertCount(1, $messages);
		$this->assertSame('frame-renderer-a', $messages[0]['content']);
	}

	#[Test]
	public function nativeRenderersLastOneWins(): void {
		$this->markup->registerNativeRenderer(new TestFrameRendererA(), NativeRendererFormat::Discord);
		$this->markup->registerNativeRenderer(new TestFrameRendererB(), NativeRendererFormat::Discord);
		$content = $this->markup->discord(Frame::of('x'))[0]['content'];
		$this->assertStringContainsString('frame-renderer-b', $content);
		$this->assertStringNotContainsString('frame-renderer-a', $content);
	}

	#[Test]
	public function nativeRenderersAreFormatSpecific(): void {
		$this->markup->registerNativeRenderer(new TestFrameHtmlRenderer(), NativeRendererFormat::Html);
		$this->assertStringContainsString('frame-renderer-html', $this->markup->html(Frame::of('x')));
		$this->assertStringNotContainsString(
			'frame-renderer-html',
			$this->markup->discord(Frame::of('x'))[0]['content']
		);
	}

	#[Test]
	public function discordKeepsTheBuiltInNativeRenderers(): void {
		$content = $this->markup->discord(B::text('Until ', B::datetime(1)))[0]['content'];
		$this->assertStringContainsString('<t:1:f>', $content);
	}

	#[Test]
	public function setupAutoRegistersDeclaredNativeRenderers(): void {
		// Declare the classes first: setup() auto-registers every declared one
		$this->assertTrue(class_exists(FrameDiscordRenderer::class));
		$this->assertTrue(class_exists(AutoTestRenderer::class));
		$markup = $this->createMarkup(self::SETTINGS);
		$markup->setup();
		$this->assertSame(
			FrameDiscordRenderer::RULE . "\nhello\n" . FrameDiscordRenderer::RULE,
			$markup->discord(Frame::of('hello'))[0]['content']
		);
		$this->assertSame(
			'auto-test-renderer',
			$markup->discord(B::widget(new AutoTestWidget()))[0]['content']
		);
		$this->assertStringContainsString(str_repeat('-', 70), $markup->aoml(Frame::of('hello'))[0]);
	}

	#[Test]
	public function setupAutoRegistersDeclaredWidgets(): void {
		$this->assertTrue(class_exists(AutoTestWidget::class));
		$markup = $this->createMarkup(self::SETTINGS);
		$markup->setup();
		$this->assertSame(['auto-test-fallback'], $markup->aoml($markup->parse('<autotest/>')));
	}

	// ─── imports ────────────────────────────────────────────────

	#[Test]
	public function importExternalKeepsForeignPopupsAsTheyAre(): void {
		$aoml = 'Foreign: <a href="text://<font color=#FFFF00>Title</font>' . "\n\nx  y" . '">pop</a>';
		$document = $this->markup->importExternal($aoml);
		$this->assertTrue($document->getWindow('window1')?->literal);
		$this->assertSame([$aoml], $this->markup->aoml($document));
	}

	#[Test]
	public function importBbmlDecoratesOwnPopups(): void {
		$bbml = '<a href="text://<header>Title<end>' . "\n\nx" . '">pop</a>';
		$document = $this->markup->importBbml($bbml);
		$this->assertFalse($document->getWindow('window1')?->literal);
		$this->assertSame('Title', $document->getWindow('window1')?->title);
	}

	#[Test]
	public function renderTemplateReadsAoXmlAndNeverParsesTheValues(): void {
		$template = '<strong>{name}</strong>{?org: of {org}}{!org: without org} &amp; {c-main}';
		$tokens = ['name' => '<b> & {org}', 'org' => null, 'c-main' => B::on('Nady')];
		$this->assertSame(
			'<strong>&lt;b&gt; &amp; {org}</strong> without org &amp; <on>Nady</on>',
			$this->markup->filterText($this->markup->renderTemplate($template, TemplateFormat::AoXml, $tokens))
		);
	}

	#[Test]
	public function renderTemplateLeavesTextTemplatesAsTheyAre(): void {
		$content = $this->markup->renderTemplate('https://example.com/?a=1&b={name}', TemplateFormat::Text, ['name' => B::strong('Nady')]);
		$this->assertSame('https://example.com/?a=1&b=Nady', $this->markup->plain($content));
	}

	#[Test]
	public function templateSettingsAreAoXmlByDefault(): void {
		$this->assertSame(TemplateFormat::AoXml, (new Template(exampleValues: []))->format);
	}

	#[Test]
	public function longPopupsOfOtherNadybotsAreSplitToOurPageSize(): void {
		$list = B::ul();
		for ($i = 1; $i <= 100; $i++) {
			$list->addItem(B::strong("Row {$i}."));
		}
		$message = B::text('Hi ', B::window('Long')->add($list)->link('open'));
		$sent = $this->createMarkup(['max_blob_size' => 16_000])->bbml($message)[0];
		$receiver = $this->createMarkup(['max_blob_size' => 800]);
		$received = $receiver->importRelayed($sent);
		$this->assertFalse($received->getWindow('window1')?->literal);
		$this->assertSame('Long', $received->getWindow('window1')?->title);
		$this->assertSame($receiver->aoml($message), $receiver->aoml($received), 'It looks like a message of our own');
		foreach ($receiver->aoml($received) as $page) {
			$this->assertLessThanOrEqual(800, strlen($page));
		}
	}

	#[Test]
	public function bbmlPagesSplitsLongWindowsAndKeepsTheTheme(): void {
		$list = B::ul();
		for ($i = 1; $i <= 20; $i++) {
			$list->addItem(B::strong("Row {$i}"));
		}
		$message = B::text('Hi ', B::window('Long')->add($list)->link('open'));
		$pages = $this->createMarkup(['max_blob_size' => 300])->bbmlPages($message);
		$this->assertGreaterThan(1, count($pages));
		foreach ($pages as $page) {
			$this->assertLessThanOrEqual(300, strlen($page));
			$this->assertStringContainsString('<highlight>Row ', $page);
		}
		for ($i = 1; $i <= 20; $i++) {
			$this->assertSame(1, substr_count(implode('', $pages), "<highlight>Row {$i}<end>"));
		}

		$unlimited = $this->createMarkup(['max_blob_size' => 0]);
		$this->assertSame($unlimited->bbml($message), $unlimited->bbmlPages($message));
	}

	#[Test]
	public function importRelayedDetectsRenderedPopups(): void {
		$rendered = 'x <a href="text://<font color=#FFFF00>Title</font>' . "\n\ny" . '">pop</a>';
		$this->assertTrue($this->markup->importRelayed($rendered)->getWindow('window1')?->literal);

		$bbml = 'x <a href="text://<header>Title<end>' . "\n\ny" . '">pop</a>';
		$this->assertFalse($this->markup->importRelayed($bbml)->getWindow('window1')?->literal);
	}

	#[Test]
	public function importBbmlUsesTheFidelitySetting(): void {
		$bbml = "a  b\nc";
		$exact = $this->markup->importBbml($bbml);
		$this->assertInstanceOf(Preformatted::class, $exact->body->children[0] ?? null);
		$this->assertSame(['a  b' . "\n" . 'c'], $this->markup->aoml($exact));

		$structured = $this->createMarkup([...self::SETTINGS, 'markup_bbml_fidelity' => 'structured'])
			->importBbml($bbml);
		$this->assertNotInstanceOf(Preformatted::class, $structured->body->children[0] ?? null);
	}

	#[Test]
	public function routableMessageImportsStrings(): void {
		$message = $this->markup->routableMessage('Hello <highlight>world<end>');
		$this->assertInstanceOf(Document::class, $message->getData());
		$this->assertSame(['Hello <highlight>world<end>'], $this->markup->bbml($message->getData()));
	}

	#[Test]
	public function otherDataOfARoutableMessageBecomesADocument(): void {
		$this->register(['markup' => $this->markup]);
		$message = $this->markup->routableMessage(B::text('Hello'))->setData('a <highlight>b<end>');
		$this->assertInstanceOf(Document::class, $message->getData());
		$this->assertSame('a <strong>b</strong>', $this->markup->filterText($message->getData()));
		$message->setData(null);
		$this->assertInstanceOf(Document::class, $message->getData());
		$this->assertSame('', $this->markup->filterText($message->getData()));
	}

	#[Test]
	public function routableMessageKeepsContent(): void {
		$content = B::strong('Hello');
		$this->assertSame($content, $this->markup->routableMessage($content)->getData());
	}

	// ─── inlineBbml() ───────────────────────────────────────────

	#[Test]
	public function inlineBbmlStaysOnTheLine(): void {
		$inline = $this->markup->inlineBbml('Lets you use <symbol>o instead of <i>online</i>');
		$this->assertNotNull($inline);
		$this->assertSame(
			['topic: Lets you use !o instead of <i>online</i>'],
			$this->markup->aoml(B::text('topic: ', $inline))
		);
	}

	#[Test]
	public function inlineBbmlRejectsSeveralParagraphsAndPopups(): void {
		$this->assertNull($this->markup->inlineBbml("one\n\ntwo"));
		$this->assertNull($this->markup->inlineBbml('<a href="text://x">popup</a>'));
	}

	// ─── error() ────────────────────────────────────────────────

	#[Test]
	public function errorMarksStringsAndInlineContent(): void {
		$this->assertSame(
			['<font color=#FF0000>×</font> You must be <font color=#FFFFFF>Clan</font>.'],
			$this->markup->aoml($this->markup->error('You must be <highlight>Clan<end>.'))
		);
		$this->assertSame(
			['<font color=#FF0000>×</font> Oops'],
			$this->markup->aoml($this->markup->error(B::text('Oops')))
		);
	}

	// ─── dates ──────────────────────────────────────────────────

	#[Test]
	public function datesUseTheFormatsAndTimeZoneOfTheBot(): void {
		$timezone = date_default_timezone_get();
		date_default_timezone_set('Europe/Berlin');
		try {
			$this->assertSame(
				['01-Jan-1970 01:00 CET, 01-Jan-1970'],
				$this->markup->aoml(B::text(B::datetime(1), ', ', B::date(1)))
			);
		} finally {
			date_default_timezone_set($timezone);
		}
	}

	// ─── parse() ────────────────────────────────────────────────

	#[Test]
	public function parseReadsAoXml(): void {
		$document = $this->markup->parse(
			'Text with <strong>markup</strong> outside'."\n\n"
			. "<window id=\"win1\" title=\"The title\">\n\tInside\n</window>"
		);
		$this->assertInstanceOf(Document::class, $document);
		$this->assertSame('The title', $document->getWindow('win1')?->title);
	}

	// ─── html() ─────────────────────────────────────────────────

	#[Test]
	public function htmlShowsItemIconsFromTheIconWebsite(): void {
		$this->assertSame(
			'<div class="aom-message"><a class="aom-item" href="https://auno.org/ao/db.php?id=150922&amp;ql=10">'
			. '<img class="aom-icon" src="https://icons.aogalaxy.com/41157.png" alt=""> Screwdriver</a></div>',
			$this->markup->html(B::item(150_922, 150_922, 10, 'Screwdriver', icon: 41_157)),
		);
	}

	#[Test]
	public function htmlTakesTheIconWebsiteFromTheSetting(): void {
		$this->markup->iconWebsite = 'https://u2.auno.org/res/aoicons/{icon}.gif';
		$html = $this->markup->html(B::icon(41_157));
		$this->assertStringContainsString('src="https://u2.auno.org/res/aoicons/41157.gif"', $html);
	}

	#[Test]
	public function htmlShowsNoIconWithoutAnIconWebsite(): void {
		$this->markup->iconWebsite = '';
		$html = $this->markup->html(B::item(150_922, 150_922, 10, 'Screwdriver', icon: 41_157));
		$this->assertStringNotContainsString('<img', $html);
		$this->assertStringContainsString('Screwdriver</a>', $html);
	}

	protected function setUp(): void {
		$this->markup = $this->createMarkup(self::SETTINGS);
	}
}

/** A Discord renderer for frames with a findable output */
final class TestFrameRendererA implements NativeRenderer {
	public function getWidgetClass(): string {
		return Frame::class;
	}

	public function render(WidgetNode $node, RenderContext $context, ContentRenderer $content): string {
		return 'frame-renderer-a';
	}
}

/** A second Discord renderer for frames, to test that the newer one wins */
final class TestFrameRendererB implements NativeRenderer {
	public function getWidgetClass(): string {
		return Frame::class;
	}

	public function render(WidgetNode $node, RenderContext $context, ContentRenderer $content): string {
		return 'frame-renderer-b';
	}
}

/** An HTML renderer for frames with a findable output */
final class TestFrameHtmlRenderer implements NativeRenderer {
	public function getWidgetClass(): string {
		return Frame::class;
	}

	public function render(WidgetNode $node, RenderContext $context, ContentRenderer $content): string {
		return 'frame-renderer-html';
	}
}

/** A widget only for these tests, auto-registered by its attribute */
#[AsWidget('autotest')]
final class AutoTestWidget implements Widget {
	public function fallback(ExpansionContext $ctx, Node ...$children): Node {
		return new Text('auto-test-fallback');
	}
}

/**
 * A Discord renderer for the test widget, auto-registered by its attribute
 *
 * It renders a widget that only these tests use, so it changes nothing for
 * other tests once it is declared.
 */
#[AsNativeRenderer(NativeRendererFormat::Discord)]
final class AutoTestRenderer implements NativeRenderer {
	public function getWidgetClass(): string {
		return AutoTestWidget::class;
	}

	public function render(WidgetNode $node, RenderContext $context, ContentRenderer $content): string {
		return 'auto-test-renderer';
	}
}
