<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Node\{CommandChannel, CommandDisplay};
use Nadybot\Core\Markup;
use Nadybot\Core\Markup\BotBinder;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(BotBinder::class)]
class BotBinderTest extends TestCase {
	use CreatesMarkup;

	/** @return iterable<string,array{InlineContent}> */
	public static function botSpecific(): iterable {
		yield 'command' => [B::cmd('help', 'Help')];
		yield 'command without label' => [B::cmd('help')];
		yield 'command shown as tell' => [B::cmd('help', CommandDisplay::Tell)];
		yield 'command in the private channel' => [B::cmd('help', 'h', CommandChannel::Priv)];
		yield 'command in the org channel' => [B::cmd('help', 'h', CommandChannel::Org)];
		yield 'command with special characters' => [B::cmd('calc 1 < 2 & "x\'', 'a < b')];
		yield 'command with an item' => [B::cmd(B::text('wish ', B::item(1, 2, 3, "It's")), 'wish')];
		yield 'unavailable command' => [B::cmd(null, '[ON]', unavailable: true)];
		yield 'name' => [B::text('I am ', B::myname())];
		yield 'syntax' => [B::syntax('help')];
		yield 'inside of styles' => [B::strong('x ', B::cmd('help', 'Help'), B::i(B::myname()))];
	}

	/** Whoever shows the message, it has the commands and the name of the sender */
	#[Test]
	#[DataProvider('botSpecific')]
	public function theReceiverShowsWhatTheSenderWouldShow(InlineContent $content): void {
		$sender = $this->createMarkup(['symbol' => '#']);
		$message = B::document(B::text('a ', $content), B::window('T')->add(B::p($content))->link('popup'));
		$wire = $sender->relayAoXml($message);
		foreach (['<cmd>', '<myname', '<symbol', '<syntax'] as $tag) {
			$this->assertStringNotContainsString($tag, $wire);
		}
		$receiver = $this->createMarkup(['symbol' => '%']);
		$this->assertSame($sender->aoml($message), $receiver->aoml($receiver->parse($wire)));
	}

	#[Test]
	public function whatTheReceiverCanFormatItselfStays(): void {
		$markup = $this->createMarkup();
		$this->assertSame(
			'<datetime value="1970-01-01T00:16:40Z"/> <duration seconds="3600"/> <strong>x</strong> <error>no</error>',
			$markup->relayAoXml(B::text(B::datetime(1_000), ' ', B::duration(3_600), ' ', B::strong('x'), ' ', B::error('no')))
		);
	}

	#[Test]
	public function widgetsTheReceiverMayNotKnowAreSentAsTheyLook(): void {
		$markup = $this->createMarkup();
		$markup->setup();
		$content = B::aoxml('<warning>hot</warning>');
		$wire = $markup->relayAoXml($content);
		$this->assertStringContainsString('hot', $wire);
		$this->assertStringNotContainsString('warning>', $wire);
	}

	#[Test]
	public function imagesFromTheWebAreSentAsLinks(): void {
		$this->assertSame(
			'[<url href="https://example.com/a.png">Map</url>]',
			$this->createMarkup()->relayAoXml(B::text(B::img('https://example.com/a.png', alt: 'Map')))
		);
	}

	#[Test]
	public function renderedPopupsOfOthersStayLiteral(): void {
		$markup = $this->createMarkup();
		$aoml = 'x <a href="text://<font color=#FFFF00>Title</font>' . "\n\ny" . '">pop</a>';
		$received = $markup->parse($markup->relayAoXml($markup->importExternal($aoml)));
		$this->assertTrue($received->getWindow('window1')?->literal);
		$this->assertSame([$aoml], $markup->aoml($received));
	}
}
