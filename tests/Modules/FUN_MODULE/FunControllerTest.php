<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\FUN_MODULE;

use DOMDocument;
use Nadybot\Modules\FUN_MODULE\FunController;
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(FunController::class)]
class FunControllerTest extends TestCase {
	/** @return iterable<string,array{string,?array{string,string,string},string}> */
	public static function conditions(): iterable {
		yield 'no condition' => ['Hello there', null, 'Hello there'];
		yield 'one word' => ['prof=doc', null, 'prof=doc'];
		yield 'equals' => ["prof=doc What's up?", ['prof', '=', 'doc'], "What's up?"];
		yield 'not equal' => ['prof!=enf Blame them', ['prof', '!=', 'enf'], 'Blame them'];
		yield 'less than' => ['counter&lt;10 Go on', ['counter', '<', '10'], 'Go on'];
		yield 'greater than' => ['counter&gt;10 Stop <red>it</red>', ['counter', '>', '10'], 'Stop <red>it</red>'];
		yield 'preformatted' => ["<pre>\nname=Nady a  b\n</pre>", ['name', '=', 'Nady'], "<pre>\na  b\n</pre>"];
		yield 'starts with an item' => ['<item id="1/2" ql="3">Pen</item> for you', null, '<item id="1/2" ql="3">Pen</item> for you'];
		yield 'starts with an entity' => ['&lt;3 you', null, '&lt;3 you'];
	}

	/** @param ?array{string,string,string} $condition */
	#[Test]
	#[DataProvider('conditions')]
	public function splitsTheConditionFromTheText(string $content, ?array $condition, string $text): void {
		$this->assertSame([$condition, $text], FunController::splitCondition($content));
	}

	/** @return iterable<string,array{string}> */
	public static function csvFiles(): iterable {
		$files = glob(dirname(__DIR__, 3) . '/src/Modules/FUN_MODULE/*.csv');
		assert(is_array($files));
		foreach ($files as $file) {
			yield basename($file) => [$file];
		}
	}

	#[Test]
	#[DataProvider('csvFiles')]
	public function theTextsOfTheCsvFilesAreAoXml(string $file): void {
		$handle = fopen($file, 'r');
		assert(is_resource($handle));
		$numTexts = 0;
		while (is_array($row = fgetcsv($handle, escape: ''))) {
			if (count($row) < 2) {
				continue;
			}
			// The AoXML parser takes everything it does not know as text
			$this->assertTrue((new DOMDocument())->loadXML("<text>{$row[1]}</text>"), "Not well-formed: {$row[1]}");
			$numTexts++;
		}
		fclose($handle);
		$this->assertGreaterThan(1, $numTexts);
	}
}
