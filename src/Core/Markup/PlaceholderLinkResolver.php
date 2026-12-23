<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\Context\LinkResolver;
use Nadybot\Core\Text;

/**
 * Builds URLs for game objects from templates with placeholders
 *
 * The templates are the ones of the settings, like `item_website` in Discord, so
 * they use Nadybot's `{token}`, `{?token:text}` and `{!token}` placeholders.
 */
final class PlaceholderLinkResolver implements LinkResolver {
	/**
	 * @param string  $template     The URL template, like
	 *                              `https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}`
	 * @param ?string $iconTemplate The URL template of item icons, like
	 *                              `https://u2.auno.org/res/aoicons/{icon}.gif`;
	 *                              null if the target shows no icons
	 */
	public function __construct(
		private string $template,
		private ?string $iconTemplate=null,
	) {
	}

	public function itemUrl(int $lowId, int $highId, int $ql): ?string {
		$url = Text::renderPlaceholders($this->template, ['id' => $lowId, 'ql' => $ql]);
		return $url === '' ? null : $url;
	}

	public function nanoUrl(int $id): ?string {
		$url = Text::renderPlaceholders($this->template, ['id' => $id]);
		return $url === '' ? null : $url;
	}

	public function iconUrl(int $icon): ?string {
		if ($this->iconTemplate === null) {
			return null;
		}
		$url = Text::renderPlaceholders($this->iconTemplate, ['icon' => $icon]);
		return $url === '' ? null : $url;
	}
}
