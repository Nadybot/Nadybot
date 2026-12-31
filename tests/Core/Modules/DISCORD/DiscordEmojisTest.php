<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Modules\DISCORD;

use function Safe\json_encode;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\DiscordExporter;
use AO\Markup\Import\BbmlImporter;
use Nadybot\Core\Modules\DISCORD\{DiscordController, DiscordEmojis, Emoji, Guild};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversClass(DiscordEmojis::class)]
class DiscordEmojisTest extends TestCase {
	#[Test]
	public function iconsBecomeStandardEmojisWithoutGuild(): void {
		$this->assertSame('🔫 Nady', $this->render('<img src=tdb://id:GFX_GUI_ICON_PROFESSION_1>Nady', null));
	}

	#[Test]
	public function iconsBecomeTheGuildsOwnEmojis(): void {
		$this->assertSame(
			'<:soldier:123> Nady',
			$this->render('<img src=tdb://id:GFX_GUI_ICON_PROFESSION_1>Nady', $this->guild('soldier', '123'))
		);
	}

	#[Test]
	public function animatedGuildEmojisAreMarkedAsSuch(): void {
		$this->assertSame(
			'<a:soldier:123> Nady',
			$this->render('<img src=tdb://id:GFX_GUI_ICON_PROFESSION_1>Nady', $this->guild('soldier', '123', animated: true))
		);
	}

	#[Test]
	public function unknownIconsAreLeftAlone(): void {
		$this->assertSame('Nady', $this->render('<img src=tdb://id:GFX_GUI_SOMETHING_ELSE>Nady', null));
	}

	#[Test]
	public function factionStylesGetAnEmojiInFront(): void {
		$this->assertSame('🔸Clan and 🔹Omni', $this->render('<clan>Clan<end> and <omni>Omni<end>', null));
	}

	#[Test]
	public function onAndOffGetAnEmojiInFront(): void {
		$this->assertSame('🟢 Online, 🔴 Offline', $this->render('<on>Online<end>, <off>Offline<end>', null));
	}

	#[Test]
	public function otherStylesAreLeftAlone(): void {
		$this->assertSame('**Nady**', $this->render('<highlight>Nady<end>', null));
	}

	#[Test]
	public function tablesAreLeftAlone(): void {
		$document = B::document(
			B::table()->addRow(B::neutral('Neutral'), 'Solitus'),
			B::neutral('Neutral'),
		);
		$transformed = (new DiscordEmojis($this->controller(), $this->guild('neutral', '123')))
			->transform($document, $this->context());
		$content = json_encode((new DiscordExporter())->toMessages($transformed, $this->context()), \JSON_UNESCAPED_UNICODE);
		$this->assertSame(1, substr_count($content, '<:neutral:123>'));
	}

	#[Test]
	public function emojisInWindowsAreReplacedToo(): void {
		$document = B::window('Info')->add(B::clan('Clan'))->asDocument();
		$transformed = (new DiscordEmojis($this->controller(), null))->transform($document, $this->context());
		$this->assertStringContainsString('🔸Clan', json_encode((new DiscordExporter())->toMessages($transformed, $this->context()), \JSON_UNESCAPED_UNICODE));
	}

	private function render(string $bbml, ?Guild $guild): string {
		$document = (new BbmlImporter())->import($bbml);
		$document = (new DiscordEmojis($this->controller(), $guild))->transform($document, $this->context());
		return $this->content($document);
	}

	private function content(Document $document): string {
		$messages = (new DiscordExporter())->toMessages($document, $this->context());
		$this->assertCount(1, $messages);
		$content = $messages[0]['content'] ?? null;
		$this->assertIsString($content);
		return $content;
	}

	private function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider([]));
	}

	private function controller(): DiscordController {
		$controller = (new ReflectionClass(DiscordController::class))->newInstanceWithoutConstructor();
		$controller->discordCustomEmojis = true;
		return $controller;
	}

	private function guild(string $emojiName, string $emojiId, bool $animated=false): Guild {
		$emoji = (new ReflectionClass(Emoji::class))->newInstanceWithoutConstructor();
		$emoji->id = $emojiId;
		$emoji->name = $emojiName;
		$emoji->animated = $animated;
		$guild = (new ReflectionClass(Guild::class))->newInstanceWithoutConstructor();
		$guild->emojis = [$emoji];
		return $guild;
	}
}
