<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\WORLDBOSS_MODULE;

use Nadybot\Core\Exceptions\UserException;
use Nadybot\Modules\WORLDBOSS_MODULE\GauntletBuffController;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(GauntletBuffController::class)]
class GauntletBuffControllerTest extends TestCase {
	#[Test]
	public function refusesTimesThatAreNoBudatimes(): void {
		$this->expectException(UserException::class);
		$this->expectExceptionMessage("'30m <foo>' is not a list of budatimes.");
		(new GauntletBuffController())->validateGaubuffTimes('gaubuff_times', '30m 10m', '30m <foo>');
	}

	#[Test]
	public function refusesTimesInAscendingOrder(): void {
		$this->expectException(UserException::class);
		$this->expectExceptionMessage('descending order');
		(new GauntletBuffController())->validateGaubuffTimes('gaubuff_times', '30m 10m', '10m 30m');
	}

	#[Test]
	public function acceptsTimesInDescendingOrder(): void {
		$this->expectNotToPerformAssertions();
		(new GauntletBuffController())->validateGaubuffTimes('gaubuff_times', '30m 10m', '1h 30m 10m');
	}
}
