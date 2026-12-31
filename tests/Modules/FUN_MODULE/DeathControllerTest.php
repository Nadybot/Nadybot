<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\FUN_MODULE;

use Nadybot\Modules\FUN_MODULE\DeathController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

#[CoversClass(DeathController::class)]
class DeathControllerTest extends TestCase {
	/** @return iterable<string,array{string,string}> */
	public static function messages(): iterable {
		yield 'nothing to fill' => ['He is dead, Jim!', 'He is dead, Jim!'];
		yield 'counter' => ['Death *counter*, <red>*counter*</red>!', 'Death 12, <red>12</red>!'];
		yield 'line break' => ['One\nTwo', 'One<br/>Two'];
	}

	#[Test]
	#[DataProvider('messages')]
	public function fillsTheDeathMessage(string $message, string $expected): void {
		$method = new ReflectionMethod(DeathController::class, 'fillDeathMessage');
		$this->assertSame($expected, $method->invoke(null, $message, 12));
	}
}
