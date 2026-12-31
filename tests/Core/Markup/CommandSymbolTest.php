<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\{Build as B, Content};
use AO\Markup\Node\{CommandChannel, CommandDisplay};
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Nadybot\Core\{CmdContext, DBSchema\CmdPermSetMapping, DB\DBType, LegacyLogger, Markup, Registry, Types\CommandReply};
use Nadybot\Core\Config\{BotConfig, Credentials, Database, General, Paths};
use Nadybot\Core\Markup\CommandSymbol;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(CommandSymbol::class)]
class CommandSymbolTest extends TestCase {
	use CreatesMarkup;

	protected function setUp(): void {
		LegacyLogger::$loggers['Core/Registry'] ??= new Logger('Core/Registry', [new NullHandler()]);
		// The character of a command context looks up the dimension
		Registry::setInstance(Registry::formatName(BotConfig::class), new BotConfig(
			filePath: '',
			orgId: null,
			database: new Database(type: DBType::SQLite, host: ':memory:'),
			paths: new Paths(cache: '', html: '', data: '', logs: '', modules: []),
			main: new Credentials(login: 'x', password: 'y', character: 'Nadybot', dimension: 5),
			general: new General(orgName: 'Org', superAdmins: []),
		));
	}

	/** @return iterable<string,array{string|Content,string}> The message, and how it is shown if tells use "!" and the channel "." */
	public static function messages(): iterable {
		yield 'placeholder' => [B::text('Use ', B::symbol(), 'help'), 'Use .help'];
		yield 'syntax' => [B::text('Use ', B::syntax('help')), 'Use .help'];
		yield 'command' => [B::cmd('help'), '.help'];
		yield 'inside of a style' => [B::strong('x ', B::cmd('help')), 'x .help'];
		yield 'command with a label' => [B::cmd('help', 'Help'), 'Help'];
		yield 'command shown as tell' => [B::cmd('help', CommandDisplay::Tell), '/tell Nadybot !help'];
		yield 'BBML' => ['Use <highlight><symbol>help<end>', 'Use .help'];
		yield 'BBML link' => ["<a href='chatcmd:///tell <myname> <symbol>help'>x</a>", 'x'];
	}

	#[Test]
	#[DataProvider('messages')]
	public function showsTheSymbolOfTheChannel(string|Content $message, string $expected): void {
		$markup = $this->createMarkup(['symbol' => '!']);
		$this->assertSame($expected, $markup->plain($this->reply($markup, $message, '.')));
	}

	/** A click sends a tell, so the symbol of the channel would be wrong there */
	#[Test]
	public function linksUseTheSymbolOfTells(): void {
		$markup = $this->createMarkup(['symbol' => '!']);
		$message = B::window('T')->add(B::p(B::cmd('help')))->link('popup');
		$aoml = implode('', $markup->aoml($this->reply($markup, $message, '.')));
		$this->assertStringContainsString("chatcmd:///tell Nadybot !help'>.help<", $aoml);

		$markup->tellSymbol = '#';
		$aoml = implode('', $markup->aoml($this->reply($markup, $message, '.')));
		$this->assertStringContainsString("chatcmd:///tell Nadybot #help'>.help<", $aoml);
	}

	/** Messages that are no reply show the default symbol, also if tells have another one */
	#[Test]
	public function otherMessagesShowTheDefaultSymbol(): void {
		$markup = $this->createMarkup(['symbol' => '!']);
		$markup->tellSymbol = '#';
		$this->assertSame('!help', $markup->plain(B::cmd('help')));
		$this->assertStringContainsString("/tell Nadybot #help'>!help<", implode('', $markup->aoml(B::cmd('help'))));
		$wire = $markup->relayAoXml(B::cmd('help', via: CommandChannel::Tell));
		$this->assertStringContainsString('/tell Nadybot #help', $wire);
		$this->assertStringContainsString('>!help<', $wire);
	}

	#[Test]
	public function keepsMessagesIfThereIsNothingToChange(): void {
		$markup = $this->createMarkup(['symbol' => '!']);
		$message = B::document(B::cmd('help'), B::syntax('help'));
		$this->assertSame($message, $this->reply($markup, $message, '!'));
	}

	#[Test]
	public function convertsEveryPartOfAReply(): void {
		$markup = $this->createMarkup(['symbol' => '!']);
		$parts = $this->reply($markup, [B::cmd('a'), '<symbol>b'], '.');
		$this->assertIsArray($parts);
		$this->assertSame(['.a', '.b'], array_map($markup->plain(...), $parts));
	}

	/**
	 * What a sink gets for a reply in a channel with the given symbol
	 *
	 * @param string|Content|list<string|Content> $message
	 *
	 * @return string|Content|list<string|Content>
	 */
	private function reply(Markup $markup, string|array|Content $message, string $symbol): string|array|Content {
		$sink = new class () implements CommandReply {
			/** @var string|Content|list<string|Content> */
			public string|array|Content $message = '';

			public function reply(string|array|Content $msg): void {
				$this->message = $msg;
			}
		};
		$context = new CmdContext(
			charName: 'Nady',
			sendto: $sink,
			mapping: new CmdPermSetMapping(permission_set: 'priv', source: 'aopriv(*)', symbol: $symbol),
		);
		$context->markup = $markup;
		$context->reply($message);
		return $sink->message;
	}
}
