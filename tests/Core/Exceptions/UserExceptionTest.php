<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Exceptions;

use AO\Markup\Build as B;
use Exception;
use Nadybot\Core\Exceptions\UserException;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(UserException::class)]
class UserExceptionTest extends TestCase {
	#[Test]
	public function stringsAreKeptAsTheyAre(): void {
		$e = new UserException('Error! <highlight>BBML<end>');
		$this->assertSame('Error! <highlight>BBML<end>', $e->markup);
		$this->assertSame('Error! <highlight>BBML<end>', $e->getMessage());
	}

	#[Test]
	public function markupIsKeptAndItsTextIsTheMessage(): void {
		$markup = B::format('Error! You must be at least level <strong>{level}</strong>.', level: 15);
		$e = new UserException($markup);
		$this->assertSame($markup, $e->markup);
		$this->assertSame('Error! You must be at least level 15.', $e->getMessage());
	}

	#[Test]
	public function codeAndPreviousStillWork(): void {
		$previous = new Exception('cause');
		$e = new UserException('Error', 3, $previous);
		$this->assertSame(3, $e->getCode());
		$this->assertSame($previous, $e->getPrevious());
	}
}
