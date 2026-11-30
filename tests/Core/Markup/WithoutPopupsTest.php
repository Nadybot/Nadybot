<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use AO\Markup\Build as B;
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AomlExporter;
use Nadybot\Core\Markup\WithoutPopups;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(WithoutPopups::class)]
class WithoutPopupsTest extends TestCase {
	#[Test]
	public function popupLinksBecomeTheirTextAndWindowsAreDropped(): void {
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$document = B::document(
			'Nady logged on :: ',
			B::window('Details')->add('Level 220')->link('details'),
			' ',
			B::strong('more'),
		);
		$result = (new WithoutPopups())->transform($document, $context);
		$this->assertSame([], $result->windows);
		$this->assertSame(
			'Nady logged on :: details <font color=#FFFFFF>more</font>',
			(new AomlExporter())->export($result, $context)
		);
	}
}
