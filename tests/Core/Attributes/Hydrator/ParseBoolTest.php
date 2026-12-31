<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Attributes\Hydrator;

use EventSauce\ObjectHydrator\ObjectMapperUsingReflection;
use Nadybot\Core\Attributes\Hydrator\ParseBool;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(ParseBool::class)]
class ParseBoolTest extends TestCase {
	/** @return iterable<string,array{mixed,?bool}> */
	public static function values(): iterable {
		yield 'on' => ['on', true];
		yield 'yes' => ['yes', true];
		yield 'Yes' => ['Yes', true];
		yield '"1"' => ['1', true];
		yield '1' => [1, true];
		yield '"true"' => ['true', true];
		yield 'true' => [true, true];
		yield 'off' => ['off', false];
		yield 'no' => ['no', false];
		yield '0' => [0, false];
		yield '"false"' => ['false', false];
		yield 'false' => [false, false];
		yield 'empty' => ['', false];
		yield 'not set' => [null, null];
	}

	#[Test]
	#[DataProvider('values')]
	public function readsSwitches(mixed $value, ?bool $expected): void {
		$this->assertSame($expected, (new ParseBool())->cast($value, new ObjectMapperUsingReflection()));
	}
}
