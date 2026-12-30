<?php declare(strict_types=1);

namespace Nadybot\Modules\VOTE_MODULE;

use function Safe\json_encode;
use AO\Markup\{Build as B, Content, Document};
use AO\Markup\InlineContent;
use AO\Markup\Node\Align;

use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	CmdContext,
	DB,
	EventManager,
	Events\TimerEvent,
	Markup,
	Markup\StoredText,
	MessageHub,
	ModuleInstance,
	ParamClass\PDuration,
	ParamClass\PUuid,
	Routing\Source,
	Safe,
	Text,
	Types\AccessLevel,
	Types\MessageEmitter,
};
use Nadybot\Core\CommandText;
use Nadybot\Core\ParamClass\PCommandLine;

/**
 * @author Nadyita (RK5)
 * @author Lucier (RK1)
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'vote',
		accessLevel: AccessLevel::Member,
		description: 'Vote in polls',
	),
	NCA\DefineCommand(
		command: 'poll',
		accessLevel: AccessLevel::Member,
		description: 'Create, view or delete polls',
		alias: 'polls'
	),
]
class VoteController extends ModuleInstance implements MessageEmitter {
	public const string DELIMITER = '|';

	// status indicates the last alert that happened (not the next alert that will happen)
	public const int STATUS_CREATED = 0;
	public const int STATUS_STARTED = 1;
	public const int STATUS_60_MINUTES_LEFT = 2;
	public const int STATUS_15_MINUTES_LEFT = 3;
	public const int STATUS_60_SECONDS_LEFT = 4;
	public const int STATUS_ENDED = 9;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	/** @var array<string,Poll> */
	private array $polls = [];

	#[NCA\Setup]
	public function setup(): void {
		$this->cacheVotes();
		$this->messageHub->registerMessageEmitter($this);
	}

	public function getChannelName(): string {
		return Source::SYSTEM . '(votes)';
	}

	public function cacheVotes(): void {
		$this->db->table(Poll::getTable())
			->where('status', '!=', self::STATUS_ENDED)
			->asObj(Poll::class)
			->each(function (Poll $topic): void {
				$topic->answers = $topic->getPossibleAnswers();
				$this->polls[$topic->id->toString()] = $topic;
			});
	}

	public function getPoll(\Stringable|string $id, ?string $creator=null): ?Poll {
		$query = $this->db->table(Poll::getTable())->where('id', (string)$id);
		if ($creator !== null) {
			$query->where('owner', $creator);
		}

		/** @var ?Poll */
		$topic = $query->firstObj(Poll::class);
		if ($topic === null) {
			return null;
		}
		$topic->answers = $topic->getPossibleAnswers();
		return $topic;
	}

	/** This event handler checks for polls ending. */
	/** Checks polls and periodically updates chat with time left */
	#[NCA\Timer(interval: '2sec')]
	public function checkVote(TimerEvent $eventObj): void {
		if (count($this->polls) === 0) {
			return;
		}

		$msg = [];
		foreach ($this->polls as $id => $poll) {
			$timeleft = $poll->getTimeLeft();
			$question = StoredText::plain($poll->question);

			if ($timeleft <= 0) {
				$title = "Finished Vote: {$question}";
				$this->db->table(Poll::getTable())
					->where('id', $poll->id)
					->update(['status' => self::STATUS_ENDED]);
				$ePoll = clone $poll;
				$event = new PollEndEvent(
					poll: $ePoll,
					votes: $this->db->table(Vote::getTable())
						->where('poll_id', $poll->id)
						->asObjArr(Vote::class),
				);
				$this->eventManager->dispatch($event);
				unset($this->polls[$id]);
			} elseif ($poll->status === self::STATUS_CREATED) {
				$title = "Vote: {$question}";

				if ($timeleft > 3_600) {
					$mstatus = self::STATUS_STARTED;
				} elseif ($timeleft > 900) {
					$mstatus = self::STATUS_60_MINUTES_LEFT;
				} elseif ($timeleft > 60) {
					$mstatus = self::STATUS_15_MINUTES_LEFT;
				} else {
					$mstatus = self::STATUS_60_SECONDS_LEFT;
				}
				$this->polls[$id]->status = $mstatus;
			} elseif ($timeleft <= 60 && $poll->status !== self::STATUS_60_SECONDS_LEFT) {
				$title = "60 seconds left: {$question}";
				$this->polls[$id]->status = self::STATUS_60_SECONDS_LEFT;
			} elseif ($timeleft <= 900 && $timeleft > 60 && $poll->status !== self::STATUS_15_MINUTES_LEFT) {
				$title = "15 minutes left: {$question}";
				$this->polls[$id]->status = self::STATUS_15_MINUTES_LEFT;
			} elseif ($timeleft <= 3_600 && $timeleft > 900 && $poll->status !== self::STATUS_60_MINUTES_LEFT) {
				$title = "60 minutes left: {$question}";
				$this->polls[$id]->status = self::STATUS_60_MINUTES_LEFT;
			} else {
				$title = '';
			}

			if ($title === '') {
				continue;
			}
			$window = B::window($title)->add($this->getPollBlob($poll));

			$msg []= B::p($window->link($title));
		}
		if (count($msg)) {
			$rMsg = $this->markup->routableMessage(B::document(...$msg));
			$rMsg->appendPath(new Source(Source::SYSTEM, 'votes'));
			$this->messageHub->handle($rMsg);
		}
	}

	/** Show all the polls */
	#[NCA\HandlesCommand('poll')]
	#[NCA\Help\Group('voting')]
	public function pollCommand(CmdContext $context): void {
		$topics = $this->db->table(Poll::getTable())
			->orderBy('started')
			->asObjArr(Poll::class);
		$numRunning = 0;
		$running = B::ul();
		$numOver = 0;
		$over = B::ul();
		if (count($topics) === 0) {
			$context->reply('There are currently no polls.');
			return;
		}
		foreach ($topics as $topic) {
			$link = B::cmd("poll show {$topic->id}", StoredText::plain($topic->question));

			$timeleft = $topic->getTimeLeft();
			if ($timeleft > 0) {
				$running->addItem($link, ' (', B::duration($timeleft), ' left)');
				$numRunning++;
			} else {
				$over->addItem($link);
				$numOver++;
			}
		}
		$window = B::window('All polls');
		if ($numRunning > 0) {
			$window->add(
				B::section(title: 'Running polls', content: $running)
			);
		}
		if ($numOver > 0) {
			$window->add(
				B::section(title: 'Finished polls', content: $over)
			);
		}

		$context->reply($window->asDocument());
	}

	/** Delete a poll */
	#[NCA\HandlesCommand('poll')]
	#[NCA\Help\Group('voting')]
	public function pollKillCommand(
		CmdContext $context,
		#[Remove] string $action,
		PUuid $pollId
	): void {
		$pollId = $pollId();
		$owner = null;
		if (!$this->accessManager->checkAccess($context->char->name, AccessLevel::Mod)) {
			$owner = $context->char->name;
		}
		$topic = $this->getPoll($pollId, $owner);

		if ($topic === null) {
			$context->reply(B::formatError('Either this poll does not exist, or you did not create it.'));
			return;
		}
		$this->db->table(Vote::getTable())->where('poll_id', $topic->id)->delete();
		$this->db->table(Poll::getTable())->delete($topic->id);
		$ePoll = clone $topic;
		unset($this->polls[$topic->id->toString()]);
		$context->reply(B::formatSuccess(
			'The poll <strong>{question}</strong> has been removed.',
			question: StoredText::display($this->markup, $topic->question)
		));
		$event = new PollDelEvent(poll: $ePoll, votes: []);
		$this->eventManager->dispatch($event);
	}

	/** Remove your vote from a running poll */
	#[NCA\HandlesCommand('vote')]
	#[NCA\Help\Group('voting')]
	public function voteRemoveCommand(
		CmdContext $context,
		#[Remove] string $action,
		PUuid $pollId
	): void {
		$pollId = $pollId();
		if (!isset($this->polls[$pollId])) {
			$context->reply(B::formatError('There is no active poll <kbd>{pollId}</kbd>.', pollId: $pollId));
			return;
		}
		$topic = $this->polls[$pollId];
		$deleted = $this->db->table(Vote::getTable())
			->where('poll_id', $pollId)
			->where('author', $context->char->name)
			->delete();
		if ($deleted > 0) {
			$msg = B::formatSuccess('Your vote for <strong>{question}</strong> has been removed.', question: StoredText::display($this->markup, $topic->question));
			$ePoll = clone $topic;
			$event = new VoteDelEvent(
				poll: $ePoll,
				player: $context->char->name,
			);
			$this->eventManager->dispatch($event);
		} else {
			$msg = B::formatError('You have not voted on <strong>{question}</strong>.', question: StoredText::display($this->markup, $topic->question));
		}
		$context->reply($msg);
	}

	/** End a poll (voting will end in 60 seconds) */
	#[NCA\HandlesCommand('poll')]
	#[NCA\Help\Group('voting')]
	public function pollEndCommand(
		CmdContext $context,
		#[Str('end')] string $action,
		PUuid $pollId
	): void {
		$pollId = $pollId();
		$topic = $this->getPoll($pollId);

		if ($topic === null) {
			$context->reply(B::formatError('Either this poll does not exist, or you did not create it.'));
			return;
		}
		$timeleft = $topic->getTimeLeft();

		if ($timeleft > 60) {
			$topic->duration = (time() - $topic->started) + 61;
			$this->db->table(Poll::getTable())
				->where('id', $topic->id)
				->update(['duration' => $topic->duration]);
			$this->polls[$pollId]->duration = $topic->duration;
			$msg = B::formatSuccess('Vote duration reduced to 60 seconds.');
		} elseif ($timeleft <= 0) {
			$msg = B::formatError('This poll has already finished.');
		} else {
			$msg = B::formatError('There are only <strong>{timeleft}</strong> seconds left.', timeleft: $timeleft);
		}
		$context->reply($msg);
	}

	/** View a specific poll */
	#[NCA\HandlesCommand('poll')]
	#[NCA\Help\Group('voting')]
	public function voteShowCommand(
		CmdContext $context,
		#[Str('show', 'view')] ?string $action,
		PUuid $id
	): void {
		$id = $id();
		$topic = $this->getPoll($id);
		if ($topic === null) {
			$context->reply(B::formatError('There is no poll <kbd>{id}</kbd>.', id: $id));
			return;
		}

		$doc = $this->getPollBlob($topic, $context->char->name);

		$vote = $this->db->table(Vote::getTable())
			->where('poll_id', $topic->id)
			->where('author', $context->char->name)
			->firstObj(Vote::class);
		$timeleft = $topic->getTimeLeft();
		if (isset($vote->answer) && $timeleft > 0) {
			$context->reply(B::format(
				'You voted: <strong>{answer}</strong>.',
				answer: StoredText::display($this->markup, $vote->answer)
			));
		} elseif ($timeleft > 0) {
			$context->reply('You have not voted on this yet.');
		}

		$context->reply(B::window("Poll Nr. {$topic->id}")->add($doc)->asDocument());
	}

	/** Vote for a poll */
	#[NCA\HandlesCommand('vote')]
	#[NCA\Help\Group('voting')]
	public function voteCommand(CmdContext $context, PUuid $pollId, InlineContent $answer): void {
		$pollId = $pollId();
		$topic = $this->getPoll($pollId);
		if ($topic === null) {
			$msg = B::formatError('The poll <kbd>{pollId}</kbd> does not exist.', pollId: $pollId);
			$context->reply($msg);
			return;
		}
		$timeleft = $topic->getTimeLeft();

		if ($timeleft <= 0) {
			$msg = B::formatError('No longer accepting votes for this poll.');
			$context->reply($msg);
			return;
		}

		$answer = self::storedAnswer($topic, $answer);
		if (!$topic->allow_other_answers && !in_array($answer, $topic->answers, true)) {
			$msg = B::formatError(
				'You have to pick one of the options {answers}. Custom answers are not allowed for this poll.',
				answers: Text::enumerate(...Text::arraySprintf("'%s'", ...array_map(StoredText::plain(...), $topic->answers)))
			);
			$context->reply($msg);
			return;
		}

		$oldVote = $this->db->table(Vote::getTable())
			->where('poll_id', $topic->id)
			->where('author', $context->char->name)
			->firstObj(Vote::class);
		$ePoll = clone $topic;
		if (isset($oldVote)) {
			$this->db->table(Vote::getTable())
				->where('author', $context->char->name)
				->where('poll_id', $topic->id)
				->update([
					'answer' => $answer,
					'time' => time(),
				]);
			$msg = B::formatSuccess(
				'You have changed your vote to <kbd>{answer}</kbd> for "{question}".',
				answer: StoredText::display($this->markup, $answer),
				question: StoredText::display($this->markup, $topic->question)
			);
			$event = new VoteChangeEvent(
				poll: $ePoll,
				player: $context->char->name,
				vote: $answer,
				oldVote: $oldVote->answer ?? 'unknown',
			);
		} else {
			$this->db->insert(new Vote(
				author: $context->char->name,
				answer: $answer,
				time: time(),
				poll_id: $topic->id,
			));
			$msg = B::formatSuccess(
				'You have voted <kbd>{answer}</kbd> for "{question}".',
				answer: StoredText::display($this->markup, $answer),
				question: StoredText::display($this->markup, $topic->question)
			);
			$event = new VoteCastEvent(
				poll: $ePoll,
				player: $context->char->name,
				vote: $answer,
			);
		}
		$context->reply($msg);
		$this->eventManager->dispatch($event);
	}

	/**
	 * Create a new poll
	 * The poll will be active for &lt;duration&gt;
	 * The format of &lt;definition&gt; is &lt;topic&gt;|&lt;option1&gt;|&lt;option2&gt;...
	 * If you finish the options with two pipes ||, then custom answers won't be allowed.
	 */
	#[NCA\HandlesCommand('poll')]
	#[NCA\Help\Group('voting')]
	#[NCA\Help\Example('poll create 4d3h2m1s WHAT... Is your favorite color?!?|Blue|Yellow')]
	public function pollCreateCommand(
		CmdContext $context,
		#[Str('add', 'create', 'new')] string $action,
		PDuration $duration,
		PCommandLine $definition
	): void {
		$answers = Safe::pregSplit("/\s*\Q" . self::DELIMITER . "\E\s*/", $definition());
		$question = array_shift($answers);
		$duration = $duration->toSecs();

		$stored = static fn (string $part): string => StoredText::fromContent(CommandText::toContent($part));

		// Everything typed is stored as AoXML, with the items in it
		$question = $stored($question);
		$answers = array_map($stored, $answers);

		if ($duration === 0) {
			$msg = B::formatError('Invalid duration entered. Time format should be: 1d2h3m4s');
			$context->reply($msg);
			return;
		}
		if (count($answers) < 2) {
			$msg = B::formatError('You must have at least two options for this poll.');
			$context->reply($msg);
			return;
		}
		$allowCustomAnswers = array_slice($answers, -2) !== ['', ''];
		if ($allowCustomAnswers === false) {
			$answers = array_slice($answers, 0, count($answers)-2);
		}
		$topic = new Poll(
			question: $question,
			author: $context->char->name,
			allow_other_answers: $allowCustomAnswers,
			started: time(),
			duration: $duration,
			answers: $answers,
			possible_answers: json_encode($answers),
			status: self::STATUS_CREATED,
		);

		$this->db->insert($topic);
		$this->polls[$topic->id->toString()] = $topic;
		$context->reply(B::formatSuccess('Poll <strong>{id}</strong> has been created.', id: $topic->id->toString()));
		$ePoll = clone $topic;
		$event = new PollStartEvent(poll: $ePoll);
		$this->eventManager->dispatch($event);
	}

	/**
	 * The answer a player typed or clicked, as it is stored
	 *
	 * If it reads like one of the answers of the poll, it is that one, no matter
	 * how it was written.
	 */
	public static function storedAnswer(Poll $poll, InlineContent $typed): string {
		$answer = StoredText::fromContent($typed);
		if (in_array($answer, $poll->answers, true)) {
			return $answer;
		}
		$words = static fn (string $aoxml): string => Safe::pregReplace('/\s+/', ' ', StoredText::plain($aoxml));
		foreach ($poll->answers as $candidate) {
			if ($words($candidate) === $words($answer)) {
				return $candidate;
			}
		}
		return $answer;
	}

	public function getPollBlob(Poll $topic, ?string $sender=null): Document {
		$pollVotes = $this->db->table(Vote::getTable())
			->where('poll_id', $topic->id)
			->asObjArr(Vote::class);

		/** @var array<array-key,int> PHP turns the keys of numeric answers into integers */
		$results = [];
		foreach ($topic->answers as $answer) {
			$results[$answer] = 0;
		}
		$totalresults = 0;
		foreach ($pollVotes as $pollVote) {
			$answer = $pollVote->answer;
			if (isset($answer)) {
				$results[$answer] = ($results[$answer] ?? 0) + 1;
				$totalresults++;
			}
		}

		$timeleft = $topic->getTimeLeft();
		$content = [];
		if ($timeleft > 0) {
			$statusLine = B::p(B::text(B::duration($timeleft), ' till this poll closes.'));
		} else {
			$statusLine = B::p(B::off('This poll has ended ', B::duration($timeleft * -1), ' ago.'));
		}
		$content []= B::section("{$topic->author}'s Poll")->add(
			B::p(B::strong(StoredText::display($this->markup, $topic->question))),
			$statusLine
		);

		$table = B::table(border: false);
		foreach ($results as $answer => $votes) {
			if ($totalresults === 0) {
				$val = 0;
			} else {
				$val = (int)round(100 * ($votes / $totalresults), 0);
			}
			$answer = (string)$answer;
			$answerText = StoredText::display($this->markup, $answer);
			$answerCell = $timeleft > 0
				? B::cmd(B::text("vote {$topic->id} ", $answerText), StoredText::plain($answer))
				: B::strong($answerText);
			$table->addRow(
				B::td($val . '%', align: Align::Right),
				$answerCell,
				B::td($votes, align: Align::Right)
			);
		}
		$content []= B::section('Answers', $table);

		if ($timeleft > 0) {
			$content []= B::p(B::cmd("vote remove {$topic->id}", 'Remove yourself from this poll'));
			if ($topic->allow_other_answers) {
				$content []= B::p("Don't like these choices? Add your own:");
				$content []= B::indent(B::text(
					'/tell ',
					B::myname(),
					' vote ',
					$topic->id->toString(),
					' ',
					B::strong('your choice')
				));
			}
		}

		if ($sender === null || $sender === $topic->author) {
			$content []= $sender === null
				? B::p('If you started this poll, you can:')
				: B::p('As the creator of this poll, you can:');
			$ownerCmds = [B::cmd("poll delete {$topic->id}", 'Delete the poll completely')];
			if ($timeleft > 0) {
				$ownerCmds []= B::cmd("poll end {$topic->id}", 'End the poll early');
			}
			$content []= B::indent(B::join($ownerCmds, B::br()));
		}

		return B::document(...$content);
	}

	#[
		NCA\NewsTile(
			name: 'polls',
			description: 'Shows currently running polls - if any',
			example: '<section title="Polls">'.
				"Shall we use startpage instead of news? [<u>show</u>]\n".
				'New logo for Discord [<u>show</u>]'.
				'</section>'
		)
	]
	public function pollsNewsTile(string $sender): ?Content {
		$topics = $this->db->table(Poll::getTable())
			->orderBy('started')
			->asObjArr(Poll::class);
		if (count($topics) === 0) {
			return null;
		}
		$lines = [];
		foreach ($topics as $topic) {
			$lines []= B::text(StoredText::display($this->markup, $topic->question), ' [', B::cmd("poll show {$topic->id}", 'show'), ']');
		}
		return B::section('Polls', B::p(B::join($lines, B::br())));
	}
}
