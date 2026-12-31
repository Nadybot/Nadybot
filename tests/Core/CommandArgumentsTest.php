<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use AO\Markup\InlineContent;
use Nadybot\Core\{Attributes as NCA, CmdContext, CommandArguments, CommandManager, Markup\StoredText};
use Nadybot\Core\ParamClass\{PCharacter, PCommandLine, PItem};
use Nadybot\Core\Types\Faction;
use PHPUnit\Framework\Attributes\{DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class CommandArgumentsTest extends TestCase {
	private const string RING = '<a href="itemref://1/2/3">Tara &amp; Pande</a>';

	#[NCA\HandlesCommand('text')]
	public function text(CmdContext $context, string $text): void {
	}

	#[NCA\HandlesCommand('mixed')]
	public function mixed(
		CmdContext $context,
		#[NCA\Parameter\Str('add')] string $action,
		PCharacter $who,
		?int $num,
		?bool $flag,
		Faction $faction,
		#[NCA\Parameter\WordStr] string $word,
		InlineContent $reason
	): void {
	}

	#[NCA\HandlesCommand('words')]
	public function words(CmdContext $context, #[NCA\Parameter\WordStr] string ...$words): void {
	}

	#[NCA\HandlesCommand('reason')]
	public function reason(CmdContext $context, #[NCA\Parameter\NonGreedy] InlineContent $reason, ?float $num): void {
	}

	#[NCA\HandlesCommand('runas')]
	public function runas(CmdContext $context, PCharacter $character, PCommandLine $command): void {
	}

	#[NCA\HandlesCommand('wish')]
	public function wish(CmdContext $context, #[NCA\Parameter\Str('add')] string $action, PItem $item): void {
	}

	#[NCA\HandlesCommand('optional')]
	public function optional(CmdContext $context, ?string $a, ?InlineContent $b): void {
	}

	/** @return iterable<string,array{string,string}> */
	public static function strings(): iterable {
		yield 'escaped' => ["text a &lt; b &amp; it's", "a < b & it's"];
		yield 'tag' => ['text &lt;red&gt;x', '<red>x'];
		yield 'entity' => ['text &amp;lt;', '&lt;'];
		yield 'item' => ['text buy ' . self::RING, 'buy Tara & Pande'];
	}

	#[Test]
	#[DataProvider('strings')]
	public function stringsAreReadable(string $message, string $expected): void {
		$this->assertSame([$expected], self::arguments('text', $message));
	}

	#[Test]
	public function convertsEveryType(): void {
		$args = self::arguments('mixed', 'mixed add nadyita 5 on clan R&amp;D &lt;red&gt; ' . self::RING);
		$this->assertCount(7, $args);
		$this->assertSame('add', $args[0]);
		$this->assertInstanceOf(PCharacter::class, $args[1]);
		$this->assertSame('Nadyita', $args[1]());
		$this->assertSame([5, true, Faction::Clan, 'R&D'], array_slice($args, 2, 4));
		$this->assertInstanceOf(InlineContent::class, $args[6]);
		$this->assertSame(
			'&lt;red&gt; <item id="1/2" ql="3">Tara &amp; Pande</item>',
			StoredText::fromContent($args[6])
		);
	}

	#[Test]
	public function leavesOutOptionalArguments(): void {
		$args = self::arguments('mixed', 'mixed add nadyita neutral x y');
		$this->assertNull($args[2]);
		$this->assertNull($args[3]);
		$this->assertSame([null, null], self::arguments('optional', 'optional'));
	}

	#[Test]
	public function convertsEveryVariadicArgument(): void {
		$this->assertSame(['a&b', '<c>'], self::arguments('words', 'words a&amp;b &lt;c&gt;'));
	}

	#[Test]
	public function contentCanHaveAttributes(): void {
		$args = self::arguments('reason', 'reason for ' . self::RING . ' 1.5');
		$this->assertInstanceOf(InlineContent::class, $args[0]);
		$this->assertSame('for <item id="1/2" ql="3">Tara &amp; Pande</item>', StoredText::fromContent($args[0]));
		$this->assertSame(1.5, $args[1]);
	}

	/** `!runas Nady wish add <item>`: the item must still be one when the second command is read */
	#[Test]
	public function commandsKeepTheirItems(): void {
		$command = self::arguments('runas', 'runas nadyita wish add ' . self::RING)[1];
		$this->assertInstanceOf(PCommandLine::class, $command);
		$this->assertSame('wish add ' . self::RING, $command());
		$this->assertSame('wish add Tara & Pande', (string)$command);

		$item = self::arguments('wish', $command())[1];
		$this->assertInstanceOf(PItem::class, $item);
		$this->assertSame('Tara & Pande', $item->name);
	}

	#[Test]
	public function doesNotMatchOtherCommands(): void {
		$this->assertFalse((new CommandManager())->checkMatches($this, 'wish', 'wish add Ring'));
	}

	/** @return list<mixed> */
	private static function arguments(string $method, string $message): array {
		$matches = (new CommandManager())->checkMatches(new self('test'), $method, $message);
		self::assertIsArray($matches);
		return CommandArguments::build(new ReflectionMethod(self::class, $method), $matches);
	}
}
