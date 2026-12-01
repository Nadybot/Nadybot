<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\ADMIN;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\{ContainerBuilder, ListBuilder};
use Nadybot\Core\{
	AccessManager,
	AdminManager,
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	BuddylistManager,
	CmdContext,
	CommandAlias,
	DB,
	DBSchema\Admin,
	DBSchema\LastOnline,
	Events\ConnectEvent,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\ALTS\NickController,
	Nadybot,
	ParamClass\PCharacter,
	Text,
	Types\AccessLevel,
	Types\CommandReply,
	Types\Status,
};
use Nadybot\Core\Modules\ALTS\AltNewMainEvent;
use Psr\Log\LoggerInterface;

/** This is the main controller with commands to modify player's admin/mod ranks */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'adminlist',
		accessLevel: AccessLevel::All,
		description: 'Shows the list of administrators and moderators',
		defaultStatus: Status::Enabled,
		alias: 'admins'
	),
	NCA\DefineCommand(
		command: 'admin',
		accessLevel: AccessLevel::Superadmin,
		description: 'Add or remove an administrator',
		defaultStatus: Status::Enabled,
	),
	NCA\DefineCommand(
		command: 'mod',
		accessLevel: AccessLevel::Admin,
		description: 'Add or remove a moderator',
		defaultStatus: Status::Enabled,
	)
]
class AdminController extends ModuleInstance {
	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private AdminManager $adminManager;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private NickController $nickController;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Setup]
	public function setup(): void {
		$this->adminManager->uploadAdmins();

		$this->commandAlias->register($this->moduleName, 'admin add', 'addadmin');
		$this->commandAlias->register($this->moduleName, 'admin rem', 'remadmin');
		$this->commandAlias->register($this->moduleName, 'mod add', 'addmod');
		$this->commandAlias->register($this->moduleName, 'mod rem', 'remmod');
	}

	/** Make &lt;who&gt; an administrator */
	#[NCA\HandlesCommand('admin')]
	#[NCA\Help\Group('ranks')]
	public function adminAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter $who
	): void {
		$intlevel = 4;
		$rankName = AccessLevel::Admin->displayName();
		$rank = Text::addArticle($rankName);

		$this->add($who(), $context->char->name, $context, $intlevel, $rank);
	}

	/** Make &lt;who&gt; a moderator */
	#[NCA\HandlesCommand('mod')]
	#[NCA\Help\Group('ranks')]
	public function modAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter $who
	): void {
		$intlevel = 3;
		$rankName = AccessLevel::Mod->displayName();
		$rank = Text::addArticle($rankName);

		$this->add($who(), $context->char->name, $context, $intlevel, $rank);
	}

	/** Demote &lt;who&gt; from administrator */
	#[NCA\HandlesCommand('admin')]
	#[NCA\Help\Group('ranks')]
	public function adminRemoveCommand(CmdContext $context, #[Remove] string $rem, PCharacter $who): void {
		$intlevel = 4;
		$rankName = AccessLevel::Admin->displayName();
		$rank = Text::addArticle($rankName);

		$this->remove($who(), $context->char->name, $context, $intlevel, $rank);
	}

	/** Demote &lt;who&gt; from moderator */
	#[NCA\HandlesCommand('mod')]
	#[NCA\Help\Group('ranks')]
	public function modRemoveCommand(CmdContext $context, #[Remove] string $rem, PCharacter $who): void {
		$intlevel = 3;
		$rankName = AccessLevel::Mod->displayName();
		$rank = Text::addArticle($rankName);

		$this->remove($who(), $context->char->name, $context, $intlevel, $rank);
	}

	/**
	 * See the list of moderators and administrators.
	 * Add 'all' to include offline alts
	 */
	#[NCA\HandlesCommand('adminlist')]
	#[NCA\Help\Group('ranks')]
	public function adminlistCommand(CmdContext $context, #[Str('all')] ?string $all): void {
		$context->reply(
			B::window('Bot administrators')
				->add(...$this->getLeaderList(isset($all)))
				->asDocument()
		);
	}

	/**
	 * Get one section each for
	 * * Superadmins
	 * * Admins
	 * * Mods
	 *
	 * @param bool $showOfflineAlts Show a complete list of all of each admin's alts,
	 *                              even if they are offline.
	 * @param bool $showSuperAdmins Include Superadmins in the lists.
	 *                              Technically, they are admins, but very
	 *                              often, they don't act as such and only
	 *                              focus on technical administration.
	 *
	 * @return list<ContainerBuilder> The sections, each with a list of the characters
	 *                                and their alts. If one of the admin access
	 *                                levels is empty, then it is omitted.
	 */
	public function getLeaderList(bool $showOfflineAlts, bool $showSuperAdmins=true): array {
		/** @var array<string,list<list<null|InlineContent|ListBuilder>>> */
		$items = [];
		foreach ($this->adminManager->getAdmins() as $who => $adminRank) {
			if ($who === '') {
				continue;
			}
			$isSuperAdmin = $this->accessManager->checkAccess($who, AccessLevel::Superadmin);
			if ($isSuperAdmin && !$showSuperAdmins) {
				continue;
			}
			$nick = $this->nickController->getNickname($who);
			$accessLevel = match (true) {
				$isSuperAdmin => AccessLevel::Superadmin,
				$adminRank === 4 => AccessLevel::Admin,
				$adminRank === 3 => AccessLevel::Mod,
				default => null,
			};
			if (!isset($accessLevel)) {
				continue;
			}
			$items[$accessLevel->value] ??= [];
			$items[$accessLevel->value] []= [
				B::format(
					'{name} ({status})',
					name: isset($nick) ? "{$nick} ({$who})" : $who,
					status: $this->getOnlineStatus($who, true),
				),
				$this->getAltAdminInfo($who, $showOfflineAlts),
			];
		}

		$sections = [];
		foreach ([AccessLevel::Superadmin, AccessLevel::Admin, AccessLevel::Mod] as $accessLevel) {
			if (!isset($items[$accessLevel->value])) {
				continue;
			}
			$list = B::ul();
			foreach ($items[$accessLevel->value] as $item) {
				$list->addItem(...$item);
			}
			$sections []= B::section(ucfirst($accessLevel->displayName()) . 's')->add($list);
		}
		return $sections;
	}

	/** Add administrators and moderators to the buddy list */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function checkAdminsEvent(ConnectEvent $eventObj): void {
		$this->db->table(Admin::getTable())->asObj(Admin::class)
			->each(function (Admin $row): void {
				$this->buddylistManager->addName($row->name, 'admin');
			});
	}

	/** Check if the given character is the main of the player */
	public function checkAltsInheritAdmin(string $who): bool {
		$ai = $this->altsController->getAltInfo($who);
		return $ai->main === $who;
	}

	/** Check if `$actor`'s access level is higher than `$actee`'s */
	public function checkAccessLevel(string $actor, string $actee): bool {
		$actorAccessLevel = $this->accessManager->getAccessLevelForCharacter($actor);
		$acteeAccessLevel = $this->accessManager->getSingleAccessLevel($actee);
		return $acteeAccessLevel->lowerThan($actorAccessLevel);
	}

	/** Move admin rank to new main */
	#[NCA\HandlesEvent]
	public function moveAdminrank(AltNewMainEvent $event): void {
		$oldRank = $this->adminManager->getAdminLevel($event->alt);
		if (!isset($oldRank)) {
			return;
		}
		$this->adminManager->removeFromLists($event->alt, $event->main);
		$this->adminManager->addToLists($event->main, $oldRank, $event->alt);
		$this->logger->notice("Moved {alt}'s admin rank to {main}.", [
			'alt' => $event->alt,
			'main' => $event->main,
		]);
	}

	/**
	 * Remove the admin rank for `$who`
	 *
	 * @param string       $who      Whose admin level to chance
	 * @param string       $sender   Who is changing `$who`se admin level
	 * @param CommandReply $sendto   Where to send the result of the operation to
	 * @param int          $intlevel The admin level that `$who` is expected to have:
	 *                               * `3`: admin
	 *                               * `4`: mod
	 * @param string       $rank     The name of the rank of `$intlevel`:
	 *                               * `'mod'`
	 *                               * `'admin'`
	 *
	 * @return bool Success or not
	 */
	private function remove(string $who, string $sender, CommandReply $sendto, int $intlevel, string $rank): bool {
		if (!$this->adminManager->checkExisting($who, $intlevel)) {
			$sendto->reply(B::error(B::format('<strong>{who}</strong> is not {rank}.', who: $who, rank: $rank)));
			return false;
		}

		if (!$this->checkAccessLevel($sender, $who)) {
			$sendto->reply($this->accessLevelTooLow($who));
			return false;
		}

		$this->adminManager->removeFromLists($who, $sender);

		if (!$this->checkAltsInheritAdmin($who)) {
			$sendto->reply(B::format(
				"<red>WARNING</red>: {who} is not a main. This command did NOT affect {who}'s access level.",
				who: $who,
			));
		}

		$sendto->reply(B::success(B::format('<strong>{who}</strong> has been removed as {rank}.', who: $who, rank: $rank)));
		$this->chatBot->sendTell(
			B::format('You have been removed as {rank} by <strong>{sender}</strong>.', rank: $rank, sender: $sender),
			$who
		);
		return true;
	}

	/**
	 * Promote or demote someone to mod/admin
	 *
	 * @param string       $who      Whose admin level to change
	 * @param string       $sender   Who is chancing `$who`se admin level
	 * @param CommandReply $sendto   Where to send the result of the operation to
	 * @param int          $intlevel The new admin level to set
	 *                               * `3`: admin
	 *                               * `4`: mod
	 * @param string       $rank     The name of the rank of `$intlevel`:
	 *                               * `'mod'`
	 *                               * `'admin'`
	 *
	 * @return bool Success or not
	 */
	private function add(string $who, string $sender, CommandReply $sendto, int $intlevel, string $rank): bool {
		if ($this->chatBot->getUid($who) === null) {
			$sendto->reply(B::error(B::format('Character <kbd>{who}</kbd> does not exist.', who: $who)));
			return false;
		}

		if ($this->adminManager->checkExisting($who, $intlevel)) {
			$sendto->reply(B::error(B::format('<strong>{who}</strong> is already {rank}.', who: $who, rank: $rank)));
			return false;
		}

		if (!$this->checkAccessLevel($sender, $who)) {
			$sendto->reply($this->accessLevelTooLow($who));
			return false;
		}

		if (!$this->checkAltsInheritAdmin($who)) {
			$sendto->reply(B::error(B::format(
				"{who} is not a main. This command did NOT affect {who}'s access level ".
				'and no action was performed.',
				who: $who,
			)));
			return false;
		}

		$action = $this->adminManager->addToLists($who, $intlevel, $sender);

		$sendto->reply(B::success(B::format(
			'<strong>{who}</strong> has been {action} to {rank}.',
			who: $who,
			action: $action->value,
			rank: $rank,
		)));
		$this->chatBot->sendTell(
			B::format(
				'You have been {action} to {rank} by <strong>{sender}</strong>.',
				action: $action->value,
				rank: $rank,
				sender: $sender,
			),
			$who
		);
		return true;
	}

	/** The reply if $who has at least the access level of the one changing it */
	private function accessLevelTooLow(string $who): InlineContent {
		return B::error(B::format(
			'You must have a higher access level than <strong>{who}</strong> in order to change his access level.',
			who: $who,
		));
	}

	/**
	 * Get the online status, like "Online" or "Offline, last seen … on …"
	 *
	 * @param string $who          name of the character
	 * @param bool   $showLastSeen If `$who` is offline, add when they were last seen
	 */
	private function getOnlineStatus(string $who, bool $showLastSeen=false): InlineContent {
		if ($this->buddylistManager->isOnline($who) === true && $this->chatBot->inChatlist($who)) {
			return B::on('Online and in chat');
		} elseif ($this->buddylistManager->isOnline($who)) {
			return B::on('Online');
		}
		if (!$showLastSeen) {
			return B::off('Offline');
		}
		$main = $this->altsController->getMainOf($who);

		$lastSeen = $this->db->table(LastOnline::getTable())
			->whereIn('name', $this->altsController->getAltsOf($main))
			->orderByDesc('dt')
			->firstObj(LastOnline::class);
		if (!isset($lastSeen)) {
			return B::off('Offline');
		}
		return B::format(
			'<off>Offline</off>, last seen {date} on {char}',
			date: B::date($lastSeen->dt),
			char: $lastSeen->name,
		);
	}

	/**
	 * Get the alts of an admin for the admin list
	 *
	 * @param string $who             Name of the admin character
	 * @param bool   $showOfflineAlts Include the offline alts as well
	 *
	 * @return null|ListBuilder The list of alts, or `null` if there are none to show
	 */
	private function getAltAdminInfo(string $who, bool $showOfflineAlts): ?ListBuilder {
		$altInfo = $this->altsController->getAltInfo($who);
		if ($altInfo->main !== $who) {
			return null;
		}
		$alts = null;
		foreach ($altInfo->getAllValidatedAlts() as $alt) {
			if ($showOfflineAlts || $this->buddylistManager->isOnline($alt) === true) {
				$alts ??= B::ul();
				$alts->addItem(B::format('{alt} ({status})', alt: $alt, status: $this->getOnlineStatus($alt)));
			}
		}
		return $alts;
	}
}
