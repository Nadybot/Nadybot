<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\ParamClass;

use Nadybot\Core\ParamClass\PItem;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(PItem::class)]
class PItemTest extends TestCase {
	/** @return iterable<string,array{string}> */
	public static function pastedItems(): iterable {
		yield 'quoted' => ["<a href='itemref://270339/270338/77'>Miy's Melee Armor Cloak</a>"];
		yield 'entity in the name' => ['<a href=itemref://270339/270338/77>Miy&#39;s Melee Armor Cloak</a>'];
		yield 'escaped link' => ['&lt;a href=&#39;itemref://270339/270338/77&#39;&gt;Miy&#39;s Melee Armor Cloak&lt;/a&gt;'];
	}

	#[Test]
	#[DataProvider('pastedItems')]
	public function readsTheItemWithItsNameAsPlainText(string $pasted): void {
		$item = new PItem($pasted);
		$this->assertSame([270_339, 270_338, 77], [$item->getLowID(), $item->getHighID(), $item->getQL()]);
		$this->assertSame("Miy's Melee Armor Cloak", $item->getName());
	}

	#[Test]
	public function escapesTheNameInItsBbmlLink(): void {
		$item = new PItem('<a href=itemref://1/2/3>Tara &amp; Pande</a>');
		$this->assertSame('Tara & Pande', $item->getName());
		$this->assertSame("<a href='itemref://1/2/50'>Tara &amp; Pande</a>", $item->getLink(50));
	}
}
