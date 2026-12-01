<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\{AomlExporter, DiscordExporter};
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
				B::error(B::format('No theme <kbd>{theme}</kbd> found.', theme: 'x')),
				B::br(),
				B::success('Theme changed.'),
			),
			$this->context(),
		);
		$this->assertSame(
			"<font color=#FF0000>× No theme '<font color=#FFFFFF>x</font>' found.</font>\n".
			'<font color=#00DE42>√ Theme changed.</font>',
			(new AomlExporter())->export($document, $this->context())
		);
		$this->assertSame(
			"<font color=#FF0000>✗ No theme '<font color=#FFFFFF>x</font>' found.</font>\n".
			'<font color=#00DE42>✓ Theme changed.</font>',
			(new AomlExporter(emoji: true))->export($document, $this->context())
		);
		$this->assertSame(
			[['content' => "✗ No theme `x` found.\n✓ Theme changed."]],
			(new DiscordExporter())->toMessages($document, $this->context())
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
