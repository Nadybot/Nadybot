<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\DEV_MODULE;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\{AoXmlSerializer, AomlExporter};
use AO\Markup\Node\CommandChannel;
use Nadybot\Modules\DEV_MODULE\DemoLinks;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(DemoLinks::class)]
class DemoLinksTest extends TestCase {
	/** @return iterable<string,array{string,string}> */
	public static function channels(): iterable {
		yield 'org chat' => ['aoorg', 'chatcmd:///o !demo mdb 1'];
		yield 'own private channel' => ['aopriv', 'chatcmd:///g Bot !demo mdb 1'];
		yield 'own private channel by name' => ['aopriv(bot)', 'chatcmd:///g Bot !demo mdb 1'];
		yield 'private channel of another bot' => ['aopriv(Other)', 'chatcmd:///g Other !demo mdb 1'];
	}

	#[Test]
	#[DataProvider('channels')]
	public function commandsRunInTheChannel(string $source, string $expected): void {
		$document = B::window('Title')->add(B::section('Test', B::ul()->add(B::li(B::cmd('mdb 1', 'one')))))->asDocument();
		$aoml = (new AomlExporter())->export(self::transform($source, $document), self::context());
		$this->assertStringContainsString($expected, $aoml);
		$this->assertStringContainsString('>one</a>', $aoml);
		$this->assertStringNotContainsString('/tell', $aoml);
	}

	#[Test]
	public function tellsStayAsTheyAre(): void {
		$document = B::document(B::cmd('mdb 1', 'one'));
		$this->assertSame($document, self::transform('aotell(Nady)', $document));
	}

	#[Test]
	public function theGeneratedTextDoesNotShowTheDemo(): void {
		$this->assertSame(
			'<cmd label="!mdb 1" via="org">demo mdb 1</cmd>',
			self::xml(self::transform('aoorg', B::document(B::cmd('mdb 1'))))
		);
	}

	#[Test]
	public function otherLinksStayAsTheyAre(): void {
		$document = B::document(
			B::cmd('mdb 1', 'one', via: CommandChannel::Priv),
			B::cmd(null, 'two', unavailable: true),
			B::client('/assist Nady', 'three'),
		);
		$this->assertSame($document, self::transform('aoorg', $document));
	}

	#[Test]
	public function theOptionsOfAChoiceRunInTheChannel(): void {
		$document = B::document(B::choice('settings save x')->add(B::option('1', 'one')));
		$aoml = (new AomlExporter())->export(self::transform('aoorg', $document), self::context());
		$this->assertStringContainsString('chatcmd:///o !demo settings save x 1', $aoml);
	}

	private static function transform(string $source, Document $document): Document {
		return (new DemoLinks($source, 'Bot', '!'))->transform($document, self::context());
	}

	private static function xml(Document $document): string {
		return trim((new AoXmlSerializer())->export($document, self::context()));
	}

	private static function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider(['myname' => 'Bot', 'symbol' => '!']));
	}
}
