<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\VOTE_MODULE;

use Nadybot\Core\CommandText;
use Nadybot\Modules\VOTE_MODULE\Migrations\MigratePollsToAoXml;
use Nadybot\Modules\VOTE_MODULE\{Poll, VoteController};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;

#[CoversClass(VoteController::class)]
#[CoversClass(MigratePollsToAoXml::class)]
class VoteControllerTest extends TestCase {
	private const string PEN = '<item id="1/2" ql="3">Pen</item>';

	/** @return iterable<string,array{string,string}> */
	public static function votes(): iterable {
		yield 'plain text' => ['Cake', 'Cake'];
		yield 'escaped by the client' => ['Tom &amp; Jerry', 'Tom &amp; Jerry'];
		yield 'not escaped, e.g. from the console' => ['Tom & Jerry', 'Tom &amp; Jerry'];
		yield 'pasted item' => ['<a href="itemref://1/2/3">Pen</a>', self::PEN];
		yield 'clicked item' => ['<a href=itemref://1/2/3>Pen</a>', self::PEN];
		yield 'name of an item' => ['Pen', self::PEN];
		yield 'other spaces' => ['two  words', 'two words'];
		yield 'number' => ['10', '10'];
		yield 'custom answer' => ['&lt;5', '&lt;5'];
	}

	#[Test]
	#[DataProvider('votes')]
	public function findsTheStoredAnswer(string $typed, string $expected): void {
		$poll = new Poll(
			author: 'Nady',
			question: 'What?',
			possible_answers: '[]',
			started: 0,
			duration: 0,
			status: VoteController::STATUS_STARTED,
			answers: ['Cake', 'Tom &amp; Jerry', self::PEN, 'two words', '10'],
		);
		$this->assertSame($expected, VoteController::storedAnswer($poll, CommandText::toContent($typed)));
	}

	#[Test]
	public function convertsTheStoredAnswersToAoXml(): void {
		$this->assertSame(
			['Cake', 'two  words', 'Tom &amp; Jerry', self::PEN],
			MigratePollsToAoXml::convertAnswers(
				['Cake', 'two  words', 'Tom &amp; Jerry', '<a href="itemref://1/2/3">Pen</a>']
			),
		);
	}
}
