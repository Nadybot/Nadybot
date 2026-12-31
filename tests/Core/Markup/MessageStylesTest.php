<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext, Theme};
use AO\Markup\Export\{AomlExporter, DiscordExporter};
use AO\Markup\Node\StyleName;
use Nadybot\Core\Markup\MessageStyles;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(MessageStyles::class)]
class MessageStylesTest extends TestCase {
	#[Test]
	public function errorsAndSuccessesUseTheirFormats(): void {
		$styles = new MessageStyles(
			'<red><emoji alt="×">✗</emoji> {message}</red>',
			'<green><emoji alt="√">✓</emoji> {message}</green>',
		);
		$document = $styles->transform(
			B::document(
				B::formatError('No theme <kbd>{theme}</kbd> found.', theme: 'x'),
				B::br(),
				B::success('Theme changed.'),
			),
			$this->context(),
		);
		$this->assertSame(
			"<font color=#FF0000>× No theme '<font color=#FF8080>x</font>' found.</font>\n".
			'<font color=#00DE42>√ Theme changed.</font>',
			(new AomlExporter())->export($document, $this->context())
		);
		$this->assertSame(
			"<font color=#FF0000>✗ No theme '<font color=#FF8080>x</font>' found.</font>\n".
			'<font color=#00DE42>✓ Theme changed.</font>',
			(new AomlExporter(emoji: true))->export($document, $this->context())
		);
		$this->assertSame(
			[['content' => "✗ No theme `x` found.\n✓ Theme changed."]],
			(new DiscordExporter())->toMessages($document, $this->context())
		);
	}

	#[Test]
	public function kbdIsTintedInsideColouredMessages(): void {
		$styles = new MessageStyles(
			'<red><emoji alt="×">✗</emoji> {message}</red>',
			'<green><emoji alt="√">✓</emoji> {message}</green>',
		);
		$document = $styles->transform(
			B::document(
				B::formatError('Unknown command <kbd>{cmd}</kbd>', cmd: 'test'),
				B::br(),
				B::formatSuccess('Try <kbd>{cmd}</kbd>.', cmd: '!help'),
			),
			$this->context(),
		);
		$this->assertSame(
			"<font color=#FF0000>× Unknown command '<font color=#FF8080>test</font>'</font>\n".
			"<font color=#00DE42>√ Try '<font color=#80EFA1>!help</font>'.</font>",
			(new AomlExporter())->export($document, $this->context())
		);
	}

	/** Only what is inside the colour is coloured, so the message and its kbd look like everywhere else */
	#[Test]
	public function onlyTheSymbolCanBeColoured(): void {
		$styles = new MessageStyles(
			'<red><emoji alt="×">✗</emoji></red> {message}',
			'<green><emoji alt="√">✓</emoji></green> {message}',
		);
		$document = $styles->transform(
			B::document(
				B::formatError('Unknown command <kbd>{cmd}</kbd>', cmd: 'test'),
				B::br(),
				B::success('Theme changed.'),
			),
			$this->context(),
		);
		$this->assertSame(
			"<font color=#FF0000>×</font> Unknown command '<font color=#FFFFFF>test</font>'\n".
			'<font color=#00DE42>√</font> Theme changed.',
			(new AomlExporter())->export($document, $this->context())
		);
	}

	#[Test]
	public function aFormatWithoutColourLeavesTheKbdAlone(): void {
		$styles = new MessageStyles('✗ {message}', '✓ {message}');
		$document = $styles->transform(
			B::document(B::formatError('Unknown command <kbd>{cmd}</kbd>', cmd: 'test')),
			$this->context(),
		);
		$this->assertSame(
			"✗ Unknown command '<font color=#FFFFFF>test</font>'",
			(new AomlExporter())->export($document, $this->context())
		);
	}

	#[Test]
	public function anExplicitColorIsMixedTheSameWay(): void {
		$styles = new MessageStyles('<color value="#123456">✗ {message}</color>', '{message}');
		$document = $styles->transform(
			B::document(B::formatError('Unknown command <kbd>{cmd}</kbd>', cmd: 'test')),
			$this->context(),
		);
		$this->assertSame(
			"<font color=#123456>✗ Unknown command '<font color=#899AAB>test</font>'</font>",
			(new AomlExporter())->export($document, $this->context())
		);
	}

	/** A theme without a colour for header3 shows it in the Strong colour, so that is what gets tinted */
	#[Test]
	public function kbdInAHeader3IsTintedLikeInStrong(): void {
		$theme = new class implements Theme {
			public function colorOf(StyleName $style): ?string {
				return $style === StyleName::Strong ? '#123456' : null;
			}

			public function windowColor(): string {
				return '#FFFFFF';
			}

			public function linkColor(): string {
				return '#FFFFFF';
			}

			public function quoteColor(): string {
				return '#FFFFFF';
			}
		};
		$context = new RenderContext(new ArrayPlaceholderProvider([]), theme: $theme);
		$document = (new MessageStyles('{message}', '{message}'))->transform(
			B::document(B::red(B::header3('Use ', B::kbd('test')))),
			$context,
		);
		$this->assertStringContainsString(
			'<font color=#899AAB>test</font>',
			(new AomlExporter())->export($document, $context)
		);
	}

	#[Test]
	public function transformingTwiceChangesNothing(): void {
		$styles = new MessageStyles(
			'<red><emoji alt="×">✗</emoji> {message}</red>',
			'<green><emoji alt="√">✓</emoji> {message}</green>',
		);
		$context = $this->context();
		$document = B::document(
			B::formatError('Unknown command <kbd>{cmd}</kbd>', cmd: 'test'),
			B::br(),
			B::formatSuccess('Try <kbd>{cmd}</kbd>.', cmd: '!help'),
		);
		$once = $styles->transform($document, $context);
		$twice = $styles->transform($once, $context);
		$this->assertSame(
			(new AomlExporter())->export($once, $context),
			(new AomlExporter())->export($twice, $context)
		);
	}

	#[Test]
	public function unchangedKeepsTheMessage(): void {
		$styles = new MessageStyles('{message}', '{message}');
		$document = $styles->transform(B::document(B::error('Oops')), $this->context());
		$this->assertSame('Oops', (new AomlExporter())->export($document, $this->context()));
	}

	#[Test]
	public function aFormatWithoutTheSlotKeepsTheMessage(): void {
		$styles = new MessageStyles('<red>broken</red>', '{message}');
		$document = $styles->transform(B::document(B::error('Oops')), $this->context());
		$this->assertSame('Oops', (new AomlExporter())->export($document, $this->context()));
	}

	private function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider([]));
	}
}
