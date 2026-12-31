<?php declare(strict_types=1);

namespace Nadybot\Modules\VOTE_MODULE\Migrations;

use function Safe\json_encode;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Modules\VOTE_MODULE\{Poll, Vote};
use Psr\Log\LoggerInterface;

/** The questions and answers of polls are stored as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_29_12_00_00)]
class MigratePollsToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		StoredText::migrateColumn($db, Poll::getTable(), 'question');
		StoredText::migrateColumn($db, Vote::getTable(), 'answer');
		$db->table(Poll::getTable())
			->asObj(Poll::class)
			->each(static function (Poll $poll) use ($db): void {
				$answers = self::convertAnswers($poll->getPossibleAnswers());
				$db->table(Poll::getTable())
					->where('id', $poll->id)
					->update(['possible_answers' => json_encode($answers)]);
			});
	}

	/**
	 * The answers as AoXML. Like the votes, only those with markup or entities change
	 *
	 * @param list<string> $answers
	 *
	 * @return list<string>
	 */
	public static function convertAnswers(array $answers): array {
		return array_map(
			static fn (string $answer): string => strpbrk($answer, '<>&') === false
				? $answer
				: StoredText::fromBbml($answer),
			$answers,
		);
	}
}
