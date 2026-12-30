<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\BAN;

use function Amp\async;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Package\Out\PrivateChannelKick;
use InvalidArgumentException;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Str,
	AuditAction,
	CmdContext,
	Config\BotConfig,
	DB,
	DBSchema\Audit,
	DBSchema\BanEntry,
	DBSchema\Player,
	EventManager,
	Events\ConnectEvent,
	Events\TimerEvent,
	Exceptions\SQLException,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\PLAYER_LOOKUP\GuildManager,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PDuration,
	Types\AccessLevel,
	Types\ImporterInterface,
	Types\Status,
	Util,
};
use Nadybot\Modules\ORGLIST_MODULE\Organization;
use Nadybot\Modules\WHOIS_MODULE\NameHistory;
use Psr\Log\LoggerInterface;
use Throwable;

#[
	NCA\Instance,
	NCA\Importer(key: 'banlist', class: ExportedBan::class),
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'ban',
		accessLevel: AccessLevel::Mod,
		description: 'Ban a character from this bot',
		defaultStatus: Status::Enabled
	),
	NCA\DefineCommand(
		command: 'banlist',
		accessLevel: AccessLevel::Mod,
		description: 'Shows who is on the banlist',
		defaultStatus: Status::Enabled
	),
	NCA\DefineCommand(
		command: 'unban',
		accessLevel: AccessLevel::Mod,
		description: 'Unban a character from this bot',
		defaultStatus: Status::Enabled
	),
	NCA\DefineCommand(
		command: 'orgban',
		accessLevel: AccessLevel::Mod,
		description: 'Ban or unban a whole org',
		alias: 'orgbans'
	),
]
class BanController extends ModuleInstance implements ImporterInterface {
	/** Always ban all alts, not just 1 char */
	#[NCA\Setting\Boolean]
	public bool $banAllAlts = false;

	/** Notify character when banned from bot */
	#[NCA\Setting\Boolean]
	public bool $notifyBannedPlayer = true;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private GuildManager $guildManager;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private DB $db;

	/**
	 * List of all banned players, indexed by UID
	 *
	 * @var array<int,BanEntry>
	 */
	private array $banlist = [];

	/**
	 * List of all banned orgs, indexed by guild_id
	 *
	 * @var array<int,BannedOrg>
	 */
	private array $orgbanlist = [];

	#[NCA\Inject]
	private Markup $markup;

	/** Upload banlist into memory */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function initializeBanList(ConnectEvent $eventObj): void {
		$this->uploadBanlist();
		$this->uploadOrgBanlist();
	}

	/** Temporarily ban a player from this bot */
	#[NCA\HandlesCommand('ban')]
	#[NCA\Help\Group('ban')]
	#[NCA\Help\Example('ban badplayer 2 weeks for ninja-looting')]
	public function banPlayerWithTimeAndReasonCommand(
		CmdContext $context,
		PCharacter $who,
		PDuration $duration,
		#[Str('for', 'reason')] string $for,
		InlineContent $reason
	): void {
		$this->banAndReport($context, $who(), $duration->toSecs(), $reason);
	}

	/** Temporarily ban a player from this bot, not giving any reason */
	#[NCA\HandlesCommand('ban')]
	#[NCA\Help\Group('ban')]
	#[NCA\Help\Example('ban badplayer 2 weeks')]
	public function banPlayerWithTimeCommand(
		CmdContext $context,
		PCharacter $who,
		PDuration $duration
	): void {
		$this->banAndReport($context, $who(), $duration->toSecs(), null);
	}

	/** Permanently ban a player from this bot */
	#[NCA\HandlesCommand('ban')]
	#[NCA\Help\Group('ban')]
	#[NCA\Help\Example('ban badplayer for ninja-looting')]
	public function banPlayerWithReasonCommand(
		CmdContext $context,
		PCharacter $who,
		#[Str('for', 'reason')] string $for,
		InlineContent $reason
	): void {
		$this->banAndReport($context, $who(), null, $reason);
	}

	/** Permanently ban a player from this bot, without giving a reason */
	#[NCA\HandlesCommand('ban')]
	#[NCA\Help\Group('ban')]
	#[NCA\Help\Example('ban badplayer')]
	public function banPlayerCommand(CmdContext $context, PCharacter $who): void {
		$this->banAndReport($context, $who(), null, null);
	}

	/**
	 * List the current ban list, optionally searching for &lt;search&gt;
	 * The search supports ? and * as wildcards
	 */
	#[NCA\HandlesCommand('banlist')]
	#[NCA\Help\Group('ban')]
	#[NCA\Help\Example('banlist nady*', 'to search for characters starting with nady')]
	#[NCA\Help\Example('banlist *iut*', 'to search for characters containing iut')]
	public function banlistCommand(CmdContext $context, ?string $search): void {
		$banlist = $this->getBanlist();
		if (isset($search)) {
			$banlist = array_filter(
				$banlist,
				static function (BanEntry $entry) use ($search): bool {
					return isset($entry->name) && fnmatch($search, $entry->name, \FNM_CASEFOLD);
				}
			);
		}
		$count = count($banlist);
		if ($count === 0) {
			if (isset($search)) {
				$context->reply(B::format('No one matching <kbd>{search}</kbd> is currently banned from this bot.', search: $search));
			} else {
				$context->reply(B::text('No one is currently banned from this bot.'));
			}
			return;
		}
		$title = isset($search) ? "Banlist matches for '{$search}' ({$count})" : "Banlist ({$count})";
		$window = B::window($title);
		foreach ($banlist as $ban) {
			if (!isset($ban->name)) {
				continue;
			}
			$fields = B::dl()
				->addField('Date', isset($ban->time) ? B::datetime($ban->time) : null)
				->addField('By', $ban->admin)
				->addField('Ban ends', (isset($ban->banend) && $ban->banend !== 0) ? B::duration($ban->banend - time()) : 'Never');
			if (isset($ban->reason) && $ban->reason !== '') {
				$fields->addField('Reason', StoredText::display($this->markup, $ban->reason));
			}
			$window->add(B::pagebreak(), B::section($ban->name)->add($fields));
		}
		$context->reply($window->asDocument());
	}

	/** Un-bans a character and all their alts from this bot */
	#[NCA\HandlesCommand('unban')]
	#[NCA\Help\Group('ban')]
	public function unbanAllCommand(
		CmdContext $context,
		#[Str('all')] string $all,
		PCharacter $who
	): void {
		$who = $who();

		$charId = $this->chatBot->getUid($who);
		if ($charId === null) {
			$context->reply(B::formatError("Player <strong>{who}</strong> doesn't exist.", who: $who));
			return;
		}
		if (!$this->isBanned($charId)) {
			$context->reply(B::formatError('<strong>{who}</strong> is not banned on this bot.', who: $who));
			return;
		}

		$altInfo = $this->altsController->getAltInfo($who);
		$toUnban = [$altInfo->main, ...$altInfo->getAllValidatedAlts()];
		foreach ($toUnban as $charName) {
			$charId = $this->chatBot->getUid($charName);
			if (!isset($charId) || !$this->isBanned($charId)) {
				continue;
			}
			$this->remove($charId);
			$event = new SyncBanDeleteEvent(
				uid: $charId,
				name: $charName,
				unbanned_by: $context->char->name,
				forceSync: $context->forceSync,
			);
			$this->eventManager->dispatch($event);
		}

		$context->reply(B::formatSuccess('You have unbanned <strong>{who}</strong> and all their alts from this bot.', who: $who));
		$this->notifyUnban($context, $who);
	}

	/** Un-bans a character from this bot */
	#[NCA\HandlesCommand('unban')]
	#[NCA\Help\Group('ban')]
	public function unbanCommand(CmdContext $context, PCharacter $who): void {
		$who = $who();

		$charId = $this->chatBot->getUid($who);
		if (!isset($charId)) {
			$context->reply(B::formatError("Player <strong>{who}</strong> doesn't exist.", who: $who));
			return;
		}
		if (!$this->isBanned($charId)) {
			$context->reply(B::formatError('<strong>{who}</strong> is not banned on this bot.', who: $who));
			return;
		}

		$this->remove($charId);

		$event = new SyncBanDeleteEvent(
			uid: $charId,
			name: $who,
			unbanned_by: $context->char->name,
			forceSync: $context->forceSync,
		);
		$this->eventManager->dispatch($event);

		$context->reply(B::formatSuccess('You have unbanned <strong>{who}</strong> from this bot.', who: $who));
		$this->notifyUnban($context, $who);
	}

	/** Check temp bans to see if they have expired */
	#[NCA\Timer(interval: '1min', defaultStatus: Status::Enabled)]
	public function checkTempBan(TimerEvent $eventObj): void {
		$numRows = $this->db->table(BanEntry::getTable())
			->whereNotNull('banend')
			->where('banend', '!=', 0)
			->where('banend', '<', time())
			->delete();

		if ($numRows > 0) {
			$this->uploadBanlist();
		}

		$numRows = $this->db->table(BannedOrg::getTable())
			->whereNotNull('end')
			->where('end', '<', time())
			->delete();

		if ($numRows > 0) {
			$this->orgbanlist = array_filter(
				$this->orgbanlist,
				static function (BannedOrg $ban): bool {
					return !isset($ban->end) || $ban->end >= time();
				}
			);
		}
	}

	/**
	 * Actually add $charId to the ban list with optional duration and reason
	 *
	 * @param int         $charId The UID of the player to ban
	 * @param string      $sender The name of the player banning them
	 * @param null|int    $length length of the ban in s, or null/0 for unlimited
	 * @param null|string $reason Optional reason for the ban, as AoXML
	 *
	 * @return bool true on success, false on failure
	 *
	 * @throws SQLException
	 */
	public function add(int $charId, string $sender, ?int $length, ?string $reason): bool {
		$banEnd = 0;
		if ($length !== null) {
			$banEnd = time() + $length;
		}

		try {
			$this->db->awaitBeginTransaction();
			$inserted = $this->db->insert(new BanEntry(
				charid: $charId,
				admin: $sender,
				time: time(),
				reason: $reason,
				banend: $banEnd,
			));
		} catch (Throwable) {
			$this->db->rollback();
			return false;
		}
		$this->db->commit();
		$this->uploadBanlist();

		$charName = $this->chatBot->getName($charId);
		if (!is_string($charName)) {
			$charName = (string)$charId;
		}
		$audit = new Audit(
			actor: $sender,
			actee: $charName,
			action: $banEnd ? AuditAction::TempBan : AuditAction::PermBan,
			value: isset($reason) ? StoredText::plain($reason) : null,
		);
		$this->accessManager->addAudit($audit);

		return $inserted === 1;
	}

	/** Remove $charId from the ban list */
	public function remove(int $charId): bool {
		$deleted = $this->db->table(BanEntry::getTable())
			->where('charid', $charId)
			->delete();

		if ($deleted === 0) {
			return false;
		}
		unset($this->banlist[$charId]);

		return true;
	}

	/** Sync the ban list from the database */
	public function uploadBanlist(): void {
		$this->banlist = [];

		$bans = $this->db->table(BanEntry::getTable())
			->orderBy('time')
			->asObj(BanEntry::class);

		$bannedUids = $bans->pluckInts('charid')->toList();

		$names = $this->db->table(BanEntry::getTable(), 'bl')
			->join(NameHistory::getTable(as: 'nh'), 'bl.charid', 'nh.charid')
			->where('nh.dimension', $this->db->getDim())
			->orderBy('nh.dt')
			->select('nh.*')
			->asObj(NameHistory::class)
			->keyByInt('charid');

		$players = $this->playerManager
			->searchByUids($this->db->getDim(), ...$bannedUids)
			->keyByInt('charid');
		$bans->each(function (BanEntry $ban) use ($players, $names): void {
			$ban->name = $players->get($ban->charid)->name
				?? $this->chatBot->getName($ban->charid)
				?? $names->get($ban->charid)->name
				?? (string)$ban->charid;
			$this->banlist[$ban->charid] = $ban;
		});
	}

	/** Sync the org-banlist from the database */
	public function uploadOrgBanlist(): void {
		$this->db->table(BannedOrg::getTable())
			->asObj(BannedOrg::class)
			->each(function (BannedOrg $ban): void {
				$this->addOrgToBanlist($ban);
			});
	}

	/**
	 * Check if $charId is banned
	 *
	 * @psalm-assert-if-true non-empty-array<int,BanEntry> $this->banlist
	 */
	public function isBanned(int $charId): bool {
		return isset($this->banlist[$charId]);
	}

	public function isOnBanlist(int $charId): bool {
		if ($this->isBanned($charId)) {
			return true;
		}
		if (!count($this->orgbanlist)) {
			return false;
		}
		$name = $this->chatBot->getName($charId, true);
		if ($name === null) {
			return true;
		}
		$player = $this->playerManager->byName($name);
		if (!isset($player) || !isset($player->guild_id)) {
			return false;
		}

		return isset($this->orgbanlist[$player->guild_id]);
	}

	public function orgIsBanned(int $orgId): bool {
		return isset($this->orgbanlist[$orgId]);
	}

	/** @return array<int,BanEntry> */
	public function getBanlist(): array {
		return $this->banlist;
	}

	/** List all currently banned org */
	#[NCA\HandlesCommand('orgban')]
	#[NCA\Help\Group('ban')]
	public function orgbanListCommand(CmdContext $context): void {
		$count = count($this->orgbanlist);
		if ($count === 0) {
			$context->reply(B::text('No orgs are banned at the moment'));
			return;
		}
		$window = B::window("Banned orgs ({$count})");
		foreach ($this->orgbanlist as $ban) {
			$window->add(B::pagebreak(), $this->renderBannedOrg($ban));
		}
		$context->reply($window->asDocument());
	}

	/** A section about the ban of an org */
	public function renderBannedOrg(BannedOrg $ban): Content {
		$fields = B::dl()
			->addField('Banned by', $ban->banned_by)
			->addField('Ban starts', B::datetime($ban->start))
			->addField('Ban ends', isset($ban->end) ? B::datetime($ban->end) : null)
			->addField('Reason', StoredText::display($this->markup, $ban->reason));
		return B::section($ban->org_name ?? (string)$ban->org_id)->add(
			$fields,
			B::format('[{remove}]', remove: B::cmd("orgban rem {$ban->org_id}", 'remove')),
		);
	}

	/** Ban a whole organization from the bot by their org id */
	#[NCA\HandlesCommand('orgban')]
	#[NCA\Help\Group('ban')]
	#[NCA\Help\Example(
		command: 'orgban add 725003 2w1d reason A bunch of oddballs',
		description: 'bans the org <i>Troet</i> for 2 weeks and 1 day from the bot'
	)]
	#[NCA\Help\Epilogue(
		"Use <cmd>help findorg</cmd> to find an org's ID.\n".
		'See <cmd>help budatime</cmd> for info on the format of the <syntax><param>duration</param></syntax> parameter.'
	)]
	public function orgbanAddByIdCommand(
		CmdContext $context,
		#[Str('add')] string $add,
		int $orgId,
		?PDuration $duration,
		#[Str('for', 'reason', 'because')] string $for,
		InlineContent $reason
	): void {
		try {
			$msg = $this->banOrg($orgId, $duration ? $duration() : null, $context->char->name, StoredText::fromContent($reason));
			$context->reply($msg ?? B::error('The system is currently not ready to process bans.'));
		} catch (Throwable $e) {
			$context->reply(B::error($e->getMessage()));
		}
	}

	/** Ban a whole organization from the bot by their org id */
	#[NCA\HandlesCommand('orgban')]
	#[NCA\Help\Group('ban')]
	#[NCA\Help\Example(
		command: 'orgban add 725003',
		description: 'bans the org <i>Troet</i> permanently from the bot'
	)]
	public function orgbanAddByIdWithoutReasonCommand(
		CmdContext $context,
		#[Str('add')] string $add,
		int $orgId,
		?PDuration $duration,
	): void {
		try {
			$msg = $this->banOrg($orgId, $duration ? $duration() : null, $context->char->name, 'No reason given');
			$context->reply($msg ?? B::error('The system is currently not ready to process bans.'));
		} catch (Throwable $e) {
			$context->reply(B::error($e->getMessage()));
		}
	}

	/**
	 * A list of orgs, each with a link to ban it
	 *
	 * @param iterable<Organization> $orgs
	 */
	public function formatOrgsToBan(iterable $orgs, ?string $duration, string $reason): Content {
		$banCmd = isset($duration) ? "orgban add %d {$duration} reason {$reason}" : "orgban add %d reason {$reason}";
		$list = B::ul();
		foreach ($orgs as $org) {
			$list->addItem(B::format(
				'{org} ({id}) - {members} [{ban}]',
				org: B::style($org->faction->lower(), $org->name),
				id: $org->id,
				members: B::count($org->num_members, 'member'),
				ban: B::cmd(sprintf($banCmd, $org->id), 'ban'),
			));
		}
		return $list;
	}

	/**
	 * Ban the org $orgId and say what happened, or null if the bot is not ready yet
	 *
	 * @param string $reason Why it is banned, as AoXML
	 */
	public function banOrg(int $orgId, ?string $duration, string $bannedBy, string $reason): ?InlineContent {
		if ($this->orgIsBanned($orgId)) {
			return B::formatError('<strong>{org}</strong> is already banned.', org: $this->orgbanlist[$orgId]->org_name);
		}
		$endDate = null;
		if (isset($duration)) {
			$durationInSecs = Util::parseTime($duration);
			if ($durationInSecs === 0) {
				return B::formatError('<kbd>{duration}</kbd> is not a valid duration.', duration: $duration);
			}
			$endDate = time() + $durationInSecs;
		}
		$ban = new BannedOrg(
			org_id: $orgId,
			banned_by: $bannedBy,
			start: time(),
			end: $endDate,
			reason: $reason,
			org_name: "org #{$orgId}",
		);
		$this->db->insert($ban);
		return $this->addOrgToBanlist($ban);
	}

	/** Remove an organization from the ban list, given their org id */
	#[NCA\HandlesCommand('orgban')]
	#[NCA\Help\Group('ban')]
	public function orgbanRemCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $rem,
		int $orgId
	): void {
		if (!$this->orgIsBanned($orgId)) {
			$guild = $this->guildManager->byId($orgId);
			if (!isset($guild)) {
				$context->reply(B::formatError('<kbd>{id}</kbd> is not a valid org id.', id: $orgId));
				return;
			}
			$context->reply(B::formatError(
				'{org} is currently not banned.',
				org: B::style($guild->orgside->lower(), $guild->orgname),
			));
			return;
		}
		$ban = $this->orgbanlist[$orgId];
		$this->db->table(BannedOrg::getTable())
			->where('org_id', $orgId)
			->delete();
		$context->reply(B::formatSuccess('Removed <strong>{org}</strong> from the banlist.', org: $ban->org_name));
		unset($this->orgbanlist[$orgId]);
	}

	/** Sync external bans */
	#[NCA\HandlesEvent]
	public function processBanSyncEvent(SyncBanEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$this->add($event->uid, $event->banned_by, $event->banned_until, isset($event->reason) ? StoredText::fromBbml($event->reason) : null);
	}

	/** Sync external ban lifts */
	#[NCA\HandlesEvent]
	public function processBanDeleteSyncEvent(SyncBanDeleteEvent $event): void {
		if ($event->isLocal()) {
			return;
		}
		$this->remove($event->uid);
	}

	/** @param list<object> $data A list of all mains and their alts */
	public function import(DB $db, LoggerInterface $logger, array $data, array $rankMap): void {
		$numImported = 0;
		$logger->notice('Importing {num_bans} ban(s)', [
			'num_bans' => count($data),
		]);
		$db->awaitBeginTransaction();
		try {
			$logger->notice('Deleting all bans');
			$db->table(BanEntry::getTable())->truncate();
			foreach ($data as $ban) {
				if (!($ban instanceof ExportedBan)) {
					throw new InvalidArgumentException('BanController::import() was called with wrong banlist format');
				}

				/** @psalm-suppress PossiblyNullArgument */
				$id = $ban->character->id ?? $this->chatBot->getUid($ban->character->name);
				if (!isset($id)) {
					continue;
				}
				$db->insert(new BanEntry(
					charid: $id,
					admin: $ban->bannedBy?->tryGetName() ?? $this->config->main->character,
					time: $ban->banStart ?? time(),
					reason: StoredText::fromBbml($ban->banReason ?? 'None given'),
					banend: $ban->banEnd ?? 0,
				));
				$numImported++;
			}
		} catch (Throwable $e) {
			$logger->error('{error}. Rolling back changes.', [
				'error' => rtrim($e->getMessage(), '.'),
				'exception' => $e,
			]);
			$db->rollback();
			return;
		}
		$db->commit();
		$this->uploadBanlist();
		$this->logger->notice('{num_imported} bans successfully imported', [
			'num_imported' => $numImported,
		]);
	}

	protected function addOrgToBanlist(BannedOrg $ban): ?InlineContent {
		$this->orgbanlist[$ban->org_id] = $ban;
		if (!$this->chatBot->isReady()) {
			return null;
		}

		$guild = $this->guildManager->byId($ban->org_id);

		$ban->org_name = (string)$ban->org_id;
		if (isset($guild)) {
			$ban->org_name = $guild->orgname;
		}
		// @phpstan-ignore isset.initializedProperty
		if (!isset($this->orgbanlist[$ban->org_id])) {
			return B::formatError(
				'Not adding <strong>{org}</strong> to the banlist, '.
				'because they were unbanned before we finished looking up data.',
				org: $ban->org_name,
			);
		}
		$this->orgbanlist[$ban->org_id] = $ban;
		// Kick all org members from our private chat
		if (isset($guild)) {
			foreach ($guild->members as $name => $char) {
				if ($this->chatBot->inChatlist($char->name)) {
					$this->logger->notice('Kicking banned char {name} from private channel', [
						'name' => $char->name,
					]);
					$package = new PrivateChannelKick(charId: $char->charid);
					$this->chatBot->sendPackage($package);
				}
			}
		}
		return B::formatSuccess('Added <strong>{org}</strong> to the banlist.', org: $ban->org_name);
	}

	/** This helper method bans player with given arguments. */
	private function banPlayer(string $who, string $sender, ?int $length, ?string $reason, CmdContext $context): BanResult {
		$toBan = [$who];
		if ($this->banAllAlts) {
			$altInfo = $this->altsController->getAltInfo($who);
			$toBan = [$altInfo->main, ...$altInfo->getAllValidatedAlts()];
		}
		$numSuccess = 0;
		$numErrors = 0;
		$msgs = [];
		foreach ($toBan as $charName) {
			$charId = $this->chatBot->getUid($charName);
			if (!isset($charId)) {
				$msgs []= B::formatError('Character <strong>{name}</strong> does not exist.', name: $charName);
				$numErrors++;
				continue;
			}

			if ($this->isBanned($charId)) {
				$msgs []= B::formatError('Character <strong>{name}</strong> is already banned.', name: $charName);
				$numErrors++;
				continue;
			}

			if ($this->accessManager->compareCharacterAccessLevels($sender, $charName) <= 0) {
				$msgs []= B::formatError(
					'You must have an access level higher than <strong>{name}</strong> to perform this action.',
					name: $charName,
				);
				$numErrors++;
				continue;
			}

			if ($length === 0) {
				return new BanResult(success: false, messages: $msgs);
			}

			if ($this->add($charId, $sender, $length, $reason)) {
				$package = new PrivateChannelKick(charId: $charId);
				$this->chatBot->sendPackage($package);
				$audit = new Audit(
					actor: $sender,
					actee: $charName,
					action: AuditAction::Kick,
					value: 'banned',
				);
				$this->accessManager->addAudit($audit);
				$numSuccess++;

				$event = new SyncBanEvent(
					uid: $charId,
					name: $charName,
					banned_by: $sender,
					banned_until: $length,
					reason: isset($reason) ? StoredText::toBbml($reason) : null,
					forceSync: $context->forceSync,
				);
				$this->eventManager->dispatch($event);
				async($this->playerManager->byName(...), $charName)->ignore();
			} else {
				$numErrors++;
			}
		}
		return new BanResult(success: $numSuccess > 0, messages: $msgs);
	}

	/**
	 * Ban $who for $length seconds (null: forever), and tell the sender and,
	 * if the setting says so, $who what happened
	 */
	private function banAndReport(CmdContext $context, string $who, ?int $length, ?InlineContent $reason): void {
		$reason = isset($reason) ? StoredText::fromContent($reason) : '';
		$banResult = $this->banPlayer($who, $context->char->name, $length, $reason, $context);
		if (count($banResult->messages)) {
			$context->reply(B::join($banResult->messages, separator: B::br()));
		}
		if (!$banResult->success) {
			return;
		}

		$duration = isset($length) ? B::format(' for {duration}', duration: B::duration($length)) : null;
		$permanently = isset($length) ? '' : 'permanently ';
		$context->reply(B::formatSuccess(
			'You have {permanently}banned <strong>{who}</strong> from this bot{duration}.',
			permanently: $permanently,
			who: $who,
			duration: $duration,
		));
		if (!$this->notifyBannedPlayer) {
			return;
		}
		$this->chatBot->sendMassTell(
			B::format(
				'You have been {permanently}banned from this bot by <strong>{sender}</strong>{duration}.{reason}',
				permanently: $permanently,
				sender: $context->char->name,
				duration: $duration,
				reason: ($reason !== '') ? B::format(' Reason: {reason}', reason: StoredText::display($this->markup, $reason)) : null,
			),
			$who
		);
	}

	/** Tell $who that they were unbanned, if the setting says so */
	private function notifyUnban(CmdContext $context, string $who): void {
		if ($this->notifyBannedPlayer) {
			$this->chatBot->sendMassTell(
				B::format('You have been unbanned from this bot by {sender}.', sender: $context->char->name),
				$who
			);
		}
	}
}
