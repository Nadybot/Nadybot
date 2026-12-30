<?php declare(strict_types=1);

namespace Nadybot\Tests\PHPStan\Data;

use AO\Markup\Import\BbmlImporter;
use AO\Markup\InlineContent;
use Nadybot\Core\{CommandText, Markup, Markup\StoredText};

class TypedText {
	public function __construct(private Markup $markup) {
	}

	public function forbidden(string $typed): void {
		$this->markup->inlineBbml($typed);
		$this->markup->importExternal($typed);
		StoredText::fromBbml($typed);
		array_map(StoredText::fromBbml(...), [$typed]);
		html_entity_decode($typed);
		array_map(html_entity_decode(...), [$typed]);
		(new BbmlImporter())->import($typed);
		CommandText::toTemplate($typed);
	}

	public function allowed(string $typed, InlineContent $content): void {
		StoredText::fromContent($content);
		CommandText::toPlain($typed);
		CommandText::toContent($typed);
	}

	public function listed(string $typed): void {
		array_map(fn (string $text): string => html_entity_decode($text), [$typed]);
	}
}
