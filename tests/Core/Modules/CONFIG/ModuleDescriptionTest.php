<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Modules\CONFIG;

use Nadybot\Core\{ClassLoader, Filesystem, Markup};
use Nadybot\Core\Modules\CONFIG\ConfigController;
use Nadybot\Tests\Core\CreatesMarkup;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigController::class)]
class ModuleDescriptionTest extends TestCase {
	use CreatesMarkup;

	private string $dir;

	private Markup $markup;

	protected function setUp(): void {
		$this->markup = $this->createMarkup(['symbol' => '!']);
		$this->dir = sys_get_temp_dir() . '/nadybot-' . bin2hex(random_bytes(8));
		mkdir($this->dir, 0o700);
	}

	protected function tearDown(): void {
		array_map(unlink(...), glob($this->dir . '/*') ?: []);
		rmdir($this->dir);
	}

	#[Test]
	public function readsAoXml(): void {
		file_put_contents($this->dir . '/README.aoxml', "Use <syntax>x &lt;a&gt;</syntax>,\nsee <url href=\"https://x.org\">https://x.org</url>\n");
		$controller = $this->controller();
		$document = $controller->getModuleDescriptionDocument('test_module');
		$this->assertNotNull($document);
		$this->assertStringContainsString('<syntax>x &lt;a', $this->markup->aoxml($document));
		$this->assertSame("Use !x &lt;a&gt;,\nsee https://x.org", $controller->getModuleDescription('TEST_MODULE'));
	}

	#[Test]
	public function readsBbmlOfOtherModules(): void {
		file_put_contents($this->dir . '/readme.txt', "Use <highlight><symbol>x &lt;a&gt;<end>,\nsee https://x.org");
		$controller = $this->controller();
		$document = $controller->getModuleDescriptionDocument('TEST_MODULE');
		$this->assertNotNull($document);
		$this->assertStringContainsString('<url href="https://x.org">', $this->markup->aoxml($document));
		$this->assertSame("Use !x &lt;a&gt;,\nsee https://x.org", $controller->getModuleDescription('TEST_MODULE'));
	}

	#[Test]
	public function prefersAoXml(): void {
		file_put_contents($this->dir . '/README.txt', 'old');
		file_put_contents($this->dir . '/README.aoxml', 'new');
		$this->assertSame('new', $this->controller()->getModuleDescription('TEST_MODULE'));
	}

	#[Test]
	public function modulesWithoutReadmeHaveNoDescription(): void {
		$this->assertNull($this->controller()->getModuleDescription('TEST_MODULE'));
		$this->assertNull($this->controller()->getModuleDescription('OTHER_MODULE'));
	}

	private function controller(): ConfigController {
		$classLoader = $this->createStub(ClassLoader::class);
		$classLoader->method('getModulePath')->willReturnCallback(
			fn (string $module): ?string => ($module === 'TEST_MODULE') ? $this->dir : null
		);
		$controller = new ConfigController();
		$this->setProperties($controller, [
			'classLoader' => $classLoader,
			'fs' => new Filesystem(\Amp\File\filesystem()),
			'markup' => $this->markup,
		]);
		return $controller;
	}
}
