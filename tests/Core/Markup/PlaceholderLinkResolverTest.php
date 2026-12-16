<?php declare(strict_types=1);

namespace Nadybot\Tests\Core\Markup;

use Nadybot\Core\Markup\PlaceholderLinkResolver;
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(PlaceholderLinkResolver::class)]
class PlaceholderLinkResolverTest extends TestCase {
	private const string ITEMS = 'https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}';

	#[Test]
	public function anItemUrlHasItsIdAndQl(): void {
		$resolver = new PlaceholderLinkResolver(self::ITEMS);
		$this->assertSame('https://auno.org/ao/db.php?id=150922&ql=10', $resolver->itemUrl(150_922, 150_922, 10));
	}

	#[Test]
	public function aNanoUrlHasNoQl(): void {
		$resolver = new PlaceholderLinkResolver(self::ITEMS);
		$this->assertSame('https://auno.org/ao/db.php?id=81839', $resolver->nanoUrl(81_839));
	}

	#[Test]
	public function withoutAnIconTemplateThereIsNoIconUrl(): void {
		$this->assertNull((new PlaceholderLinkResolver(self::ITEMS))->iconUrl(41_157));
	}

	#[Test]
	public function anIconUrlHasTheIcon(): void {
		$resolver = new PlaceholderLinkResolver(self::ITEMS, 'https://u2.auno.org/res/aoicons/{icon}.gif');
		$this->assertSame('https://u2.auno.org/res/aoicons/41157.gif', $resolver->iconUrl(41_157));
	}

	#[Test]
	public function anEmptyTemplateGivesNoUrl(): void {
		$resolver = new PlaceholderLinkResolver('', '');
		$this->assertNull($resolver->itemUrl(1, 1, 1));
		$this->assertNull($resolver->iconUrl(41_157));
	}
}
