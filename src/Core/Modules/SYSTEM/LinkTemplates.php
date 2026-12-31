<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

use Nadybot\Core\Text;

/** The configured URLs of items, nanos and icons, with placeholders to replace */
class LinkTemplates {
	/**
	 * @param ?string $item The URL of an item, with {id} and {ql}, or null to not link items
	 * @param ?string $nano The URL of a nano, with {id}, or null to not link nanos
	 * @param ?string $icon The URL of the image of an icon, with {icon}, or null to not show icons
	 */
	public function __construct(
		public ?string $item,
		public ?string $nano,
		public ?string $icon,
	) {
	}

	/**
	 * Resolve the conditions like `{?ql:…}` in the templates of the settings
	 *
	 * Only plain placeholders are left, so whoever uses them only needs to replace these.
	 */
	public static function fromSettings(string $itemWebsite, string $iconWebsite): self {
		return new self(
			item: self::resolve($itemWebsite, ['id' => '{id}', 'ql' => '{ql}']),
			nano: self::resolve($itemWebsite, ['id' => '{id}']),
			icon: self::resolve($iconWebsite, ['icon' => '{icon}']),
		);
	}

	/** @param array<string,string> $tokens */
	private static function resolve(string $template, array $tokens): ?string {
		$url = Text::renderPlaceholders($template, $tokens);
		return $url === '' ? null : $url;
	}
}
