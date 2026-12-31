<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\MASSMSG_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\MASSMSG_MODULE\MassMsgController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(MassMsgController::class)]
class MassMsgControllerTest extends TestCase {
	private const string ROW_ON = '[<on>On</on>] [<cmd label="Off">massmsgs off</cmd>]  Mass messages';
	private const string ROW_OFF = '[<cmd label="On">massmsgs on</cmd>] [<off>Off</off>]  Mass messages';

	#[Test]
	public function theOptInOutLinkOpensAWindowWithBothPreferenceRows(): void {
		$link = $this->controller()->getMassMsgOptInOutLink();
		$this->assertSame(<<<'EOXML'
<popup window="window1">[Preferences]</popup>

<window id="window1" title="Change your mass message preferences">
	<section title="Not interested?">
		Change your preferences:

		[<cmd label="On">massmsgs on</cmd>] [<cmd label="Off">massmsgs off</cmd>]  Mass messages
		[<cmd label="On">massinvites on</cmd>] [<cmd label="Off">massinvites off</cmd>]  Mass invites
	</section>
</window>
EOXML
			, $this->render(B::document($link)));
	}

	#[Test]
	public function theCurrentStateIsALabelAndTheOtherOptionALink(): void {
		$this->assertSame(self::ROW_ON, $this->prefRow('massmsgs', 'yes', 'Mass messages'));
		$this->assertSame(self::ROW_ON, $this->prefRow('massmsgs', null, 'Mass messages'));
		$this->assertSame(self::ROW_OFF, $this->prefRow('massmsgs', 'no', 'Mass messages'));
	}

	#[Test]
	public function rowLinksAreAlwaysLinksInMassMessages(): void {
		$this->assertSame(
			'[<cmd label="On">massmsgs on</cmd>] [<cmd label="Off">massmsgs off</cmd>]  Mass messages',
			$this->prefRowLinks('massmsgs', 'Mass messages'),
		);
	}

	#[Test]
	public function anEmptyMassMessageResultSendsTheCountsOnly(): void {
		$this->assertSame(
			'<success>Your message was sent to <strong>0</strong> people and read by '
			. '<strong>0</strong> people in the private channel.</success>',
			$this->render($this->massResultPopup([])),
		);
	}

	#[Test]
	public function aMassMessageResultDetailsOnePersonPerLine(): void {
		$this->assertSame(<<<'EOXML'
<success>Your message was sent to <strong>1</strong> person and read by <strong>1</strong> person in the private channel and by <strong>1</strong> person in the org chat. 1 person is blocking mass messages</success> :: <popup window="window1">Messaging details</popup>

<window id="window1" title="Messaging details">
	<section title="Result of your mass message">
		<dl>
			<dt>Regolus</dt><dd emphasised="false"><green>message sent</green></dd>
			<dt>Snarfblat</dt><dd emphasised="false"><red>blocked by preferences</red></dd>
			<dt>Tigress</dt><dd emphasised="false"><green>read in org</green></dd>
			<dt>Whosyourdaddy</dt><dd emphasised="false"><green>read in chat</green></dd>
		</dl>
	</section>
</window>
EOXML
			, $this->render($this->massResultPopup([
				'Whosyourdaddy' => MassMsgController::IN_CHAT,
				'Snarfblat' => MassMsgController::BLOCKED,
				'Regolus' => MassMsgController::SENT,
				'Tigress' => MassMsgController::IN_ORG,
			])));
	}

	/** An org reader adds its own sentence, without the blocking numbers */
	#[Test]
	public function anExtraOrgReaderExtendsTheSummary(): void {
		$this->assertSame(<<<'EOXML'
<success>Your message was sent to <strong>1</strong> person and read by <strong>1</strong> person in the private channel and by <strong>1</strong> person in the org chat.</success> :: <popup window="window1">Messaging details</popup>

<window id="window1" title="Messaging details">
	<section title="Result of your mass message">
		<dl>
			<dt>Regolus</dt><dd emphasised="false"><green>message sent</green></dd>
			<dt>Snarfblat</dt><dd emphasised="false"><green>read in chat</green></dd>
			<dt>Tigress</dt><dd emphasised="false"><green>read in org</green></dd>
		</dl>
	</section>
</window>
EOXML
			, $this->render($this->massResultPopup([
				'Snarfblat' => MassMsgController::IN_CHAT,
				'Regolus' => MassMsgController::SENT,
				'Tigress' => MassMsgController::IN_ORG,
			])));
	}

	private function controller(): MassMsgController {
		return new MassMsgController();
	}

	private function render(\AO\Markup\Content $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([
			'my_name' => 'Nady',
			'my_guild' => '',
		]));
		return trim((new AoXmlSerializer())->export($content, $context));
	}

	/** @return \AO\Markup\Document The AoXML document the private getMassResultPopup() renders */
	private function massResultPopup(array $result): \AO\Markup\Document {
		$controller = $this->controller();
		$method = new ReflectionMethod($controller, 'getMassResultPopup');
		$content = $method->invoke($controller, $result);
		if ($content instanceof \AO\Markup\Document) {
			return $content;
		}
		return B::document($content);
	}

	/** The rendered [On] [Off] row of one preference, current state coloured */
	private function prefRow(string $command, ?string $status, string $label): string {
		$controller = $this->controller();
		$method = new ReflectionMethod($controller, 'prefRow');
		$row = $method->invoke($controller, $command, $status, $label);
		return $this->render(B::document($row));
	}

	/** The rendered [On] [Off] row of links for one preference */
	private function prefRowLinks(string $command, string $label): string {
		$controller = $this->controller();
		$method = new ReflectionMethod($controller, 'prefRowLinks');
		$row = $method->invoke($controller, $command, $label);
		return $this->render(B::document($row));
	}
}
