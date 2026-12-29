<?php declare(strict_types=1);

namespace Nadybot\Modules\NEWS_MODULE;

use Nadybot\Core\Attributes\Event;
use Nadybot\Core\Events\SyncEvent;
use Nadybot\Core\Markup\StoredText;

/** Triggered whenever someone creates or modifies a news entry */
#[Event(mask: 'sync(news)')]
class SyncNewsEvent extends SyncEvent {
	/**
	 * @param int    $time   Unix timestamp when this was created
	 * @param string $name   Name of the character who created the entry
	 * @param string $news   Text of these news, as BBML
	 * @param string $uuid   UUID of these news
	 * @param bool   $sticky Set to true if this is pinned above all unpinned news
	 */
	public function __construct(
		public int $time,
		public string $name,
		public string $news,
		public string $uuid,
		public bool $sticky,
		?string $sourceBot=null,
		?int $sourceDimension=null,
		?bool $forceSync=null,
	) {
		parent::__construct($sourceBot, $sourceDimension, $forceSync);
	}

	public static function fromNews(News $news, ?bool $forceSync=null): self {
		return new self(
			time: $news->time,
			name: $news->name,
			news: StoredText::toBbml($news->news),
			uuid: $news->id->toString(),
			sticky: $news->sticky,
			forceSync: $forceSync,
		);
	}

	/**
	 * The columns of the news table
	 *
	 * @return array<string,int|string|bool>
	 *
	 * @phpstan-return array{"time":int, "name":string, "news":string, "id":string, "deleted":0, "sticky":bool}
	 */
	public function toData(): array {
		return [
			'time' => $this->time,
			'name' => $this->name,
			'news' => StoredText::fromBbml($this->news),
			'id' => $this->uuid,
			'deleted' => 0,
			'sticky' => $this->sticky,
		];
	}
}
