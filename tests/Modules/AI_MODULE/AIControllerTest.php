<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\AI_MODULE;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Import\MarkdownImporter;
use Nadybot\Modules\AI_MODULE\AIController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(AIController::class)]
class AIControllerTest extends TestCase {
	#[Test]
	public function keepsAShortAnswerInTheMessage(): void {
		$this->assertSame(
			'Use <code>!bestql</code> to see the <i>breakpoints</i>.',
			$this->reply('Use `!bestql` to see the *breakpoints*.'),
		);
	}

	#[Test]
	public function putsALongAnswerIntoAWindowTitledWithItsSummary(): void {
		$reply = $this->reply("[[Cloaks]]\nThe best cloak:\n\n- Miy's Melee Armor Cloak\n- Fortified Cloak");
		$this->assertStringContainsString('<window id=', $reply);
		$this->assertStringContainsString('title="Cloaks"', $reply);
		$this->assertStringContainsString('<li>Fortified Cloak</li>', $reply);
		$this->assertStringNotContainsString('[[', $reply);
	}

	#[Test]
	public function titlesAWindowWithoutSummaryAsAiReply(): void {
		$this->assertStringContainsString('title="AI reply"', $this->reply(str_repeat('word ', 70)));
	}

	#[Test]
	public function listsTheCommandsUsedInAWindow(): void {
		$reply = $this->reply('It is 12:00.', ['time', 'whois Nady']);
		$this->assertStringContainsString('<window id=', $reply);
		$this->assertStringContainsString('Commands used: <cmd>time</cmd>, <cmd>whois Nady</cmd>', $reply);
	}

	#[Test]
	public function replacesCharactersTheGameCannotShow(): void {
		$this->assertSame(
			'A non-breaking - dash -&gt; arrow and narrow space.',
			$this->reply("A non\u{2011}breaking \u{2013} dash \u{2192} arrow and\u{202F}narrow spa\u{AD}ce."),
		);
	}

	#[Test]
	public function turnsGameLinksIntoElements(): void {
		$this->assertSame(
			'See <item id="270338/270339" ql="300">Cloak</item> or <cmd label="skills">skills</cmd>.',
			$this->reply("See <a href='itemref://270338/270339/300'>Cloak</a> or <a href='chatcmd:///tell Nadybot !skills'>skills</a>."),
		);
	}

	#[Test]
	public function showsImagesFromTheWebAsLinks(): void {
		$this->assertSame(
			'See [<url href="https://example.com/a.png">Map</url>].',
			$this->reply('See ![Map](https://example.com/a.png).'),
		);
	}

	/** @param list<string> $commandsUsed */
	private function reply(string $markdown, array $commandsUsed=[]): string {
		$importer = new MarkdownImporter(botName: 'Nadybot', symbol: '!', sections: true);
		$document = AIController::markdownReply($importer, $markdown, $commandsUsed);
		$this->assertInstanceOf(Document::class, $document);
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export($document, $context));
	}
}
