<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Modules\SYSTEM;

use Nadybot\Core\Modules\SYSTEM\LinkTemplates;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(LinkTemplates::class)]
final class LinkTemplatesTest extends TestCase {
	#[Test]
	public function onlyPlainPlaceholdersAreLeft(): void {
		$links = LinkTemplates::fromSettings(
			'https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}{!ql:&nano=1}',
			'https://u2.auno.org/res/aoicons/{icon}.gif',
		);
		$this->assertSame('https://auno.org/ao/db.php?id={id}&ql={ql}', $links->item);
		$this->assertSame('https://auno.org/ao/db.php?id={id}&nano=1', $links->nano);
		$this->assertSame('https://u2.auno.org/res/aoicons/{icon}.gif', $links->icon);
	}

	/** The first "?" belongs to the placeholder, the second one to the URL */
	#[Test]
	public function theQlCanBeTheWholeQuery(): void {
		$links = LinkTemplates::fromSettings('https://ao.tinkeringidiot.com/ao/items/{id}{?ql:?ql={ql}}', '');
		$this->assertSame('https://ao.tinkeringidiot.com/ao/items/{id}?ql={ql}', $links->item);
		$this->assertSame('https://ao.tinkeringidiot.com/ao/items/{id}', $links->nano);
	}

	#[Test]
	public function emptySettingsGiveNoLinks(): void {
		$this->assertSame(
			['item' => null, 'nano' => null, 'icon' => null],
			get_object_vars(LinkTemplates::fromSettings('', ''))
		);
	}
}
