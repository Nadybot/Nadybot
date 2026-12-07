<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\PRIVATE_CHANNEL_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Modules\PRIVATE_CHANNEL_MODULE\PrivateChannelController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(PrivateChannelController::class)]
class PrivateChannelControllerTest extends TestCase {
	#[Test]
	public function acceptsAWelcomeMessageWithOneLink(): void {
		$this->expectNotToPerformAssertions();
		(new PrivateChannelController())->validateWelcomeMsg('welcome_msg_string', '', 'Welcome! <link>Read this</link> now.');
	}

	/** @return iterable<string,array{string,string}> */
	public static function invalidWelcomeMessages(): iterable {
		yield 'escaped tags' => [
			'&lt;link&gt;click&lt;/link&gt;',
			'You have to use <strong><symbol/>htmldecode settings save ...</strong> if your settings '.
				'contain tags like &lt;link&gt;, because the AO client escapes the tags. This command is part of the DEV_MODULE.',
		];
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
		yield 'unbalanced brackets' => [
			'<link>a</link> <',
			'Your text seems to be invalid HTML.',
		];
	}

	#[Test]
	#[DataProvider('invalidWelcomeMessages')]
	public function rejectsInvalidWelcomeMessages(string $message, string $expected): void {
		try {
			(new PrivateChannelController())->validateWelcomeMsg('welcome_msg_string', '', $message);
		} catch (UserException $e) {
			$this->assertSame($expected, $this->render($e));
			return;
		}
		$this->fail('No UserException thrown');
	}

	private function render(UserException $e): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		return trim((new AoXmlSerializer())->export(B::document($e->markup), $context));
	}
}
