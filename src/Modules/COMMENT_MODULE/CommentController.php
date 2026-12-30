<?php declare(strict_types=1);

namespace Nadybot\Modules\COMMENT_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Exception;
use Illuminate\Database\Schema\Blueprint;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	Exceptions\SQLException,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PUuid,
	SettingManager,
	Types\AccessLevel,
	Types\SettingMode,
};
use Psr\Log\LoggerInterface;
use ValueError;

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'comment',
		accessLevel: AccessLevel::Member,
		description: 'read/write comments about players',
		alias: 'comments',
	),
	NCA\DefineCommand(
		command: 'comment categories',
		accessLevel: AccessLevel::Mod,
		description: 'Manage comment categories',
	),
]
class CommentController extends ModuleInstance {
	public const string ADMIN = 'admin';

	/** How long is the cool-down between leaving 2 comments for the same character */
	#[NCA\Setting\TimeOrOff(options: ['off', '1h', '6h', '24h'])]
	public int $commentCooldown = 6 * 3_600;

	/** Share comments between bots on same database */
	#[NCA\Setting\Boolean]
	public bool $shareComments = false;

	/** Database table for comments */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $tableNameComments = 'comments_<myname>';

	/** Database table for comment categories */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $tableNameCommentCategories = 'comment_categories_<myname>';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Setup]
	public function setup(): void {
		$sm = $this->settingManager;
		$this->db->registerTableName('comments', $this->tableNameComments);
		$this->db->registerTableName('comment_categories', $this->tableNameCommentCategories);
	}

	#[NCA\SettingChangeHandler('share_comments')]
	public function changeTableSharing(string $settingName, string $oldValue, string $newValue, mixed $data): void {
		if ($oldValue === $newValue) {
			return;
		}
		$this->logger->info('Comment sharing changed');
		$oldCommentTable = $this->tableNameComments;
		$oldCategoryTable = $this->tableNameCommentCategories;
		$this->db->beginTransaction();
		try {
			// read all current entries
			$comments = $this->db->table(Comment::getTable())->asObj(Comment::class);

			$cats = $this->db->table(CommentCategory::getTable())->asObj(CommentCategory::class);
			if ($newValue === '1') {
				// save new name
				$newCommentTable = 'comments';
				$newCategoryTable = 'comment_categories';
				if (!$this->db->schema()->hasTable('comments')) {
					$this->logger->notice('Creating table comments');
					$this->db->schema()->create('comments', static function (Blueprint $table): void {
						$table->uuid('id')->primary();
						$table->string('character', 15)->index();
						$table->string('created_by', 15);
						$table->integer('created_at');
						$table->string('category', 20)->index();
						$table->text('comment');
					});
				}
				if (!$this->db->schema()->hasTable('comment_categories')) {
					$this->db->schema()->create('comment_categories', static function (Blueprint $table): void {
						$table->string('name', 20)->primary();
						$table->string('created_by', 15);
						$table->integer('created_at');
						$table->string('min_al_read', 25)->default('all');
						$table->string('min_al_write', 25)->default('all');
						$table->boolean('user_managed')->default(true);
					});
				}
			} else {
				// save new name
				$newCommentTable = 'comments_<myname>';
				$newCategoryTable = 'comment_categories_<myname>';
			}
			$this->db->registerTableName('comments', $newCommentTable);
			$this->db->registerTableName('comment_categories', $newCategoryTable);
			// make sure own table schema exists
			$this->logger->notice('Ensuring new tables and indexes exist');
			// copy all categories and comments to the shared table if they do not exist already
			$this->logger->notice('Copying comment categories from {old_table} to {new_table}.', [
				'old_table' => $oldCategoryTable,
				'new_table' => $newCategoryTable,
			]);
			foreach ($cats as $cat) {
				$exists = $this->db->table(CommentCategory::getTable())
					->where('name', $cat->name)->exists();
				if (!$exists) {
					$this->db->insert($cat);
				}
			}
			$this->logger->notice('Copying comments from {old_table} to {new_table}.', [
				'old_table' => $oldCommentTable,
				'new_table' => $newCommentTable,
			]);
			foreach ($comments as $comment) {
				$exists = $this->db->table(Comment::getTable())
					->where('category', $comment->category)
					->where('character', $comment->character)
					->where('created_by', $comment->created_by)
					->where('comment', $comment->comment)
					->exists();
				if (!$exists) {
					$this->db->insert($comment);
				}
			}
		} catch (SQLException $e) {
			$this->logger->error('Error changing comment tables: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			$this->db->rollback();
			$this->db->registerTableName('comments', $oldCommentTable);
			$this->db->registerTableName('comment_categories', $oldCategoryTable);
			throw new Exception('There was an error copying the comments in the database', 0, $e);
		}
		$this->db->commit();
		$this->settingManager->save('table_name_comments', $newCommentTable);
		$this->settingManager->save('table_name_comment_categories', $newCategoryTable);
		$this->logger->notice('All comments and categories copied successfully');
	}

	/** Read a single category by its name */
	public function getCategory(string $category): ?CommentCategory {
		return $this->db->table(CommentCategory::getTable())
			->whereIlike('name', $category)
			->firstObj(CommentCategory::class);
	}

	/** Create a new category */
	public function saveCategory(CommentCategory $category): int {
		return $this->db->insert($category);
	}

	/**
	 * Delete a single category by its name
	 *
	 * @return null|int Number of deleted comments or null if the category didn't exist
	 */
	public function deleteCategory(string $category): ?int {
		$deletedComments = $this->db->table(Comment::getTable())
			->whereIlike('category', $category)
			->delete();
		$deletedCategories = $this->db->table(CommentCategory::getTable())
			->whereIlike('name', $category)
			->delete();
		return $deletedCategories ? $deletedComments : null;
	}

	/** Get a list of all defined comment categories */
	#[NCA\HandlesCommand('comment categories')]
	public function listCategoriesCommand(
		CmdContext $context,
		#[Str('category', 'categories')] string $action,
	): void {
		$categories = $this->db->table(CommentCategory::getTable())
			->asObj(CommentCategory::class);
		if (count($categories) === 0) {
			$context->reply(B::text('There are currently no comment categories defined.'));
			return;
		}
		$window = B::window('Comment categories (' . count($categories) . ')');
		foreach ($categories->values() as $i => $category) {
			$info = B::dl()
				->addField('Created', B::datetime($category->created_at))
				->addField('Creator', $category->created_by)
				->addField('Read Access', $category->min_al_read->displayName())
				->addField('Write Access', $category->min_al_write->displayName())
				->addField(
					'Action',
					$category->user_managed
						? B::cmd("comment category rem {$category->name}", 'delete')
						: B::i('System categories cannot be deleted.')
				);
			if ($i > 0) {
				$window->add(B::pagebreak());
			}
			$window->add(B::section($category->name, $info));
		}
		$context->reply($window->asDocument());
	}

	/**
	 * Delete a category and all comments within it
	 *
	 * You can only delete categories to which you have the access level for reading and writing
	 */
	#[NCA\HandlesCommand('comment categories')]
	public function deleteCategoryCommand(
		CmdContext $context,
		#[Str('category', 'categories')] string $action,
		#[Remove] string $subAction,
		string $category
	): void {
		$cat = $this->getCategory($category);
		if (isset($cat)) {
			if ($cat->user_managed === false) {
				$context->reply(B::formatError('You cannot delete the built-in category <kbd>{category}</kbd>.', category: $category));
				return;
			}
			$senderAl = $this->accessManager->getAccessLevelForCharacter($context->char->name);
			if ($senderAl->lowerThan($cat->min_al_read) || $senderAl->lowerThan($cat->min_al_write)) {
				$context->reply(B::error('You can only delete categories to which you have read and write access.'));
				return;
			}
		} else {
			$context->reply(B::formatError('The comment category <kbd>{category}</kbd> does not exist.', category: $category));
			return;
		}
		$deleted = $this->deleteCategory($category);
		if ($deleted === null) {
			$context->reply(B::formatError('The comment category <kbd>{category}</kbd> does not exist.', category: $category));
			return;
		}
		if ($deleted === 0) {
			$context->reply(B::formatSuccess('Successfully deleted the comment category <kbd>{category}</kbd>.', category: $category));
			return;
		}
		$context->reply(B::formatSuccess(
			'Successfully deleted the comment category <kbd>{category}</kbd> '.
			'and <strong>{comments}</strong> in that category.',
			category: $category,
			comments: B::count($deleted, 'comment'),
		));
	}

	/**
	 * Add a new comment category with a minimum access level of
	 * &lt;al for reading&gt; and optionally a &lt;al for writing&gt;
	 */
	#[NCA\HandlesCommand('comment categories')]
	public function addCategoryCommand(
		CmdContext $context,
		#[Str('category', 'categories')] string $action,
		#[Str('add', 'create', 'new', 'edit', 'change')] string $subAction,
		#[WordStr] string $category,
		#[WordStr] string $alForReading,
		#[WordStr] ?string $alForWriting
	): void {
		$alForWriting ??= $alForReading;
		try {
			$alForReading = AccessLevel::fromName($alForReading);
			$alForWriting = AccessLevel::fromName($alForWriting);
		} catch (ValueError $e) {
			$context->reply(B::error('Invalid access level provided.'));
			return;
		}
		$cat = $this->getCategory($category);
		if ($cat === null) {
			$cat = new CommentCategory(
				created_by: $context->char->name,
				name: $category,
				min_al_read: $alForReading,
				min_al_write: $alForWriting,
			);
			$this->saveCategory($cat);
			$context->reply(B::formatSuccess('Category <kbd>{category}</kbd> successfully created.', category: $category));
			return;
		}
		$alOfSender = $this->accessManager->getAccessLevelForCharacter($context->char->name);
		if ($alOfSender->lowerThan($cat->min_al_read) || $alOfSender->lowerThan($cat->min_al_write)) {
			$context->reply(B::error(
				'You can only change the required access levels of categories '.
				'to which you have read and write access.'
			));
			return;
		}
		$cat->min_al_read = $alForReading;
		$cat->min_al_write = $alForWriting;
		$this->db->update($cat);
		$context->reply(B::formatSuccess('Access levels for category <kbd>{category}</kbd> successfully changed.', category: $category));
	}

	/** Add a new comment &lt;comment text&gt; about &lt;char&gt; in the category &lt;category&gt; */
	#[NCA\HandlesCommand('comment')]
	#[NCA\Help\Epilogue(
		'<section title="Customization">'.
		'In order to simulate the old kill-on-sight list (kos), you could do:'.
		'<ol>'.
		'<li><syntax>alias add kos comment list kos</syntax></li>'.
		'<li><syntax>alias add "kos add" comment add {1} kos {2:Kill on sight}</syntax></li>'.
		'<li><syntax>comment category add kos guild</syntax></li>'.
		'</ol></section>'
	)]
	public function addCommentCommand(
		CmdContext $context,
		#[Str('add', 'create', 'new')] string $action,
		PCharacter $char,
		#[WordStr] string $category,
		InlineContent $commentText
	): void {
		$character = $char();

		$cat = $this->getCategory($category);
		if ($cat === null) {
			$context->reply(B::formatError('The category <kbd>{category}</kbd> does not exist.', category: $category));
			return;
		}
		$uid = $this->chatBot->getUid($character);
		if (!isset($uid)) {
			$context->reply(B::formatError('No player named <kbd>{character}</kbd> found.', character: $character));
			return;
		}
		if (!$this->accessManager->checkAccess($context->char->name, $cat->min_al_write)) {
			$context->reply(B::formatError(
				"You don't have the required access level to create comments of type <kbd>{category}</kbd>.",
				category: $category,
			));
			return;
		}
		if ($this->altsController->getMainOf($context->char->name) === $this->altsController->getMainOf($character)) {
			$context->reply(B::error('You cannot comment on yourself.'));
			return;
		}
		$comment = new Comment(
			category: $cat->name,
			character: $character,
			comment: StoredText::fromContent($commentText),
			created_by: $context->char->name,
		);
		$cooldown = $this->saveComment($comment);
		if ($cooldown > 0) {
			$context->reply(B::formatError(
				'You have to wait <strong>{cooldown}</strong> before posting another comment about <kbd>{character}</kbd>.',
				cooldown: B::duration($cooldown),
				character: $character,
			));
			return;
		}
		$context->reply(B::formatSuccess('Comment about <kbd>{character}</kbd> successfully saved.', character: $character));
	}

	/**
	 * Save a comment and take the cool-down into consideration
	 *
	 * @return int 0 for success, otherwise the remaining time in seconds for posting
	 */
	public function saveComment(Comment $comment): int {
		$cooldown = $this->getCommentCooldown($comment);
		if ($cooldown > 0) {
			return $cooldown;
		}

		$this->db->insert($comment);
		return 0;
	}

	/**
	 * Get a list of all comments about a character and their alts.
	 * If &lt;category&gt; is given, limit the list to this category
	 */
	#[NCA\HandlesCommand('comment')]
	public function searchCommentCommand(
		CmdContext $context,
		#[Str('get', 'search', 'find')] string $action,
		PCharacter $char,
		#[WordStr] ?string $category
	): void {
		$character = $char();
		$uid = $this->chatBot->getUid($character);
		if (!isset($uid)) {
			$context->reply(B::formatError('No player named <kbd>{character}</kbd> found.', character: $character));
			return;
		}

		if (isset($category)) {
			$categoryName = $category;
			$category = $this->getCategory($categoryName);
			if ($category === null) {
				$context->reply(B::formatError('The category <kbd>{category}</kbd> does not exist.', category: $categoryName));
				return;
			}
			if (!$this->accessManager->checkAccess($context->char->name, $category->min_al_read)) {
				$context->reply(B::formatError(
					"You don't have the required access level to read comments of type <kbd>{category}</kbd>.",
					category: $categoryName,
				));
				return;
			}
		}

		/** @var ?CommentCategory $category */
		$comments = $this->getComments($category, $character);
		$comments = $this->filterInaccessibleComments($comments, $context->char->name);
		if (!count($comments)) {
			$context->reply(
				isset($category)
				? B::formatError(
					'No comments found for <kbd>{character}</kbd> in category <strong>{category}</strong>.',
					character: $character,
					category: $category->name,
				)
				: B::formatError('No comments found for <kbd>{character}</kbd>.', character: $character)
			);
			return;
		}
		$formatted = $this->formatComments($comments, false, !isset($category));
		$title = "Comments about {$character}".
			(isset($category) ? " in category {$category->name}" : '').
			' (' . count($comments) . ')';
		$context->reply(B::window($title)->add(...$formatted->blocks)->asDocument());
	}

	/** Get a list of all comments of category &lt;category&gt; about all characters */
	#[NCA\HandlesCommand('comment')]
	public function listCommentsCommand(
		CmdContext $context,
		#[Str('list')] string $action,
		#[WordStr] string $categoryName
	): void {
		$category = $this->getCategory($categoryName);
		if ($category === null) {
			$context->reply(B::formatError('The category <kbd>{category}</kbd> does not exist.', category: $categoryName));
			return;
		}
		if (!$this->accessManager->checkAccess($context->char->name, $category->min_al_read)) {
			$context->reply(B::formatError(
				"You don't have the required access level to read comments of type <kbd>{category}</kbd>.",
				category: $categoryName,
			));
			return;
		}

		$comments = $this->db->table(Comment::getTable())
			->where('category', $categoryName)
			->orderBy('created_at')
			->asObj(Comment::class);
		if (!count($comments)) {
			$context->reply(B::formatError('No comments found in category <kbd>{category}</kbd>.', category: $categoryName));
			return;
		}
		$formatted = $this->formatComments($comments, false, false);
		$context->reply(
			B::window("Comments in {$categoryName} (" . count($comments) . ')')
				->add(...$formatted->blocks)
				->asDocument()
		);
	}

	/**
	 * Remove all comments from $comments that $sender does not have permission to read
	 *
	 * @param iterable<int,Comment> $comments
	 *
	 * @return list<Comment>
	 */
	public function filterInaccessibleComments(iterable $comments, string $sender): array {
		$senderAL = $this->accessManager->getAccessLevelForCharacter($sender);

		/** @var array<string,bool> */
		$accessCache = [];

		/** @var Collection<int,Comment> */
		$com = new Collection($comments);
		return $com->filter(function (Comment $comment) use (&$accessCache, $senderAL): bool {
			if (isset($accessCache[$comment->category])) {
				return $accessCache[$comment->category];
			}
			$cat = $this->getCategory($comment->category);
			$canRead = false;
			if (isset($cat)) {
				$canRead = $senderAL->atLeast($cat->min_al_read);
			}
			return $accessCache[$comment->category] = $canRead;
		})
		->values()
		->toList();
	}

	/**
	 * Format a list of comments as one section per character, or per main
	 *
	 * @param iterable<array-key,Comment> $comments
	 */
	public function formatComments(iterable $comments, bool $groupByMain, bool $addCategory=false): FormattedComments {
		/** @var array<string,list<Comment>> */
		$chars = [];
		$numComments = 0;
		foreach ($comments as $comment) {
			$chars[$comment->character] ??= [];
			$chars[$comment->character] []= $comment;
			$numComments++;
		}
		if ($groupByMain) {
			$grouped = [];
			foreach ($chars as $char => $charsComments) {
				$main = $this->altsController->getMainOf($char);
				$grouped[$main] ??= [];
				$grouped[$main] = [...$grouped[$main], ...$charsComments];
			}
		} else {
			$grouped = $chars;
		}
		$blocks = [];
		foreach ($grouped as $main => $mainsComments) {
			$list = B::ul();
			foreach ($mainsComments as $comment) {
				$list->addItem($this->formatComment($comment, $addCategory));
			}
			if (count($blocks) > 0) {
				$blocks []= B::pagebreak();
			}
			$blocks []= B::section($main, $list);
		}
		return new FormattedComments(
			numChars: count($chars),
			numComments: $numComments,
			numMains: count($grouped),
			blocks: $blocks,
		);
	}

	/** Format a single comment */
	public function formatComment(Comment $comment, bool $addCategory=false): InlineContent {
		return B::text(
			StoredText::display($this->markup, $comment->comment),
			' (',
			B::strong($comment->created_by),
			', ',
			$addCategory ? B::text(B::strong($comment->category), ', ') : null,
			B::datetime($comment->created_at),
			') [',
			B::cmd("comment del {$comment->id}", 'delete'),
			']',
		);
	}

	/** Delete a comment about a player by its ID */
	#[NCA\HandlesCommand('comment')]
	public function deleteCommentCommand(
		CmdContext $context,
		#[Remove] string $action,
		PUuid $id
	): void {
		$id = $id();

		$comment = $this->db->table(Comment::getTable())
			->where('id', $id)
			->firstObj(Comment::class);
		if (!isset($comment)) {
			$context->reply(B::formatError('The comment <kbd>{id}</kbd> does not exist.', id: $id));
			return;
		}
		$cat = $this->getCategory($comment->category);
		if (!isset($cat)) {
			$context->reply(B::formatError('The category <strong>{category}</strong> does not exist.', category: $comment->category));
			return;
		}
		if (!$this->accessManager->checkAccess($context->char->name, $cat->min_al_write)) {
			$context->reply(B::error("You don't have the necessary access level to delete this comment."));
			return;
		}
		$this->db->table(Comment::getTable())
			->where('id', $id)
			->delete();
		$context->reply(B::success('Comment deleted.'));
	}

	/**
	 * Read all comments about a list of players or their alts/main, optionally limited to a category
	 *
	 * @return list<Comment>
	 */
	public function getComments(?CommentCategory $category, string ...$characters): array {
		$query = $this->db->table(Comment::getTable())->orderBy('created_at');
		$chars = [];
		foreach ($characters as $character) {
			$altInfo = $this->altsController->getAltInfo($character);
			$chars = [...$chars, $altInfo->main, ...$altInfo->getAllValidatedAlts()];
		}
		$query->whereIn('character', $chars);
		if (isset($category)) {
			$query->where('category', $category->name);
		}

		$comments = $query->asObjArr(Comment::class);
		return $comments;
	}

	/** Count all comments about a list of players or their alts/main, optionally limited to a category */
	public function countComments(?CommentCategory $category, string ...$characters): int {
		$query = $this->db->table(Comment::getTable());
		$chars = [];
		foreach ($characters as $character) {
			$altInfo = $this->altsController->getAltInfo($character);
			$chars = [...$chars, $altInfo->main, ...$altInfo->getAllValidatedAlts()];
		}
		$query->whereIn('character', $chars);
		if (isset($category)) {
			$query->where('category', $category->name);
		}
		return $query->count();
	}

	/**
	 * Read all comments about of a category
	 *
	 * @return list<Comment>
	 */
	public function readCategoryComments(CommentCategory $category): array {
		return $this->db->table(Comment::getTable())
			->whereIlike('category', $category->name)
			->orderBy('created_at')
			->asObjArr(Comment::class);
	}

	/**
	 * Calculate how many seconds to wait before posting another comment
	 * about the same character again.
	 */
	protected function getCommentCooldown(Comment $comment): int {
		if ($comment->created_by === $this->config->main->character) {
			return 0;
		}
		$cooldown = $this->commentCooldown;
		// Get all comments about that same character
		$comments = $this->getComments(null, $comment->character);
		// Only keep those that were created by the same person creating one now
		$ownComments = array_values(
			array_filter(
				$comments,
				static function (Comment $com) use ($comment): bool {
					return $com->created_by === $comment->created_by;
				}
			)
		);
		// They are sorted by time, so last element is the newest
		$lastComment = end($ownComments);
		if ($lastComment === false) {
			return 0;
		}
		// If the age of the last comment is less than the cool-down, return the remaining cool-down
		if (time() - $lastComment->created_at < $cooldown) {
			return $cooldown - time() + $lastComment->created_at;
		}
		return 0;
	}
}
