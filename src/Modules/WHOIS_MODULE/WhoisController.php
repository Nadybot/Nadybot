<?php declare(strict_types=1);

namespace Nadybot\Modules\WHOIS_MODULE;

use function Amp\async;
use function Amp\Future\await;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Package;
use Nadybot\Core\{
	Attributes as NCA,
	AuditAction,
	BuddylistManager,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	DBSchema\Audit,
	DBSchema\Player,
	DB\DBType,
	Events\Event,
	Events\PackageEvent,
	Events\TimerEvent,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\BAN\BanController,
	Modules\PLAYER_LOOKUP\Directory\DirectoryFeature,
	Modules\PLAYER_LOOKUP\Directory\DirectoryRegistry,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	ParamClass\PCharacter,
	Safe,
	Types\AccessLevel,
	Types\Dimension,
};
use Nadybot\Modules\COMMENT_MODULE\CommentController;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'whois',
		accessLevel: AccessLevel::Guest,
		description: 'Show character info, online status, and name history',
		alias: ['w', 'is'],
	),
	NCA\DefineCommand(
		command: 'lookup',
		accessLevel: AccessLevel::Guest,
		description: 'Find the charId for a character',
	)
]
class WhoisController extends ModuleInstance {
	/** Add link to comments if found */
	#[NCA\Setting\Boolean]
	public bool $whoisAddComments = true;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private BanController $banController;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private DirectoryRegistry $directoryRegistry;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private CommentController $commentController;

	/** @var list<CharData> */
	private array $nameHistoryCache = [];

	/** Save cache of names and charIds to database */
	#[NCA\Timer(interval: '1min')]
	public function saveCharIds(Event $eventObj): void {
		if (!count($this->nameHistoryCache) || $this->db->inTransaction()) {
			return;
		}
		$this->db->awaitBeginTransaction();
		try {
			foreach ($this->nameHistoryCache as $entry) {
				if ($this->db->getType() === DBType::MSSQL) {
					if ($this->db->table(NameHistory::getTable())
						->where('name', $entry->name)
						->where('charid', $entry->charid)
						->where('dimension', $this->db->getDim())
						->exists()
					) {
						continue;
					}
					$this->db->insert(new NameHistory(
						name: $entry->name,
						charid: $entry->charid,
						dimension: $this->db->getDim(),
						dt: time(),
					));
				} else {
					$this->db->table(NameHistory::getTable())
						->insertOrIgnore([
							'name' => $entry->name,
							'charid' => $entry->charid,
							'dimension' => $this->db->getDim(),
							'dt' => time(),
						]);
				}
			}
		} catch (Throwable $e) {
			$this->logger->error('Error saving lookup-cache: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
			$this->db->rollback();
			return;
		}
		$this->db->commit();

		$this->nameHistoryCache = [];
	}

	/** Records names and charIds */
	#[NCA\HandlesEvent(mask: ['packet(20)', 'packet(21)'])]
	public function recordCharIds(PackageEvent $eventObj): void {
		$packet = $eventObj->packet->package;
		assert(
			($packet instanceof Package\In\CharacterName)
			|| ($packet instanceof Package\In\CharacterLookupResult),
			'Cannot record UIDs or names for packates other than lookup-results or caches'
		);
		if ($packet->charId > 0 && $packet->charId >= 4_294_967_295) {
			return;
		}
		if (!$this->chatBot->isRealCharacter($packet->charId)) {
			return;
		}
		$this->nameHistoryCache []= new CharData(
			charid: $packet->charId,
			name: $packet->name,
		);
	}

	/** Show the name(s) for a character id */
	#[NCA\HandlesCommand('lookup')]
	public function lookupIdCommand(CmdContext $context, int $charID): void {
		$name = $this->chatBot->getName($charID);
		if (isset($name)) {
			$this->saveCharIds(new TimerEvent(60));
		}

		$players = $this->db->table(NameHistory::getTable())
			->where('charid', $charID)
			->where('dimension', $this->db->getDim())
			->orderByDesc('dt')
			->asObj(NameHistory::class);
		$count = count($players);

		if ($count === 0) {
			$context->reply(B::formatError(
				'No history available for character id <kbd>{charID}</kbd>. '.
				"Either that character is currently inactive, or doesn't exist.",
				charID: $charID,
			));
			return;
		}
		$rows = [];
		foreach ($players as $player) {
			$rows []= B::text(
				B::cmd("lookup {$player->name}", $player->name),
				' ',
				B::datetime($player->dt),
			);
		}
		$window = B::window("Name History for {$charID} ({$count})");
		$window->add(
			B::section("Known names for {$charID}")->add(B::join($rows, B::br()))
		);

		$context->reply($window->asDocument());
	}

	/** Show the character id for a character */
	#[NCA\HandlesCommand('lookup')]
	public function lookupNameCommand(CmdContext $context, PCharacter $char): void {
		$name = $char();

		$players = $this->db->table(NameHistory::getTable())
			->where('name', $name)
			->where('dimension', $this->db->getDim())
			->orderByDesc('dt')
			->asObj(NameHistory::class);
		$count = count($players);

		if ($count === 0) {
			$context->reply(B::formatError(
				'No history available for character <kbd>{name}</kbd>.',
				name: $name,
			));
			return;
		}
		$rows = [];
		foreach ($players as $player) {
			$rows []= B::text(
				B::cmd("lookup {$player->charid}", (string)$player->charid),
				' ',
				B::datetime($player->dt),
			);
		}
		$window = B::window("Character Ids for {$name} ({$count})");
		$window->add(
			B::section("Known IDs of {$name}")->add(B::join($rows, B::br()))
		);

		$context->reply($window->asDocument());
	}

	public function getNameHistory(int $charID, int $dimension): Content {
		$data = $this->db->table(NameHistory::getTable())
			->where('charid', $charID)
			->where('dimension', $dimension)
			->orderByDesc('dt')
			->asObj(NameHistory::class);

		$history = B::section('Name History');
		if (count($data) === 0) {
			return $history->add('No name history available');
		}
		$rows = [];
		foreach ($data as $row) {
			$rows []= B::text(B::strong($row->name), ' ', B::datetime($row->dt));
		}
		return $history->add(B::join($rows, B::br()));
	}

	/** Show character info, online status, and name history for a character */
	#[NCA\HandlesCommand('whois')]
	public function whoisNameCommand(CmdContext $context, PCharacter $char, ?int $dimension): void {
		$name = $char();
		$dimension ??= $this->config->main->dimension;
		$uid = null;
		if ($dimension === $this->config->main->dimension) {
			$uid = $this->chatBot->getUid($name);
		}
		if (isset($uid)) {
			/**
			 * @var bool    $online
			 * @var ?Player $player
			 */
			[$online, $player] = await([
				async($this->buddylistManager->checkIsOnline(...), $uid),
				async($this->playerManager->byName(...), $name, $dimension),
			]);
			$msg = $this->playerToWhois($player, $name, $online, $dimension);
			$context->reply($msg);
			return;
		}
		$player = $this->playerManager->lookup($name, $dimension);
		if (!isset($player)) {
			$context->reply(B::formatError(
				'Character <kbd>{name}</kbd> does not exist.',
				name: $name,
			));
			return;
		}
		$msg = $this->playerToWhois($player, $name, false, $dimension);
		$context->reply($msg);
	}

	/** Show character info, online status, and name history for a character */
	#[NCA\HandlesCommand('whois')]
	public function whoisIdCommand(CmdContext $context, int $uid): void {
		$name = $this->chatBot->getName($uid);
		if (!isset($name)) {
			$context->reply(B::formatError(
				'The user ID {uid} does not exist.',
				uid: $uid,
			));
			return;
		}

		/**
		 * @var bool    $online
		 * @var ?Player $player
		 */
		[$online, $player] = await([
			async($this->buddylistManager->checkIsOnline(...), $uid),
			async($this->playerManager->byName(...), $name),
		]);
		$msg = $this->playerToWhois($player, $name, $online, $this->config->main->dimension);
		$context->reply($msg);
	}

	public function getFullName(Player $whois): string {
		$msg = '';

		if (strlen($whois->firstname)) {
			$msg .= $whois->firstname . ' ';
		}

		$msg .= "\"{$whois->name}\"";

		if (strlen($whois->lastname)) {
			$msg .= ' ' . $whois->lastname;
		}

		return $msg;
	}

	/**
	 * Determine the breakpoints where the audits indicate a new member was added/removed
	 *
	 * @param Collection<int,Audit> $audits
	 *
	 * @return Collection<int,Audit>
	 */
	private function getAuditBreakpoints(Collection $audits): Collection {
		/** @var Collection<string,Collection<int,Audit>> */
		$auditGroups = $audits->groupByString(static function (Audit $audit): string {
			return (string)$audit->time->getTimestamp();
		});

		/** @var array<string,bool> */
		$rank = [];

		/** @var Collection<int,Audit> */
		$result = new Collection();
		foreach ($auditGroups as $time => $audits2) {
			$wasMember = count($rank) > 0;
			$addAction = null;
			$delAction = null;
			foreach ($audits2 as $audit) {
				if (!isset($audit->value)) {
					continue;
				}
				if (!count($matches = Safe::pregMatch("/\((.+?)\)/", $audit->value))) {
					continue;
				}
				if ($audit->action === AuditAction::AddRank) {
					$rank[$matches[1]] = true;
					$addAction = $audit;
				} elseif ($audit->action === AuditAction::DelRank) {
					unset($rank[$matches[1]]);
					$delAction = $audit;
				}
			}
			$isMember = count($rank) > 0;
			// @mago-expect analysis:impossible-condition,redundant-logical-operation,redundant-logical-operation
			if (!$wasMember && $isMember && isset($addAction)) {
				$result->push($addAction);
				// @mago-expect analysis:impossible-condition,redundant-logical-operation,redundant-logical-operation
			} elseif ($wasMember && !$isMember && isset($delAction)) {
				$result->push($delAction);
			}
		}
		return $result;
	}

	/** Get the dimension parameter to append to commands for $dimension */
	private function dimSuffix(int $dimension): string {
		return ($dimension === $this->config->main->dimension) ? '' : " {$dimension}";
	}

	/** Get the links to look up and to show the history of $name on $dimension */
	private function getNameLinks(string $name, int $dimension): ?InlineContent {
		$links = [];

		// !lookup only knows the names and IDs of our own dimension
		if ($dimension === $this->config->main->dimension) {
			$links []= B::cmd("lookup {$name}", '[lookup]');
		}
		if ($this->directoryRegistry->supports(DirectoryFeature::History, $dimension)) {
			$links []= B::cmd("history {$name}" . $this->dimSuffix($dimension), '[history]');
		}

		// Characters on Funcom's servers might have existed on the merged RK1 and RK2
		if (Dimension::isFuncomDimension($dimension)) {
			foreach ([1, 2] as $oldDimension) {
				if ($this->directoryRegistry->supports(DirectoryFeature::History, $oldDimension)) {
					$links []= B::cmd("history {$name} {$oldDimension}", '[' . Dimension::nameOf($oldDimension) . ']');
				}
			}
		}
		if (count($links) === 0) {
			return null;
		}
		return B::text(' ', B::join($links, ' '));
	}

	/** Get the whois message for $name with detailed info, online status, comments and alts */
	private function playerToWhois(?Player $whois, string $name, bool $online, int $dimension): Document {
		// Everything the bot knows by itself (chat IDs, name history, alts, bans, ...)
		// is only valid for its own dimension
		$isOwnDimension = $dimension === $this->config->main->dimension;
		$charID = $isOwnDimension ? $this->chatBot->getUid($name) : $whois?->charid;
		if ($charID === 0) {
			$charID = null;
		}
		$nameLinks = $this->getNameLinks($name, $dimension);
		$charIdLinks = null;
		if ($isOwnDimension && $charID !== null) {
			$charIdLinks = B::text(' ', B::cmd("lookup {$charID}", '[lookup]'));
		}

		if ($whois === null) {
			$basic = B::window("Basic Info for {$name}")
				->add(B::orange('Note: Could not retrieve detailed info for character.'));
			$card = B::dl()
				->addField('Name', B::text(B::strong($name), $nameLinks));
			if (isset($charID)) {
				$card->addField(
					'Character ID',
					B::text(B::strong((string)$charID), $charIdLinks),
				);
			}
			$basic->add($card);
			if ($isOwnDimension && isset($charID)) {
				$basic->add($this->getNameHistory($charID, $this->config->main->dimension));
			}
			return $basic->asDocument();
		}
		$altInfo = $isOwnDimension ? $this->altsController->getAltInfo($name) : null;

		$card = B::dl()->addField(
			'Name',
			B::text(B::strong($this->getFullName($whois)), $nameLinks),
		);
		$nick = $altInfo?->getNick();
		if (isset($nick)) {
			$card->addField('Nickname', B::strong($nick));
		}
		if (isset($whois->guild) && $whois->guild !== '') {
			$orgLinks = [
				B::cmd("whoisorg {$whois->guild_id}" . $this->dimSuffix($dimension), '[info]'),
			];
			// !orglist only works for orgs on our own dimension
			if ($isOwnDimension) {
				$orgLinks []= B::cmd("orglist {$whois->guild_id}", '[see members]');
			}
			$card->addField('Org', B::text(
				B::strong($whois->guild),
				' (',
				B::strong((string)$whois->guild_id),
				') ',
				B::join($orgLinks, ' '),
			));
			$card->addField('Org Rank', B::text(
				B::strong($whois->guild_rank),
				' (',
				B::strong((string)$whois->guild_rank_id),
				')',
			));
		}
		$card
			->addField('Breed', B::strong($whois->breed))
			->addField('Gender', B::strong($whois->gender))
			->addField('Profession', B::text(
				B::strong($whois->profession?->value),
				' (',
				B::strong(trim($whois->prof_title)),
				')',
			))
			->addField('Level', B::strong($whois->level))
			->addField('AI Level', B::text(
				B::green($whois->ai_level),
				' (',
				B::strong($whois->ai_rank),
				')',
			))
			->addField('Faction', $whois->faction->styled())
			->addField('Head Id', B::strong($whois->head_id));
		if ($isOwnDimension) {
			if ($online) {
				$card->addField('Status', B::on('Online'));
			} elseif ($charID === null) {
				$card->addField('Status', B::off('Inactive'));
			} else {
				$card->addField('Status', B::off('Offline'));
			}
		} else {
			$card->addField('Dimension', B::text(
				B::strong(Dimension::nameOf($whois->dimension)),
				" ({$whois->dimension})",
			));
		}
		if ($charID !== null) {
			$card->addField(
				'Character ID',
				B::text(B::strong((string)$charID), $charIdLinks),
			);
		}

		$window = B::window("Detailed Info for {$name}")
			->add($card, B::p('Source: ', B::strong($whois->source)));
		if ($isOwnDimension && $charID !== null) {
			$window->add($this->getNameHistory($charID, $this->config->main->dimension));
		}
		if ($isOwnDimension && $this->altsController->getMainOf($name) === $name) {
			$audits = $this->db->table(Audit::getTable())
				->where('actee', $name)
				->whereIn('action', [
					AuditAction::AddRank,
					AuditAction::DelRank,
				])
				->orderBy('time')
				->orderBy('id')
				->asObj(Audit::class);
			$breakPoints = $this->getAuditBreakpoints($audits);
			if ($breakPoints->isNotEmpty()) {
				/** @var Audit $lastAction */
				$lastAction = $breakPoints->last();
				$window->add(B::p(
					($lastAction->action === AuditAction::AddRank)
						? 'Added to bot: '
						: 'Removed from bot: ',
					B::strong(B::datetime($lastAction->time->getTimestamp())),
					' by ',
					B::strong($lastAction->actor),
				));
			}
		}
		if ($isOwnDimension && isset($charID)) {
			$isBanned = $this->banController->isOnBanlist($charID);
			if ($isBanned) {
				if (isset($whois->guild_id) && $this->banController->orgIsBanned($whois->guild_id)) {
					$window->add(B::p(B::red("{$whois->guild} is banned on this bot")));
				} else {
					$window->add(B::p(B::red("{$whois->name} is banned on this bot")));
				}
			}
		}

		$pieces = [$this->playerManager->getInfo($whois)];
		if ($isOwnDimension) {
			$pieces []= ' :: ';
			if ($online) {
				$pieces []= B::on('Online');
			} elseif ($charID === null) {
				$pieces []= B::off('Inactive');
			} else {
				$pieces []= B::off('Offline');
			}
		}
		$pieces []= ' :: ';
		$pieces []= $window->link('More Info');
		if ($isOwnDimension && $this->whoisAddComments) {
			$numComments = $this->commentController->countComments(null, $whois->name);
			if ($numComments) {
				$comText = B::count($numComments, 'Comment');
				$comments = B::window($comText)->add(B::p(
					B::cmd("comments get {$whois->name}", "Read {$comText}"),
					' if you have the necessary access level.',
				));
				$pieces []= ' :: ';
				$pieces []= $comments->link();
			}
		}
		$msg = B::document(...$pieces);
		if (!isset($altInfo) || count($altInfo->getAllValidatedAlts()) === 0) {
			return $msg;
		}
		return B::document($msg, ' :: ', $altInfo->getAltsLink(compact: true));
	}
}
