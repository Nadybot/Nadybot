<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\PRIVATE_CHANNEL_MODULE;

use AO\Markup\{Build as B, Document};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Modules\PRIVATE_CHANNEL_MODULE\PrivateChannelController;
use Nadybot\Tests\Core\{CreatesMarkup, CreatesMessageHub};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(PrivateChannelController::class)]
class PrivateChannelControllerTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	#[Test]
	public function acceptsAWelcomeMessageWithOneLink(): void {
		$this->expectNotToPerformAssertions();
		$this->createController()->validateWelcomeMsg('welcome_msg_string', '', 'Welcome! <link>Read this</link> now.');
	}

	/** @return iterable<string,array{string,string}> */
	public static function invalidWelcomeMessages(): iterable {
		yield 'no link' => [
			'Welcome!',
			'Your message must contain a block of <strong>&lt;link&gt;&lt;/link&gt;</strong> which will then be a popup '.
				'with the actual welcome message. The link text sits between the tags, e.g. '.
				'<strong>&lt;link&gt;click me&lt;/link&gt;</strong>.',
		];
		yield 'two links' => [
			'<link>a</link> <link>b</link>',
			'Your message can only contain a single block of <strong>&lt;link&gt;&lt;/link&gt;</strong>.',
		];
		yield 'unknown tag' => ['<link>a</link> <highlight>b', 'Your text seems to be invalid AoXML.'];
		yield 'BBML in the link' => ['<link><red>a<end></link>', 'Your text seems to be invalid AoXML.'];
	}

	#[Test]
	#[DataProvider('invalidWelcomeMessages')]
	public function rejectsInvalidWelcomeMessages(string $message, string $expected): void {
		try {
			$this->createController()->validateWelcomeMsg('welcome_msg_string', '', $message);
		} catch (UserException $e) {
			$this->assertSame($expected, $this->render($e));
			return;
		}
		$this->fail('No UserException thrown');
	}

	/** @return iterable<string,array{string,string}> */
	public static function welcomeMessages(): iterable {
		yield 'only the link' => [
			'<link>Welcome to <myname/></link>!',
			'<popup window="window1">Welcome to <myname/></popup>! | Welcome to Nadybot',
		];
		yield 'text around the link' => [
			'Hi! <green>Read</green> <link><red>this</red></link>',
			'Hi! <green>Read</green> <popup window="window1"><red>this</red></popup> | this',
		];
		yield 'no link' => ['Hi!', '<popup window="window1">Welcome to Nadybot!</popup> | Welcome to Nadybot!'];
	}

	#[Test]
	#[DataProvider('welcomeMessages')]
	public function rendersTheWelcomeMessage(string $template, string $expected): void {
		$controller = $this->createController();
		$controller->welcomeMsgString = $template;
		$document = (new ReflectionMethod($controller, 'renderWelcomeMsg'))->invoke($controller, B::document('The rules'));
		$this->assertInstanceOf(Document::class, $document);
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$message = trim((new AoXmlSerializer())->export(new Document($document->body), $context));
		$this->assertCount(1, $document->windows);
		$window = array_values($document->windows)[0];
		$this->assertSame($expected, "{$message} | {$window->title}");
	}

	private function createController(): PrivateChannelController {
		$markup = $this->createMarkup();
		$controller = new PrivateChannelController();
		$this->setProperties($controller, ['markup' => $markup, 'config' => $this->configOf($markup)]);
		return $controller;
	}

	private function render(UserException $e): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($e->markup), $context));
	}
}
