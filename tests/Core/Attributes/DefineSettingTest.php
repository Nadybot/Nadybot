<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Attributes;

use Nadybot\Core\Attributes\DefineSetting;
use Nadybot\Core\Attributes\Setting\Number;
use Nadybot\Core\Modules\SYSTEM\SystemController;
use Nadybot\Core\Types\Dimension;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[CoversClass(DefineSetting::class)]
class DefineSettingTest extends TestCase {
	#[Test]
	public function aDimensionDefaultReplacesTheDefaultOnlyThere(): void {
		$setting = new Number(defaultValue: 5, dimensionDefaults: [Dimension::LostEden->value => 0]);
		$setting->applyDimensionDefault(Dimension::RK5->value);
		$this->assertSame(5, $setting->getValue());
		$setting->applyDimensionDefault(Dimension::LostEden->value);
		$this->assertSame(0, $setting->getValue());
	}

	#[Test]
	public function blobsAreLargerOnLostEden(): void {
		$property = new ReflectionProperty(SystemController::class, 'maxBlobSize');
		$setting = $property->getAttributes(Number::class)[0]->newInstance();
		$setting->defaultValue = $property->getDefaultValue();
		$setting->applyDimensionDefault(Dimension::RK5->value);
		$this->assertSame(7_500, $setting->getValue());
		$setting->applyDimensionDefault(Dimension::LostEden->value);
		$this->assertSame(16_000, $setting->getValue());
	}
}
