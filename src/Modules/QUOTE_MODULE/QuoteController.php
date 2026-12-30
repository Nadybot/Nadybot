<?php declare(strict_types=1);

namespace Nadybot\Modules\QUOTE_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	DB,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Nadybot,
	ParamClass\PUuid,
	Safe,
	Types\AccessLevel,
};
use Nadybot\Core\CommandText;

/**
 * @author Lucier (RK1)
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'quote',
		accessLevel: AccessLevel::Guest,
		description: 'Add/Remove/View Quotes',
	)
]
class QuoteController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Markup $markup;

	/** Add a quote */
	#[NCA\HandlesCommand('quote')]
	public function quoteAddCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('add')] string $action,
		InlineContent $quote
	): void {
		$quoteMsg = StoredText::fromContent($quote);
		$row = $this->db->table(Quote::getTable())
			->whereIlike('msg', $quoteMsg)
			->firstObj(Quote::class);
		if (isset($row)) {
			$context->reply(B::formatError(
				'This quote has already been added as quote <strong>{id}</strong>.',
				id: $row->id->toString(),
			));
			return;
		}
		if (strlen($quoteMsg) > 1_000) {
			$context->reply(B::error('This quote is too long.'));
			return;
		}
		$poster = $context->char->name;

		$this->db->insert($quote = new Quote(
			poster: $poster,
			dt: time(),
			msg: $quoteMsg,
		));
		$context->reply(B::formatSuccess('Quote <strong>{id}</strong> has been added.', id: $quote->id->toString()));
	}

	/** Remove a quote */
	#[NCA\HandlesCommand('quote')]
	public function quoteRemoveCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action,
		PUuid $id
	): void {
		$id = $id();

		$row = $this->db->table(Quote::getTable())
			->where('id', $id)
			->firstObj(Quote::class);

		if ($row === null) {
			$context->reply(B::error('Could not find this quote. Already deleted?'));
			return;
		}
		$poster = $row->poster;

		// only author or admin can delete.
		if (($poster === $context->char->name)
			|| $this->accessManager->checkAccess($context->char->name, AccessLevel::Mod)
		) {
			$this->db->table(Quote::getTable())->delete($id);
			$context->reply(B::success('This quote has been deleted.'));
		} else {
			$context->reply(B::formatError('Only a moderator or <strong>{poster}</strong> can delete this quote.', poster: $poster));
		}
	}

	/** Search for a quote of a specific author/victim/text */
	#[NCA\HandlesCommand('quote')]
	public function quoteSearchCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('search')] string $action,
		string $search
	): void {
		$byPoster = $this->db->table(Quote::getTable())
			->whereIlike('poster', "%{$search}%")
			->asObj(Quote::class);
		// Quotes are stored as AoXML, so "&" is "&amp;" in them
		$byText = $this->db->table(Quote::getTable())
			->whereIlike('msg', '%' . CommandText::fromPlain($search) . '%')
			->asObj(Quote::class);
		if ($byPoster->isEmpty() && $byText->isEmpty()) {
			$context->reply(B::formatError('Could not find any matches for <kbd>{search}</kbd>.', search: $search));
			return;
		}
		$window = B::window("Results for: '{$search}'");
		if ($byPoster->isNotEmpty()) {
			$window->add(B::section("Quotes posted by \"{$search}\"", B::p(self::quoteLinks(...$byPoster->toList()))));
		}
		if ($byText->isNotEmpty()) {
			$window->add(B::section("Quotes that contain \"{$search}\"", B::p(self::quoteLinks(...$byText->toList()))));
		}
		$context->reply($window->asDocument());
	}

	/** Show a given quote, optionally to the org or private channel */
	#[NCA\HandlesCommand('quote')]
	public function quoteShowCommand(
		CmdContext $context,
		#[NCA\Parameter\StrChoice('org', 'priv')] ?string $channel,
		PUuid $id
	): void {
		$id = $id();
		$result = $this->getQuoteInfo($id);

		if ($result === null) {
			$context->reply(B::formatError('No quote found with ID <kbd>{id}</kbd>.', id: $id));
			return;
		}
		$msg = $result;
		if (!isset($channel)) {
			$context->reply($msg);
			return;
		}
		if ($channel === 'priv') {
			$this->chatBot->sendPrivate($msg);
		} else {
			$this->chatBot->sendGuild($msg);
		}
	}

	/** Show a random quote */
	#[NCA\HandlesCommand('quote')]
	public function quoteShowRandomCommand(CmdContext $context): void {
		// choose a random quote to show
		$result = $this->getQuoteInfo(null);

		$context->reply($result ?? B::text('There are no quotes to show.'));
	}

	/** The quote with a link to its details, a random one without $id */
	public function getQuoteInfo(null|string|\Stringable $id=null): ?Content {
		$count = $this->db->table(Quote::getTable())->count();

		if ($count === 0) {
			return null;
		}

		if ($id === null) {
			$row = $this->db->table(Quote::getTable())
				->inRandomOrder()
				->firstObj(Quote::class);
		} else {
			$row = $this->db->table(Quote::getTable())
				->where('id', $id)
				->firstObj(Quote::class);
		}

		/** @var ?Quote $row */
		if (!isset($row)) {
			return null;
		}

		$quoteText = StoredText::display($this->markup, $row->msg);
		$actions = [];
		if ($this->config->general->orgName !== '') {
			$actions []= B::text('[', B::cmd("quote org {$row->id}", 'To orgchat'), ']');
		}
		$actions []= B::text('[', B::cmd("quote priv {$row->id}", 'To Privchat'), ']');
		$byPoster = $this->db->table(Quote::getTable())
			->where('poster', $row->poster)
			->asObj(Quote::class);
		$window = B::window('Quote')->add(
			B::dl()
				->addField('ID', B::text(B::strong($row->id->toString()), " of {$count}"))
				->addField('Poster', B::strong($row->poster))
				->addField('Date', B::strong(B::datetime($row->dt)))
				->addField('Quote', B::strong($quoteText))
				->addField('Action', B::join($actions, ' ')),
			B::section("Quotes posted by \"{$row->poster}\"", B::p(self::quoteLinks(...$byPoster->toList()))),
		);
		return B::p($window->link('Quote'), ': "', $quoteText, '"');
	}

	#[
		NCA\NewsTile(
			name: 'quote',
			description: 'Displays a random quote from your quote database',
			example: "» [Team] This is a random quote from Player 1\n".
				'» [Team] And a witty response from Player 2'
		)
	]
	public function quoteTile(string $sender): ?Content {
		$row = $this->db->table(Quote::getTable())
			->inRandomOrder()
			->firstObj(Quote::class);
		if (!isset($row)) {
			return null;
		}
		$lines = [];
		foreach (Safe::pregSplit("/ (?=(?:\(\d{2}:\d{2}\) )?\[[a-zA-Z 0-9-]+\])/", $row->msg) as $part) {
			foreach (explode("\n", $part) as $line) {
				$lines []= B::text('» ', StoredText::display($this->markup, $line));
			}
		}
		return B::p(B::join($lines, B::br()));
	}

	/** Links to show the quotes, separated by commas */
	private static function quoteLinks(Quote ...$quotes): InlineContent {
		return B::join(array_map(
			static fn (Quote $quote): InlineContent => B::cmd("quote {$quote->id}", $quote->id->toString()),
			$quotes,
		));
	}
}
