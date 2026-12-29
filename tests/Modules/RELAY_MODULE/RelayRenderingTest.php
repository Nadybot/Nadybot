<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RELAY_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\{ClassSpec, EventType, FunctionParameter};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\Types\ParamType;
use Nadybot\Modules\RELAY_MODULE\{
	LayerParserException,
	QuickRelayController,
	RelayConfig,
	RelayController,
	RelayEvent,
	RelayLayer,
	RelayLayerArgument,
	RelayLayerExpressionParser,
	RelayRenderer,
	RelayStatus,
	RelayStatusType,
};
use Nadybot\Modules\RELAY_MODULE\Layer\Highway;
use Nadybot\Modules\RELAY_MODULE\Transport\Websocket;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RelayRenderer::class)]
#[CoversClass(RelayLayer::class)]
#[CoversClass(RelayStatus::class)]
#[CoversClass(RelayLayerExpressionParser::class)]
#[CoversClass(QuickRelayController::class)]
class RelayRenderingTest extends TestCase {
	#[Test]
	public function onlyComponentsWithParametersHaveDetails(): void {
		$xml = self::render(RelayRenderer::components([
			'websocket' => self::websocket(),
			'tell' => new ClassSpec('tell', self::class, "Uses\ntells.\n\nThey are slow."),
		], 'relay transport', 'transport')->asDocument());
		$this->assertStringContainsString('title="Available relay transports (2)"', $xml);
		$this->assertStringContainsString('websocket [<cmd label="details">relay list transport websocket</cmd>]', $xml);
		$this->assertMatchesRegularExpression('/<section title="tell">\s*Uses tells\.\n\s*They are slow\.\s*<\/section>/', $xml);
		$this->assertLessThan(strpos($xml, 'websocket ['), strpos($xml, 'title="tell"'));
	}

	#[Test]
	public function aComponentShowsItsParametersWithDefaults(): void {
		$xml = self::render(RelayRenderer::component(self::websocket())->asDocument());
		$this->assertMatchesRegularExpression('/<green>string<\/green> <strong>server<\/strong>\s*(<br\/>)?\s*<i>The URI<\/i>/', $xml);
		$this->assertStringContainsString('<green>string</green> <strong>authorization</strong> (optional, default=null)', $xml);
		$this->assertStringNotContainsString('secret', $xml);
	}

	#[Test]
	public function theEventConfigOffersTheOppositeState(): void {
		$relay = new RelayConfig(name: 'test');
		$relay->events = [new RelayEvent(relay_id: $relay->id, event: 'sync(cd)', incoming: true)];
		$xml = self::render(RelayRenderer::eventConfig($relay, [
			new EventType('sync(cd)', self::class, 'A countdown'),
		])->asDocument());
		$this->assertStringContainsString(
			'<on>Incoming</on> [<cmd label="disable">relay config test eventmod sync(cd) disable incoming</cmd>]',
			$xml
		);
		$this->assertStringContainsString(
			'<off>Outgoing</off> [<cmd label="enable">relay config test eventmod sync(cd) enable outgoing</cmd>]',
			$xml
		);
		$this->assertStringContainsString('<i>A countdown</i>', $xml);
	}

	#[Test]
	public function secretsAreOnlyInTheCommandThatCreatesTheRelay(): void {
		$relay = new RelayConfig(name: 'test');
		$layer = new RelayLayer(layer: 'aes', relay_id: $relay->id);
		$layer->arguments = [
			new RelayLayerArgument('password', 'a<b"c', $layer->id),
			new RelayLayerArgument('length', '5', $layer->id),
		];
		$this->assertSame('aes(password="a<b\"c", length=5)', $layer->toString());
		$this->assertSame(
			'<cmd label="aes">relay list layer aes</cmd>(password=&lt;hidden&gt;, length=5)',
			self::render($layer->render('layer', ['password']))
		);
	}

	#[Test]
	public function theStatusHasTheColorOfItsType(): void {
		$this->assertSame('<on>ready</on>', self::render((new RelayStatus(RelayStatusType::READY, 'ready'))->styled()));
		$this->assertSame('<off>a &lt; b</off>', self::render((new RelayStatus(RelayStatusType::ERROR, 'a < b'))->styled()));
	}

	#[Test]
	public function aParserErrorMarksThePosition(): void {
		try {
			(new RelayLayerExpressionParser())->parse(new RelayConfig(name: 'test'), 'websocket(server=) agcr()');
			$this->fail('No exception');
		} catch (LayerParserException $e) {
			$xml = self::render($e->markup);
			$this->assertStringContainsString('websocket(server=<red>)</red> agcr()', $xml);
			$this->assertStringContainsString('expected: <strong>', $xml);
			$this->assertStringContainsString(', found: <strong>', $xml);
			$this->assertStringNotContainsString('<', $e->getMessage());
		}
	}

	/** @return iterable<string,array{array<string,string>,string}> */
	public static function wrongParameters(): iterable {
		yield 'missing' => [[], 'Missing required argument <strong>server</strong> to <strong>websocket</strong>.'];
		yield 'unknown' => [
			['server' => 'wss://a.b', 'x' => '1', 'y' => '2'],
			'Unknown parameters <kbd>x</kbd> and <kbd>y</kbd> to <strong>websocket</strong>.',
		];
		yield 'invalid' => [
			['server' => 'http://a.b'],
			'There was an error setting up the websocket layer: <kbd>http</kbd> is not a valid schema. Valid are ws and wss.',
		];
	}

	/** @param array<string,string> $params */
	#[Test]
	#[DataProvider('wrongParameters')]
	public function wrongParametersAreExplained(array $params, string $expected): void {
		try {
			(new RelayController())->getRelayLayer('websocket', $params, self::websocket());
			$this->fail('No exception');
		} catch (UserException $e) {
			$this->assertSame($expected, self::render($e->markup));
		}
	}

	#[Test]
	public function shortHighwayRoomsAreRefused(): void {
		$this->expectException(UserException::class);
		$this->expectExceptionMessage('room must be at least 32 characters long.');
		new Highway(['short']);
	}

	#[Test]
	public function theHintToHideOnlineMessagesIsOnlyForSharedOnlineLists(): void {
		$quickRelay = new QuickRelayController();
		$xml = self::render($quickRelay->getRouteInformation('test', true));
		$this->assertStringContainsString('<strong><symbol/>route add relay(test) &lt;-&gt; aoorg</strong>', $xml);
		$this->assertStringContainsString('if-has-prefix(prefix="-")', $xml);
		$this->assertStringContainsString('remove-online-messages()', $xml);
		$this->assertStringNotContainsString('remove-online-messages()', self::render($quickRelay->getRouteInformation('test')));
	}

	private static function websocket(): ClassSpec {
		return new ClassSpec('websocket', Websocket::class, 'Uses websockets.', [
			new FunctionParameter('server', ParamType::String, 'The URI'),
			new FunctionParameter('authorization', ParamType::Secret, 'A password', false),
		]);
	}

	private static function render(Content $content): string {
		return trim((new AoXmlSerializer())->export(
			B::document($content),
			new RenderContext(new ArrayPlaceholderProvider([]))
		));
	}
}
