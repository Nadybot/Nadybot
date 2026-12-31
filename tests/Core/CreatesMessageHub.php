<?php declare(strict_types=1);

namespace Nadybot\Tests\Core;

use Nadybot\Core\{Collection, Markup, MessageHub, Nadybot, Registry};
use Nadybot\Core\Config\BotConfig;
use Nadybot\Core\Modules\ALTS\{AltsController, NickController};
use Nadybot\Core\Modules\MESSAGES\MessageHubController;
use Nadybot\Core\Routing\Source;
use PHPUnit\Framework\Attributes\After;

/** Builds a message hub that can render paths without a running bot; needs CreatesMarkup */
trait CreatesMessageHub {
	/** @var ?array<array-key,mixed> */
	private ?array $registered = null;

	#[After]
	protected function restoreRegistry(): void {
		if (isset($this->registered)) {
			(new \ReflectionProperty(Registry::class, 'repo'))->setValue(null, $this->registered);
			$this->registered = null;
		}
	}

	/**
	 * Fill the registry for classes that nothing is injected into, until the test is over
	 *
	 * @param array<string,object> $instances
	 */
	private function register(array $instances): void {
		$repo = new \ReflectionProperty(Registry::class, 'repo');
		$this->registered ??= (array)$repo->getValue();
		$repo->setValue(null, $instances);
	}

	private function createMessageHub(Markup $markup, string $senderFormat='{char}'): MessageHub {
		$config = $this->configOf($markup);
		MessageHub::$colors = new Collection();
		Source::$format = new Collection();
		$alts = $this->createStub(AltsController::class);
		$alts->method('getMainOf')->willReturnArgument(0);
		$nadybot = (new \ReflectionClass(Nadybot::class))->newInstanceWithoutConstructor();
		$this->setProperties($nadybot, ['config' => $config]);
		$controller = new MessageHubController();
		$controller->routedSenderFormat = $senderFormat;
		$hub = (new \ReflectionClass(MessageHub::class))->newInstanceWithoutConstructor();
		$this->setProperties($hub, [
			'config' => $config,
			'altsController' => $alts,
			'nickController' => $this->createStub(NickController::class),
			'msgHubCtrl' => $controller,
			'chatBot' => $nadybot,
		]);
		return $hub;
	}

	private function configOf(Markup $markup): BotConfig {
		$config = (new \ReflectionProperty($markup, 'config'))->getValue($markup);
		assert($config instanceof BotConfig);
		return $config;
	}
}
