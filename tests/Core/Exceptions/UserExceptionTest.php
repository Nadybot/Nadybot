<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Exceptions;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\BbmlExporter;
use Exception;
use Nadybot\Core\Exceptions\UserException;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(UserException::class)]
class UserExceptionTest extends TestCase {
	#[Test]
	public function stringsAreText(): void {
		$e = new UserException('No item <a> & <b> found.');
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$this->assertSame(
			'No item &lt;a&gt; &amp; &lt;b&gt; found.',
			(new BbmlExporter())->export(B::document($e->markup), $context)
		);
		$this->assertSame('No item <a> & <b> found.', $e->getMessage());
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
