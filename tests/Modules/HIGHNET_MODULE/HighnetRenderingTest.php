<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\HIGHNET_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Import\BbmlImporter;
use Nadybot\Modules\HIGHNET_MODULE\{FilterEntry, HighnetController, Message};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

#[CoversClass(HighnetController::class)]
class HighnetRenderingTest extends TestCase {
	private const string ID = '0190a5d0-0000-7000-8000-000000000001';

	#[Test]
	public function theInfoShowsWhereChannelsAreSeen(): void {
		$xml = self::render(HighnetController::renderInfo(1, '#', ['PVM' => ['aoorg', 'web'], 'RP' => []]));
		$this->assertStringContainsString(
			'channels: <strong>PVM</strong> and <strong>RP</strong> with <strong>1 client</strong> attached [',
			$xml
		);
		$this->assertStringContainsString('There is currently <strong>1 client</strong> other', $xml);
		$this->assertStringContainsString('<dt>PVM</dt><dd>On aoorg and web</dd>', $xml);
		$this->assertStringContainsString('<dt>RP</dt><dd>Not seen on this bot</dd>', $xml);
		$this->assertStringContainsString('<strong>#&lt;channel&gt; &lt;message&gt;</strong>', $xml);
		$this->assertStringContainsString('#c, #ch, or #cha for #chat', $xml);
	}

	#[Test]
	public function theInfoWithoutChannels(): void {
		$xml = self::render(HighnetController::renderInfo(2, '@', []));
		$this->assertStringContainsString('channels: &lt;none&gt; [', $xml);
		$this->assertStringContainsString('There are currently <strong>2 clients</strong>', $xml);
		$this->assertStringNotContainsString('What can I read?', $xml);
	}

	#[Test]
	public function theDetailsOfferToBlockMessages(): void {
		$xml = self::render(self::controller()->getInfoPopup(self::message())->asDocument());
		$this->assertStringContainsString('<datetime value="2027-01-15T08:00:00Z"/>', $xml);
		foreach (['5 (RK5)', 'PVM', 'Nady (UID 12)', 'Mybot (UID 7)'] as $value) {
			$this->assertStringContainsString("<dd emphasised=\"false\"><strong>{$value}</strong> [", $xml);
		}
		foreach (['dimension 5', 'channel pvm', 'sender Nady 5', 'bot Mybot 5'] as $filter) {
			$this->assertStringContainsString("<cmd label=\"block 15min\">highnet filter 15m {$filter}</cmd>", $xml);
			$this->assertStringContainsString("<cmd label=\"block\">highnet filter permanent {$filter}</cmd>", $xml);
		}
	}

	#[Test]
	public function theDetailsLinkIsOnTheLastLineOfTheMessage(): void {
		$foreign = (new BbmlImporter())->import('WTS <a href="text://my things">stuff</a> &lt;3');
		$link = self::controller()->getInfoPopup(self::message())->link('details');
		$xml = self::render(B::append($foreign, ' [', $link, ']'));
		$this->assertMatchesRegularExpression('#WTS <popup[^>]*>stuff</popup> &lt;3 \[<popup[^>]*>details</popup>\]#', $xml);
		$this->assertStringContainsString('my things', $xml);
		$this->assertStringContainsString('title="Message details"', $xml);
	}

	#[Test]
	public function filtersShowHowLongTheyLast(): void {
		$id = Uuid::fromString(self::ID);
		$start = '[<cmd label="del">highnet filter del ' . self::ID . '</cmd>] <strong>#' . self::ID . '</strong> ';

		$xml = self::filter(new FilterEntry(creator: 'Nady', id: $id, dimension: 6));
		$this->assertStringContainsString($start . 'Dimension=RK19 (6)</li>', $xml);

		$xml = self::filter(new FilterEntry(creator: 'Nady', id: $id, channel: 'pvm', expires: time() + 3_630));
		$this->assertStringContainsString($start . 'Channel=PVM - expires in <duration seconds="3600"/></li>', $xml);
	}

	private static function filter(FilterEntry $entry): string {
		return self::render(B::ul()->add(self::controller()->renderFilter($entry)));
	}

	private static function controller(): HighnetController {
		$controller = new HighnetController();
		$controller->channels = ['PVM', 'Chat'];
		return $controller;
	}

	private static function message(): Message {
		return new Message(
			dimension: 5,
			bot_uid: 7,
			bot_name: 'Mybot',
			sender_uid: 12,
			sender_name: 'Nady',
			main: null,
			nick: null,
			sent: 1_800_000_000,
			channel: 'pvm',
			message: 'Hi',
		);
	}

	private static function render(Content $content): string {
		return trim((new AoXmlSerializer())->export(
			B::document($content),
			new RenderContext(new ArrayPlaceholderProvider([]))
		));
	}
}
