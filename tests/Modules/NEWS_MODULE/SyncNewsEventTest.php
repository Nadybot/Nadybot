<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\NEWS_MODULE;

use Nadybot\Modules\NEWS_MODULE\{News, SyncNewsEvent};
use Nadybot\Tests\Core\{CreatesMarkup, CreatesMessageHub};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(SyncNewsEvent::class)]
class SyncNewsEventTest extends TestCase {
	use CreatesMarkup;
	use CreatesMessageHub;

	/** Other bots only know BBML */
	#[Test]
	public function newsAreSyncedAsBbml(): void {
		$this->register(['botconfig' => $this->configOf($this->createMarkup())]);
		$text = 'WTB <item id="1/2" ql="3">Pen</item> &lt;3 <strong>now</strong>';
		$news = new News(time: 1, name: 'Nady', news: $text, sticky: true, deleted: false);
		$event = SyncNewsEvent::fromNews($news, true);
		$this->assertSame("WTB <a href='itemref://1/2/3'>Pen</a> &lt;3 <highlight>now<end>", $event->news);
		$this->assertTrue($event->forceSync);
		$this->assertSame([
			'time' => 1,
			'name' => 'Nady',
			'news' => $text,
			'id' => $news->id->toString(),
			'deleted' => 0,
			'sticky' => true,
		], $event->toData());
	}
}
