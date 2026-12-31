<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RELAY_MODULE;

use AO\Markup\{Build as B, Document, InlineContent};
use Nadybot\Core\Config\BotConfig;
use Nadybot\Core\{EventManager, Markup, MessageHub, Nadybot};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\Routing\{Character, RoutableEvent, Source};
use Nadybot\Core\Routing\Events\Online;
use Nadybot\Modules\ONLINE_MODULE\OnlineController;
use Nadybot\Modules\RELAY_MODULE\{Relay, RelayClients, RelayMessage};
use Nadybot\Modules\RELAY_MODULE\RelayProtocol\{AgcrProtocol, GcrProtocol, Tyrbot, GrcV1Protocol, GrcV2Protocol, NadyNative, RelayProtocolInterface};
use Nadybot\Tests\Core\{CreatesMarkup, CreatesMessageHub};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** What the relay protocols send must not change, because other bots parse it */
#[CoversClass(AgcrProtocol::class)]
#[CoversClass(GrcV1Protocol::class)]
#[CoversClass(GrcV2Protocol::class)]
#[CoversClass(NadyNative::class)]
class RelayProtocolTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	private Markup $markup;
	private MessageHub $messageHub;
	private BotConfig $config;

	/** @return iterable<string,array{RelayProtocolInterface,string,string}> Protocol, sent message, sent event */
	public static function protocols(): iterable {
		yield 'agcr' => [
			new AgcrProtocol(),
			'!agcr [Team & Co] [Guest] <a href=user://Nady>Nady</a>: Hi',
			'!agcr [Team & Co] [Guest] <a href=user://Nady>Nady</a>: Nady is online',
		];
		yield 'agcr with a single hop' => [
			new AgcrProtocol(forceSingleHop: true, sendUserLinks: false),
			'!agcr [Team & Co Guest] Nady: Hi',
			'!agcr [Team & Co Guest] Nady: Nady is online',
		];
		yield 'grc v1' => [
			new GrcV1Protocol(),
			'grc [Team & Co] [Guest] <a href=user://Nady>Nady</a>: Hi',
			'grc [Team & Co] [Guest] <a href=user://Nady>Nady</a>: Nady is online',
		];
		yield 'grc v2' => [
			new GrcV2Protocol(),
			'grc <v2><relay_guild_tag_color>[Team & Co]</end> <relay_guest_tag_color>[Nadybot]</end> <a href=user://Nady>Nady</a>: <relay_guest_color>Hi</end>',
			'grc <v2><relay_guild_tag_color>[Team & Co]</end> <relay_guest_tag_color>[Nadybot]</end> <a href=user://Nady>Nady</a>: <relay_guest_color>Nady is online</end>',
		];
	}

	#[Test]
	#[DataProvider('protocols')]
	public function theTextOnTheWireStaysTheSame(RelayProtocolInterface $protocol, string $message, string $event): void {
		$this->inject($protocol);
		$routed = $this->markup->routableMessage(B::text('Hi'));
		$this->assertSame([$message], $protocol->send($this->from($routed)));
		$this->assertSame([$event], $protocol->send($this->from($this->online(B::text('Nady is online')))));
	}

	/** @return iterable<string,array{RelayProtocolInterface,string}> Protocol, sent message */
	public static function protocolsWithStyles(): iterable {
		yield 'agcr' => [
			new AgcrProtocol(),
			'!agcr [Team & Co] [Guest] <a href=user://Nady>Nady</a>: <font color=#FFFFFF>Hi</font> &amp; bye from Nadybot',
		];
		yield 'grc v1' => [
			new GrcV1Protocol(),
			'grc [Team & Co] [Guest] <a href=user://Nady>Nady</a>: <font color=#FFFFFF>Hi</font> &amp; bye from Nadybot',
		];
		yield 'grc v2' => [
			new GrcV2Protocol(),
			'grc <v2><relay_guild_tag_color>[Team & Co]</end> <relay_guest_tag_color>[Nadybot]</end> <a href=user://Nady>Nady</a>: <relay_guest_color><font color=#FFFFFF>Hi</font> &amp; bye from Nadybot</end>',
		];
		yield 'gcr' => [
			new GcrProtocol(),
			'gcr ##relay_channel##[Team & Co]##end## ##relay_channel##[Nadybot]##end## ##relay_name##Nady:##end## ##relay_message##<font color=#FFFFFF>Hi</font> &amp; bye from Nadybot##end##',
		];
		yield 'tyrbot' => [
			new Tyrbot(),
			'{"type":"message","message":"<highlight>Hi<end> &amp; bye from Nadybot","user":{"name":"Nady","id":1},"source":{"name":"Team & Co","server":5,"type":"priv","channel":"Nadybot"}}',
		];
		yield 'nadynative' => [
			new NadyNative(),
			'{"path":[{"server":5,"type":"aoorg","name":"Team & Co","label":null},{"server":5,"type":"aopriv","name":"Nadybot","label":null}],"routeSilently":false,"data":"<highlight>Hi<end> &amp; bye from Nadybot","char":{"dimension":5,"name":"Nady","id":1},"type":"message"}',
		];
	}

	#[Test]
	#[DataProvider('protocolsWithStyles')]
	public function stylesArePutOnTheWireAsBefore(RelayProtocolInterface $protocol, string $message): void {
		$this->inject($protocol);
		$routed = $this->markup->routableMessage(B::text(B::strong('Hi'), ' & bye from ', B::myname()));
		$this->assertSame([$message], $protocol->send($this->from($routed)));
	}

	/** @return iterable<string,array{RelayProtocolInterface}> */
	public static function protocolsWithPages(): iterable {
		yield 'agcr' => [new AgcrProtocol()];
		yield 'grc v1' => [new GrcV1Protocol()];
		yield 'grc v2' => [new GrcV2Protocol()];
		yield 'gcr' => [new GcrProtocol()];
		yield 'tyrbot' => [new Tyrbot()];
	}

	#[Test]
	#[DataProvider('protocolsWithPages')]
	public function longPopupsAreSentAsSeveralPages(RelayProtocolInterface $protocol): void {
		$this->markup = $this->createMarkup(['max_blob_size' => 300]);
		$this->inject($protocol);
		$list = B::ul();
		for ($i = 1; $i <= 20; $i++) {
			$list->addItem(B::strong("Row {$i}."));
		}
		$message = B::text('Hi ', B::window('Long')->add($list)->link('open'));
		$packets = $protocol->send($this->from($this->markup->routableMessage($message)));
		$this->assertGreaterThan(1, count($packets));
		for ($i = 1; $i <= 20; $i++) {
			$this->assertSame(1, substr_count(implode('', $packets), "Row {$i}."));
		}
	}

	#[Test]
	#[DataProvider('protocolsWithPages')]
	public function pagesForOtherBotsStaySmallWithALargeBlobSize(RelayProtocolInterface $protocol): void {
		$this->markup = $this->createMarkup(['max_blob_size' => 16_000]);
		$this->inject($protocol);
		$list = B::ul();
		for ($i = 1; $i <= 500; $i++) {
			$list->addItem("This is row number {$i}.");
		}
		$message = B::text('Hi ', B::window('Long')->add($list)->link('open'));
		$this->assertCount(1, $this->markup->aoml($message));
		$packets = $protocol->send($this->from($this->markup->routableMessage($message)));
		$this->assertGreaterThan(1, count($packets));
		foreach ($packets as $packet) {
			// The protocol adds the path and the sender, and JSON escapes every line break
			$this->assertLessThan(9_000, strlen($packet));
		}
	}

	#[Test]
	public function nadyNativeSendsTheMessagesOfEventsAsBbml(): void {
		$protocol = $this->inject(new NadyNative());
		$event = $this->from($this->online(B::text(B::strong('Nady'), ' is ', B::on('online'), ' at ', B::myname())));
		[$json] = $protocol->send($event);
		$data = json_decode($json, true);
		$this->assertSame('<highlight>Nady<end> is <on>online<end> at Nadybot', $data['data']['message']);
		$this->assertSame('Nady', $data['data']['main']);
		$this->assertTrue($data['data']['renderPath']);
		$this->assertInstanceOf(Online::class, $event->data);
		$this->assertNotNull($event->data->message, 'The original event is unchanged');

		[$json] = $protocol->send($this->from($this->online(null)));
		$this->assertNull(json_decode($json, true)['data']['message']);
	}

	#[Test]
	public function nadyNativeReadsTheMessagesOfEvents(): void {
		$onlineController = $this->createStub(OnlineController::class);
		$protocol = $this->inject(new NadyNative());
		$this->setProperties($protocol, ['onlineController' => $onlineController]);
		$packages = $protocol->send($this->from($this->online(B::text(B::strong('Nady'), ' & Co'))));
		$message = new RelayMessage();
		$message->packages = $packages;
		$message->sender = 'Otherbot';
		$event = $protocol->receive($message);
		$this->assertInstanceOf(Online::class, $event?->data);
		$this->assertNotNull($event->data->message);
		$this->assertSame('<strong>Nady</strong> &amp; Co', $this->markup->filterText($event->data->message));
	}

	#[Test]
	public function nadyNativeSendsAoXmlOnceEveryoneUnderstandsIt(): void {
		[$protocol, $clients] = $this->nadyNative();
		$message = B::text(B::strong('Hi'), ' from ', B::myname(), ': ', B::cmd('help', 'Help'));
		$send = fn (): array => json_decode($protocol->send($this->from($this->markup->routableMessage($message)))[0], true);
		$clients->setRoom('room', 'new');
		$bbml = "<highlight>Hi<end> from Nadybot: <a href='chatcmd:///tell Nadybot !help'>Help</a>";
		$this->assertSame($bbml, $send()['data']);
		$this->assertArrayNotHasKey('v', $send());

		$this->receive($protocol, 'new', '{"type":"online_list","online":[],"versions":[1,2,3]}');
		$this->assertSame(2, $send()['v']);
		$this->assertSame(
			'<strong>Hi</strong> from Nadybot: <client command="/tell Nadybot !help">Help</client>',
			$send()['data']
		);

		$clients->join('old', 'room');
		$this->assertSame($bbml, $send()['data'], 'Back to version 1 before the new bot said anything');
		$this->receive($protocol, 'old', '{"type":"online_list","online":[]}');
		$this->assertSame($bbml, $send()['data']);
		$clients->leave('old', 'room');
		$this->assertSame(2, $send()['v']);
	}

	#[Test]
	public function nadyNativeAnnouncesItsVersions(): void {
		foreach ([[null, [1, 2]], [1, [1]], [2, [1, 2]]] as [$version, $expected]) {
			[$protocol] = $this->nadyNative($version);
			$packets = array_map(static fn (string $json): array => json_decode($json, true), $protocol->init(static function (): void {
			}));
			$this->assertSame(['online_list', 'online_list_request'], array_column($packets, 'type'));
			$this->assertSame([$expected, $expected], array_column($packets, 'versions'));
			$this->assertSame([], $packets[0]['online'], 'sync-online is off');
		}
	}

	#[Test]
	public function nadyNativeReadsBothVersionsButNoUnknownOnes(): void {
		[$protocol] = $this->nadyNative(1);
		$read = function (string $json) use ($protocol): ?string {
			$data = $this->receive($protocol, 'x', $json)?->data;
			return ($data instanceof Document) ? $this->markup->filterText($data) : null;
		};
		$this->assertSame('<strong>a</strong> &amp; b', $read('{"type":"message","data":"<highlight>a<end> & b"}'));
		$this->assertSame('<strong>a</strong> &amp; b', $read('{"v":2,"type":"message","data":"<strong>a</strong> &amp; b"}'));
		$this->assertNull($read('{"v":3,"type":"message","data":"x"}'));
		$this->assertNull($read('{"v":"2","type":"message","data":"x"}'));
	}

	#[Test]
	public function nadyNativeSendsTheMessagesOfEventsAsAoXml(): void {
		[$sender] = $this->nadyNative(2);
		$message = B::text(B::strong('Nady'), ' is ', B::on('online'), ' at ', B::myname());
		[$json] = $sender->send($this->from($this->online($message)));
		$data = json_decode($json, true);
		$this->assertSame(2, $data['v']);
		$this->assertSame('<strong>Nady</strong> is <on>online</on> at Nadybot', $data['data']['message']);

		$receiver = $this->inject(new NadyNative());
		$this->setProperties($receiver, ['onlineController' => $this->createStub(OnlineController::class)]);
		$event = $this->receive($receiver, 'x', $json);
		$this->assertInstanceOf(Online::class, $event?->data);
		$this->assertNotNull($event->data->message);
		$this->assertSame($data['data']['message'], $this->markup->filterText($event->data->message));
	}

	/** Other bots must not be able to collect the IP addresses of the users of the web UI */
	#[Test]
	public function nadyNativeNeverReceivesImagesFromTheWeb(): void {
		[$sender] = $this->nadyNative(2);
		[$json] = $sender->send($this->from($this->online(B::text('IMAGE'))));
		$image = json_encode('<img src="https://example.com/a.png" alt="Map"/>', \JSON_THROW_ON_ERROR);
		$json = str_replace('"IMAGE"', $image, $json, $count);
		$this->assertSame(1, $count);

		$receiver = $this->inject(new NadyNative());
		$this->setProperties($receiver, ['onlineController' => $this->createStub(OnlineController::class)]);
		$event = $this->receive($receiver, 'x', $json);
		$this->assertInstanceOf(Online::class, $event?->data);
		$this->assertNotNull($event->data->message);
		$this->assertSame(
			'[<url href="https://example.com/a.png">Map</url>]',
			$this->markup->filterText($event->data->message)
		);
	}

	#[Test]
	public function nadyNativeTellsWhoHoldsTheRelayBack(): void {
		[$protocol, $clients] = $this->nadyNative(syncOnline: true);
		$describe = fn (): string => $this->markup->filterText($protocol->describeVersion());
		$this->assertSame('<strong>1</strong>, because it is not known who is in the relay', $describe());
		$clients->setRoom('room', 'a', 'b', 'c');
		$this->receive($protocol, 'a', '{"type":"online_list","online":[{"path":[{"type":"aoorg","name":"Org"},{"type":"aopriv","name":"Oldbot"}],"users":[]}]}');
		$this->receive($protocol, 'b', '{"type":"online_list","online":[],"versions":[1,2]}');
		$this->assertSame(
			'<strong>1</strong>, because version 2 is not supported by <strong>Oldbot</strong> and 1 other bot',
			$describe()
		);
		$clients->leave('a', 'room');
		$clients->leave('c', 'room');
		$this->assertSame('<strong>2</strong>', $describe());

		[$fixed] = $this->nadyNative(2);
		$this->assertSame('<strong>2</strong> (fixed)', $this->markup->filterText($fixed->describeVersion()));
	}

	#[Test]
	public function nadyNativeRejectsUnknownVersions(): void {
		$this->expectException(UserException::class);
		new NadyNative(version: 3);
	}

	protected function setUp(): void {
		$this->markup = $this->createMarkup();
		$this->messageHub = $this->createMessageHub($this->markup);
		$this->config = $this->configOf($this->markup);
		$this->register(['botconfig' => $this->config, 'markup' => $this->markup]);
	}

	/** @return array{NadyNative,RelayClients} */
	private function nadyNative(?int $version=null, bool $syncOnline=false): array {
		$protocol = new NadyNative(syncOnline: $syncOnline, version: $version);
		$this->inject($protocol);
		$this->setProperties($protocol, ['eventManager' => $this->createStub(EventManager::class)]);
		$clients = new RelayClients();
		$relay = $this->createStub(Relay::class);
		$relay->name = 'test';
		$relay->clients = $clients;
		$protocol->setRelay($relay);
		return [$protocol, $clients];
	}

	private function receive(RelayProtocolInterface $protocol, string $sender, string $packet): ?RoutableEvent {
		return $protocol->receive(new RelayMessage(sender: $sender, packages: [$packet]));
	}

	private function online(?InlineContent $message): RoutableEvent {
		return new RoutableEvent(RoutableEvent::TYPE_EVENT, data: new Online(
			char: new Character('Nady', 1),
			main: 'Nady',
			message: isset($message) ? B::document($message) : null,
		));
	}

	private function from(RoutableEvent $event): RoutableEvent {
		$event->path = [new Source(Source::ORG, 'Team & Co'), new Source(Source::PRIV, 'Nadybot')];
		return $event->setCharacter(new Character('Nady', 1, 5));
	}

	private function inject(RelayProtocolInterface $protocol): RelayProtocolInterface {
		$values = ['logger' => new NullLogger(), 'markup' => $this->markup, 'messageHub' => $this->messageHub, 'config' => $this->config, 'chatBot' => $this->createStub(Nadybot::class)];
		foreach ($values as $name => $value) {
			if (property_exists($protocol, $name)) {
				$this->setProperties($protocol, [$name => $value]);
			}
		}
		$relay = $this->createStub(Relay::class);
		$relay->name = 'test';
		$relay->clients = new RelayClients();
		$protocol->setRelay($relay);
		return $protocol;
	}
}
