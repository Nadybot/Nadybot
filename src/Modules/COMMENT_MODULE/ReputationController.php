<?php declare(strict_types=1);

namespace Nadybot\Modules\COMMENT_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	ParamClass\PCharacter,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'reputation',
		accessLevel: AccessLevel::Guild,
		description: 'Allows people to see and add reputation of other players',
	)
]
class ReputationController extends ModuleInstance {
	/** @var string */
	public const string CAT_REPUTATION = 'reputation';

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private CommentController $commentController;

	#[NCA\Inject]
	private Markup $markup;

	public function getReputationCategory(): CommentCategory {
		$repCat = $this->commentController->getCategory(static::CAT_REPUTATION);
		if ($repCat !== null) {
			return $repCat;
		}
		$repCat = new CommentCategory(
			name: static::CAT_REPUTATION,
			created_by: $this->config->main->character,
			min_al_read: AccessLevel::Guild,
			min_al_write: AccessLevel::Guild,
			user_managed: false,
		);
		$this->commentController->saveCategory($repCat);
		return $repCat;
	}

	/** See a list of characters that have reputation */
	#[NCA\HandlesCommand('reputation')]
	public function reputationListCommand(CmdContext $context): void {
		$cat = $this->getReputationCategory();
		$comments = $this->commentController->readCategoryComments($cat);

		$count = count($comments);

		if ($count === 0) {
			$context->reply(B::text('There are no characters on the reputation list.'));
			return;
		}

		/** @var array<string,Reputation> */
		$charReputation = [];
		foreach ($comments as $comment) {
			if (!array_key_exists($comment->character, $charReputation)) {
				$charReputation[$comment->character] = new Reputation();
			}
			$charReputation[$comment->character]->comments []= $comment;
			$charReputation[$comment->character]->total += str_starts_with($comment->comment, '+1') ? 1 : -1;
		}
		$window = B::window('Reputation List (' . count($charReputation) . ')');
		$first = true;
		foreach ($charReputation as $char => $charData) {
			$list = B::ul();
			foreach (array_slice($charData->comments, 0, 3) as $comment) {
				$list->addItem($this->commentText($comment), ' (', B::strong($comment->created_by), ', ', B::datetime($comment->created_at), ')');
			}
			$section = B::section(sprintf('%s (%+d)', $char, $charData->total), $list);
			if (count($charData->comments) > 3) {
				$section->add(B::p('[', B::cmd("reputation {$char} all", 'see all'), ']'));
			}
			if (!$first) {
				$window->add(B::pagebreak());
			}
			$window->add($section);
			$first = false;
		}
		$context->reply($window->asDocument());
	}

	/** Add positive or negative reputation to a character */
	#[NCA\HandlesCommand('reputation')]
	public function reputationAddCommand(
		CmdContext $context,
		PCharacter $char,
		#[NCA\Parameter\StrChoice('+1', '-1')] string $action,
		InlineContent $comment
	): void {
		/** @psalm-var non-empty-string */
		$catName = $this->getReputationCategory()->name;
		$this->commentController->addCommentCommand(
			$context,
			'add',
			$char,
			$catName,
			B::text("{$action} ", $comment)
		);
	}

	/**
	 * See the reputation for a character
	 * If 'all' is given, print more than just the last 10 entries
	 */
	#[NCA\HandlesCommand('reputation')]
	public function reputationViewCommand(
		CmdContext $context,
		PCharacter $char,
		#[NCA\Parameter\Str('all')] ?string $all
	): void {
		$name = $char();
		$comments = $this->commentController->getComments($this->getReputationCategory(), $name);
		$numComments = count($comments);
		$numPositive = 0;
		$numNegative = 0;
		foreach ($comments as $comment) {
			if (str_starts_with($comment->comment, '+1')) {
				$numPositive++;
			} else {
				$numNegative++;
			}
		}

		$comments = array_slice($comments, 0, 1_000);
		if (!isset($all)) {
			$comments = array_slice($comments, 0, 10);
		}

		if (!count($comments)) {
			$context->reply(B::formatError('<kbd>{name}</kbd> has no reputation.', name: $name));
			return;
		}

		$list = B::ul();
		foreach ($comments as $comment) {
			$list->addItem(
				$this->commentText($comment),
				' (',
				B::strong($comment->created_by),
				', ',
				B::duration(time() - $comment->created_at),
				' ago)',
			);
		}
		$window = B::window("Reputation for {$name} (+{$numPositive} -{$numNegative})")
			->add(
				B::dl()
					->addField('Positive reputation', B::green($numPositive))
					->addField('Negative reputation', B::red($numNegative)),
				B::section(
					isset($all)
						? "All comments about {$name}"
						: 'Last ' . count($comments) . " comments about {$name}",
					$list,
				),
			);
		if (!isset($all) && $numComments > count($comments)) {
			$window->add(B::p(B::cmd("reputation {$name} all", 'Show all comments')));
		}
		$context->reply($window->asDocument());
	}

	/** The text of a reputation comment, green if it is positive, red otherwise */
	public function commentText(Comment $comment): InlineContent {
		$text = StoredText::display($this->markup, $comment->comment);
		return str_starts_with($comment->comment, '+1') ? B::green($text) : B::red($text);
	}
}
