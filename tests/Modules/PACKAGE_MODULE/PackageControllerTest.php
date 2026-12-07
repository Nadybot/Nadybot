<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\PACKAGE_MODULE;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\AoXmlSerializer;
use Nadybot\Modules\PACKAGE_MODULE\{Package, PackageController};
use PHPUnit\Framework\Attributes\{CoversClass, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(PackageController::class)]
class PackageControllerTest extends TestCase {
	private const string DESC_HTML = <<<'HTML'
<h1>SPAWNTIME_MODULE</h1>
<p>A Nadybot module to query &amp; manage respawn timers, with <em>emphasis</em>, <code>code</code> and a <a href="https://example.com">link</a>.</p>
<ul><li>First step: copy the files</li><li>Second step: restart</li></ul>
<pre>$ line one
  in &amp; out</pre>
<blockquote>wisdom</blockquote>
<unknown>nested <strong>text</strong> <br />break</unknown>
HTML;

	#[Test]
	public function rendersThePackageListAsSections(): void {
		$converter = $this->controller();
		$packages = [
			$this->makePackage(
				name: 'DEAD_MODULE',
				version: '9.9.9',
				botVersion: '^9.9.9',
				compatible: false,
				shortDescription: 'Nothing left',
			),
			// SPAWNTIME_MODULE is integrated into Nadybot and therefore built in
			$this->makePackage(state: 1),
			$this->makePackage(
				name: 'WEBBOT_MODULE',
				version: '2.0.0',
				botVersion: '^8.0.0',
				compatible: false,
				shortDescription: 'A web bot',
			),
			$this->makePackage(name: 'WEBBOT_MODULE', version: '1.0.0', shortDescription: 'A web bot'),
		];
		$this->assertSame(<<<'EOXML'
<popup window="window1">Available Packages (3)</popup>

<window id="window1" title="Available Packages (3)">
	<section title="DEAD_MODULE">
		Description: <strong>Nothing left</strong>
		Newest version: <strong>9.9.9</strong> [<cmd label="details">package info DEAD_MODULE</cmd>]
		Highest compatible version: <red>none (needs Nadybot ^9.9.9)</red>
	</section>

	<pagebreak/>

	<section title="SPAWNTIME_MODULE">
		Description: <strong>Query respawn timers</strong>
		Newest version: <strong>1.0.0</strong> [<cmd label="details">package info SPAWNTIME_MODULE</cmd>] <i>Included in Nadybot now</i>
	</section>

	<pagebreak/>

	<section title="WEBBOT_MODULE">
		Description: <strong>A web bot</strong>
		Newest version: <strong>2.0.0</strong> [<cmd label="details">package info WEBBOT_MODULE</cmd>]
		Highest compatible version: <strong>1.0.0</strong> [<cmd label="install">package install WEBBOT_MODULE 1.0.0</cmd>]
	</section>
</window>
EOXML
			, $this->render($converter->renderPackageList($packages)));
	}

	#[Test]
	public function rendersAnEmptyPackageListAsPlainMessage(): void {
		$this->assertSame(
			'There are currently no packages available for Nadybot.',
			$this->render($this->controller()->renderPackageList([]))
		);
	}

	#[Test]
	public function versionsOfOnePackageKeepHighestSupportedAndHighest(): void {
		$converter = $this->controller();
		// the API lists the newest version first, even if it is not compatible
		$fake = $this->makePackage(
			name: 'WEBBOT_MODULE',
			version: '2.0.0',
			botVersion: '^8.0.0',
			compatible: false,
			shortDescription: 'A web bot',
		);
		$fakeOld = $this->makePackage(name: 'WEBBOT_MODULE', version: '1.0.0', shortDescription: 'A web bot');
		$this->assertSame(<<<'EOXML'
<popup window="window1">Available Packages (1)</popup>

<window id="window1" title="Available Packages (1)">
	<section title="WEBBOT_MODULE">
		Description: <strong>A web bot</strong>
		Newest version: <strong>2.0.0</strong> [<cmd label="details">package info WEBBOT_MODULE</cmd>]
		Highest compatible version: <strong>1.0.0</strong> [<cmd label="install">package install WEBBOT_MODULE 1.0.0</cmd>]
	</section>
</window>
EOXML
			, $this->render($converter->renderPackageList([$fake, $fakeOld])));
	}

	#[Test]
	public function rendersDescriptionHtmlAndDetailFieldsInDetailWindow(): void {
		$package = $this->makePackage(version: '2.0.0', state: 1);
		$package->description = self::DESC_HTML;
		$this->assertSame(<<<'EOXML'
<popup window="window1">Details for SPAWNTIME_MODULE</popup>

<window id="window1" title="Details for SPAWNTIME_MODULE">
	<section title="SPAWNTIME_MODULE">
		A Nadybot module to query &amp; manage respawn timers, with <i>emphasis</i>, <strong>code</strong> and a <u><blue>link</blue></u>.

		<ul>
			<li>First step: copy the files</li>
			<li>Second step: restart</li>
		</ul>

		<pre>
$ line one
  in &amp; out
		</pre>

		&gt;&gt; wisdom

		nested <strong>text</strong>
		break
	</section>

	<section title="Details">
		<dl>
			<dt>Name</dt><dd>SPAWNTIME_MODULE</dd>
			<dt>Author</dt><dd>Nadyita</dd>
			<dt>Status</dt><dd>Included in Nadybot now</dd>
		</dl>
	</section>

	<section title="Available versions">
		<strong>2.0.0</strong>
		<strong>1.0.0</strong>
	</section>
</window>
EOXML
			, $this->render($this->packageDetail($package, $this->makePackage())));
	}

	#[Test]
	public function rendersDetailWindowForIncompatiblePackages(): void {
		$this->assertSame(
			'This package is not compatible with Nadybot.',
			$this->render($this->packageDetail())
		);
	}

	#[Test]
	public function rendersEmptyDescriptionAsEmptyDocument(): void {
		$this->assertSame('', $this->render($this->controller()->renderHTML('')));
		$this->assertSame('', $this->render($this->controller()->renderHTML('  ')));
	}

	#[Test]
	public function rendersASolitaryLineBreakAsItsOwnLine(): void {
		$this->assertSame('<br/>', $this->render($this->controller()->renderHTML('<br />')));
	}

	#[Test]
	public function rendersNestedListsAsNestedItems(): void {
		$this->assertSame(<<<'EOXML'
<ul>
	<li>
		Parent

		<ul>
			<li>sub1</li>
			<li>sub2</li>
		</ul>
	</li>
	<li>Two</li>
</ul>
EOXML
			, $this->render($this->controller()->renderHTML(
				'<ul><li>Parent<ul><li>sub1</li><li>sub2</li></ul></li><li>Two</li></ul>'
			)));
	}

	#[Test]
	public function rendersTheBlocksOfContainersAsBlocks(): void {
		$this->assertSame(<<<'EOXML'
<section title="Title">
	a

	<u>Sub</u>

	text after
</section>
EOXML
			, $this->render($this->controller()->renderHTML(
				'<div><h1>Title</h1><p>a</p><h3>Sub</h3>text after</div>'
			)));
	}

	#[Test]
	public function keepsTheLineBreaksOfInlineCode(): void {
		$this->assertSame(
			"<strong>x\ny</strong> and <i>z</i>",
			$this->render($this->controller()->renderHTML("<p><code>x\ny</code> and <em>z</em></p>"))
		);
	}

	#[Test]
	public function restoresTheLibxmlErrorHandling(): void {
		$previous = libxml_use_internal_errors(false);
		try {
			$this->controller()->renderHTML('<p>a</p>');
			$this->assertFalse(libxml_use_internal_errors());
		} finally {
			libxml_use_internal_errors($previous);
		}
	}

	private function controller(): PackageController {
		return new PackageController();
	}

	private function render(\AO\Markup\Content $content): string {
		$context = new RenderContext(new ArrayPlaceholderProvider([
			'my_name' => 'Nady',
			'my_guild' => '',
		]));
		return trim((new AoXmlSerializer())->export($content, $context));
	}

	private function makePackage(
		string $name='SPAWNTIME_MODULE',
		string $version='1.0.0',
		string $botVersion='^7.0.0',
		bool $compatible=true,
		int $state=0,
		string $shortDescription='Query respawn timers',
	): Package {
		return new Package(
			name: $name,
			description: '',
			short_description: $shortDescription,
			version: $version,
			author: 'Nadyita',
			bot_type: 'Nadybot',
			bot_version: $botVersion,
			github: null,
			requires: [],
			compatible: $compatible,
			state: $state,
		);
	}

	/** @return Document The AoXML document the private getPackageDetail() renders */
	private function packageDetail(Package ...$packages): Document {
		$converter = $this->controller();
		$method = new \ReflectionMethod($converter, 'getPackageDetail');
		return $method->invoke($converter, array_values($packages));
	}
}
