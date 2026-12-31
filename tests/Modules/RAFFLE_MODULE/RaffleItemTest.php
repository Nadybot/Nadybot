<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RAFFLE_MODULE;

use Nadybot\Modules\RAFFLE_MODULE\RaffleItem;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(RaffleItem::class)]
class RaffleItemTest extends TestCase {
	#[Test]
	public function storesTheAmountAndTheItemLinkWithItsQl(): void {
		$item = RaffleItem::fromString('3x <a href="itemref://1/2/300">Ofab Armor</a> + bonus');
		$this->assertSame(3, $item->amount);
		$this->assertSame('3x QL300 <item id="1/2" ql="300">Ofab Armor</item> + bonus', $item->toAoXml());
	}

	/** The game client escapes "<", ">" and "&" as entities */
	#[Test]
	public function readsTheEntitiesOfTheClient(): void {
		$item = RaffleItem::fromString('<a href="itemref://1/2/300">Tara &amp; Pande</a> &lt;3');
		$this->assertSame('QL300 <item id="1/2" ql="300">Tara &amp; Pande</item> &lt;3', $item->toAoXml());
	}

	#[Test]
	public function storesPlainText(): void {
		$this->assertSame('Ofab Armor', RaffleItem::fromString('Ofab Armor')->toAoXml());
	}
}
