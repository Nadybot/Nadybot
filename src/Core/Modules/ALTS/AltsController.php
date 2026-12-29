<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\ALTS;

use function Amp\async;

use AO\Markup\{Build as B, InlineContent};
use AO\Utils;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	AuditAction,
	BuddylistManager,
	CmdContext,
	Config\BotConfig,
	DB,
	DBSchema\Alt,
	DBSchema\Audit,
	EventManager,
	Events\ConnectEvent,
	Events\LogonEvent,
	Exceptions\SQLException,
	Markup,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	ParamClass\PCharacter,
	QueryBuilder,
	Registry,
	Types\AccessLevel,
	Types\CommandReply,
};
use Nadybot\Core\Attributes\ExposeToAI;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\HasTests,
	NCA\Instance,
	NCA\DefineCommand(
		command: 'alts',
		accessLevel: AccessLevel::Member,
		description: 'Alt character handling',
	),
	NCA\DefineCommand(
		command: 'altsadmin',
		accessLevel: AccessLevel::Mod,
		description: "Manage someone else's alts",
	),
	NCA\DefineCommand(
		command: 'altvalidate',
		accessLevel: AccessLevel::All,
		description: 'Validate alts for admin privileges',
	),
	NCA\DefineCommand(
		command: 'altdecline',
		accessLevel: AccessLevel::All,
		description: 'Declines being the alt of someone else',
	),

	NCA\HasMigrations
]
class AltsController extends ModuleInstance {
	/** @var string */
	public const string ALT_VALIDATE = 'altvalidate';

	/** @var string */
	public const string MAIN_VALIDATE = 'mainvalidate';

	/** Adding alt requires confirmation from alt */
	#[NCA\Setting\Boolean]
	public bool $altsRequireConfirmation = true;

	/** Show the org in the alt list */
	#[NCA\Setting\Boolean]
	public bool $altsShowOrg = true;

	/** How to show profession in alts list */
	#[NCA\Setting\Options(options: [
		'off' => 0,
		'icon' => 1,
		'short' => 2,
		'full' => 3,
		'icon+short' => 4,
		'icon+full' => 5,
	])]
	public int $altsProfessionDisplay = 1;

	/** By what to sort the alts list */
	#[NCA\Setting\Options(options: ['level', 'name'])]
	public string $altsSort = 'level';

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	/**
	 * A cached list of all characters and their main in the format
	 * `[<alt> => <main>]`
	 *
	 * @var array<string,string>
	 */
	private array $alts = [];

	#[NCA\Setup]
	public function setup(): void {
		$this->cacheAlts();
	}

	/**
	 * Get the name of the main character of a given character.
	 * If the given character already is the main character, return that name
	 *
	 * @param string $char Any character name
	 */
	#[ExposeToAI(name: 'get_main')]
	public function getMainOf(string $char): string {
		return $this->alts[$char] ?? $char;
	}

	/**
	 * Get the names of the registered alts of a given character
	 *
	 * @param string $char Any character name
	 *
	 * @return list<string>
	 */
	#[ExposeToAI(name: 'get_alts')]
	public function getAltsOf(string $char): array {
		$alts = [$char];
		foreach ($this->alts as $alt => $main) {
			if ($main === $char && $main !== $alt) {
				$alts []= $alt;
			}
		}
		return $alts;
	}

	/** Add non-validated alts/mains to friendlist */
	#[NCA\HandlesEvent]
	public function addNonValidatedAsBuddies(ConnectEvent $event): void {
		$myName = $this->config->main->character;
		$this->db->table(Alt::getTable())->where('validated_by_alt', false)->where('added_via', $myName)
			->asObj(Alt::class)->each(function (Alt $alt): void {
				$this->buddylistManager->addName($alt->alt, static::ALT_VALIDATE);
			});
		$this->db->table(Alt::getTable())->where('validated_by_main', false)->where('added_via', $myName)
			->select('main')->distinct()
			->pluckStrings('main')
			->each(function (string $main): void {
				$this->buddylistManager->addName($main, static::MAIN_VALIDATE);
			});
	}

	/** Add one or more alts to someone else's main */
	#[NCA\HandlesCommand('altsadmin')]
	#[NCA\Help\Group('altsadmin')]
	#[NCA\Help\Prologue(
		'This command allows anyone with the required accesslevel to add '.
		'and remove alts of org and bot members. This will only work with access '.
		"levels equal or lower than the one executing the command.\n".
		"Alts added to other players this way don't need to be confirmed."
	)]
	public function addAltadminCommand(
		CmdContext $context,
		PCharacter $main,
		#[Str('add')] string $action,
		PCharacter ...$names
	): void {
		$result = $this->addAltsToMain($context->char->name, $main(), ...$names);
		$context->reply(B::join($result, separator: B::br()));
	}

	/** Add one or more alts to your main */
	#[NCA\HandlesCommand('alts')]
	#[NCA\Help\Group('alts')]
	#[NCA\Help\Epilogue(
		'<section title="Validation after alts add">'.
		'If <cmd label="alts require confirmation">settings change alts_require_confirmation</cmd> '.
		"is on (default is on), then the main character who ran <syntax>alts add</syntax> is unvalidated.\n\n".
		"In order to confirm an unvalidated main and share access level with them, you need to run\n".
		'<indent><syntax>altvalidate <param>name of the main</param></syntax> on your alt.</indent>'.
		"But don't worry, once you logon with the alt, you should automatically receive\n".
		'a request from the bot to confirm or decline your main.'.
		'</section>'
	)]
	public function addAltCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter ...$names
	): void {
		$result = $this->addAltsToMain($context->char->name, $context->char->name, ...$names);
		$context->reply(B::join($result, separator: B::br()));
	}

	/** Add yourself as an alt of another main character */
	#[NCA\HandlesCommand('alts')]
	#[NCA\Help\Group('alts')]
	#[NCA\Help\Epilogue(
		'<section title="Validation after alts main">'.
		"Alts added to someone's altlist via <syntax>alts main</syntax> are unvalidated.\n\n".
		'Unvalidated alts do not <cmd label="inherit">settings change alts_inherit_admin</cmd> '.
		"the main character's access level.\n\n".
		"In order to confirm an unvalidated alt and share access level with them, you need to run\n".
		'<indent><syntax>altvalidate <param>name of the alt</param></syntax> on your main.</indent>'.
		'You should automatically receive a request for this after login.'.
		'</section>'
	)]
	public function addMainCommand(
		CmdContext $context,
		#[Str('main')] string $action,
		PCharacter $main
	): void {
		$newMain = $main();

		if ($newMain === $context->char->name) {
			$context->reply(B::error('You cannot add yourself as your own alt.'));
			return;
		}

		$senderAltInfo = $this->getAltInfo($context->char->name, true);

		if ($senderAltInfo->main === $newMain) {
			if ($senderAltInfo->isValidated($context->char->name)) {
				$context->reply(B::formatError('<strong>{main}</strong> is already your main.', main: $newMain));
			} else {
				$context->reply(B::formatError('You already requested <strong>{main}</strong> to become your main.', main: $newMain));
			}
			return;
		}

		if (count($senderAltInfo->alts) > 0) {
			$context->reply(B::error(
				'You can only request to be added to a main, if you are not '.
				"someone's alt already and don't have alts yourself - pending or not."
			));
			return;
		}

		$uid = $this->chatBot->getUid($newMain);
		if ($uid === null) {
			$context->reply(self::noSuchCharacter($newMain));
			return;
		}

		$newMainAltInfo = $this->getAltInfo($newMain, true);

		// insert into database
		$this->addAlt($newMainAltInfo->main, $context->char->name, false, true);

		// Try to inform a validated player from that account about new un-validated alts
		$sentTo = null;
		$receivers = [$newMainAltInfo->main, ...$newMainAltInfo->getAllValidatedAlts()];
		foreach ($receivers as $receiver) {
			if ($this->buddylistManager->isOnline($receiver)) {
				$unvalidatedByMain = $newMainAltInfo->getAllMainUnvalidatedAlts(true);
				$this->sendMainValidationRequest($receiver, $context->char->name, ...$unvalidatedByMain);
				$sentTo = $receiver;
				break;
			}
		}
		// If no one was online, we will send the request on next login
		if (!isset($sentTo)) {
			$this->buddylistManager->addName($newMainAltInfo->main, static::MAIN_VALIDATE);
		}

		// update character information for both, main and alt
		async($this->playerManager->byName(...), $newMain)->ignore();
		async($this->playerManager->byName(...), $context->char->name)->ignore();
		// @todo Send a warning if the new main's access level is lower than ours

		if (isset($sentTo)) {
			$confirmOn = B::strong($sentTo);
		} elseif (count($newMainAltInfo->getAllValidatedAlts())) {
			$confirmOn = B::format('<strong>{main}</strong> or one of their validated alts', main: $newMain);
		} else {
			$confirmOn = B::strong($newMain);
		}
		$context->reply(B::formatSuccess(
			"Successfully requested to be added as <strong>{main}'s</strong> alt. ".
			'Make sure to confirm the request on {confirmOn}.',
			main: $newMain,
			confirmOn: $confirmOn,
		));
	}

	/** Remove someone's alt */
	#[NCA\HandlesCommand('altsadmin')]
	#[NCA\Help\Group('altsadmin')]
	public function removeSomeonesAltCommand(
		CmdContext $context,
		PCharacter $main,
		#[Remove] string $action,
		PCharacter $alt
	): void {
		$main = $main();
		$alt = $alt();
		$user = $context->char->name;

		$uid = $this->chatBot->getUid($main);
		if (!isset($uid)) {
			$context->reply(self::noSuchCharacter($main));
			return;
		}
		$altInfo = $this->getAltInfo($main, true);

		$rights = $this->accessManager->compareCharacterAccessLevels($user, $altInfo->main);
		if ($rights < 0) {
			$context->reply(B::error("You cannot manage someone's alts if they have a higher access level than you."));
			return;
		}

		if ($altInfo->main === $alt) {
			$msg = B::formatError("You cannot remove <strong>{alt}</strong>, because it's the main character.", alt: $alt);
		} elseif (!isset($altInfo->alts[$alt])) {
			$msg = B::formatError("<strong>{alt}</strong> is not registered as {main}'s alt.", alt: $alt, main: $main);
		} elseif (!$altInfo->isValidated($main) && $main !== $altInfo->main) {
			$msg = B::formatError('{main} is neither the main character, nor a validated alt.', main: $main);
		} else {
			$this->remAlt($altInfo->main, $alt);
			$msg = B::formatSuccess("{alt} is no longer <strong>{main}'s</strong> alt.", alt: $alt, main: $altInfo->main);
			$this->buddylistManager->remove($alt, static::ALT_VALIDATE);
			$this->removeMainFromBuddyListIfPossible($altInfo->main);
		}
		$context->reply($msg);
	}

	/** Remove one of your alts */
	#[NCA\HandlesCommand('alts')]
	#[NCA\Help\Group('alts')]
	public function removeAltCommand(
		CmdContext $context,
		#[Remove] string $rem,
		PCharacter $name
	): void {
		$name = $name();

		$altInfo = $this->getAltInfo($context->char->name, true);

		// You can only remove alts if you're the main or a validated alt
		// or if you remove yourself
		if ($altInfo->main === $name) {
			$msg = B::formatError('You cannot remove <strong>{name}</strong> as your main.', name: $name);
		} elseif (!isset($altInfo->alts[$name])) {
			$msg = B::formatError('<strong>{name}</strong> is not registered as your alt.', name: $name);
		} elseif (!$altInfo->isValidated($context->char->name) && $name !== $context->char->name) {
			$msg = B::error('You must be on a validated alt to remove an alt that is not yourself.');
		} else {
			$this->remAlt($altInfo->main, $name);
			if ($name !== $context->char->name) {
				$msg = B::formatSuccess('<strong>{name}</strong> has been removed as your alt.', name: $name);
			} else {
				$msg = B::formatSuccess("You are no longer <strong>{main}'s</strong> alt.", main: $altInfo->main);
			}
			$this->buddylistManager->remove($name, static::ALT_VALIDATE);
			$this->removeMainFromBuddyListIfPossible($altInfo->main);
		}
		$context->reply($msg);
	}

	/** Set someone's alt as their new main */
	#[NCA\HandlesCommand('altsadmin')]
	#[NCA\Help\Group('altsadmin')]
	public function setSomeonesMainCommand(
		CmdContext $context,
		PCharacter $newMain,
		#[Str('setmain')] string $action
	): void {
		$context->reply($this->makeAltNewMain($context->char->name, $newMain()));
	}

	/** Set your current character as your main */
	#[NCA\HandlesCommand('alts')]
	#[NCA\Help\Group('alts')]
	public function setMainCommand(
		CmdContext $context,
		#[Str('setmain')] string $action
	): void {
		$context->reply($this->makeAltNewMain($context->char->name, $context->char->name));
	}

	/** List your or &lt;name&gt;'s alts */
	#[NCA\HandlesCommand('alts')]
	#[NCA\Help\Group('alts')]
	public function altsCommand(CmdContext $context, ?PCharacter $name): void {
		$name = isset($name) ? $name() : $context->char->name;

		$altInfo = $this->getAltInfo($name, true);
		if (count($altInfo->alts) === 0) {
			$context->reply(B::format('No alts are registered for <strong>{name}</strong>.', name: $name));
			return;
		}
		$context->reply($altInfo->getAltsWindow());
	}

	/** Validate an alt or main */
	#[NCA\HandlesCommand('altvalidate')]
	#[NCA\Help\Group('alts')]
	#[NCA\Help\Prologue(
		"Alts added to someone's altlist via <syntax>alts main</syntax> are unvalidated, and cannot ".
		'<cmd label="inherit">settings change alts_inherit_admin</cmd> '.
		"admin privileges.\n\n".
		'This command allows the main of an altlist (or another validated character '.
		"at your bot owner's ".
		'<cmd label="discretion">settings change validate_from_validated_alt</cmd>) '.
		"to validate characters on your altlist, enabling them to inherit the main's admin ".
		'privileges.'
	)]
	public function altvalidateCommand(CmdContext $context, PCharacter $name): void {
		$altInfo = $this->getAltInfo($context->char->name, true);
		$toValidate = $name();

		if ($altInfo->isValidated($context->char->name)) {
			$this->validateAsMain($toValidate, $altInfo, $context);
		} else {
			$this->validateAsAlt($toValidate, $context->char->name, $altInfo, $context);
		}
	}

	/** Declines an alt or main requests */
	#[NCA\HandlesCommand('altdecline')]
	#[NCA\Help\Group('alts')]
	public function altDeclineCommand(CmdContext $context, PCharacter $name): void {
		$altInfo = $this->getAltInfo($context->char->name, true);
		$toDecline = $name();

		if ($altInfo->isValidated($context->char->name)) {
			$this->declineAsMain($toDecline, $altInfo, $context);
		} else {
			$this->declineAsAlt($toDecline, $context->char->name, $altInfo, $context);
		}
	}

	/** Reminds non-validates alts/mains to accept or deny */
	#[NCA\HandlesEvent]
	public function checkUnvalidatedAltsEvent(LogonEvent $eventObj): void {
		if (!$this->chatBot->isReady()
			|| $eventObj->wasOnline !== false
		) {
			return;
		}
		$sender = $eventObj->sender;
		$altInfo = $this->getAltInfo($sender, true);
		if (!$altInfo->hasUnvalidatedAlts()) {
			return;
		}
		if (!$altInfo->isValidated($sender)) {
			if ($altInfo->alts[$sender]->added_via !== $this->chatBot->char?->name) {
				return;
			}
			if (!$altInfo->alts[$sender]->validated_by_alt) {
				$this->sendAltValidationRequest($sender, $altInfo);
			}
			return;
		}
		$unvalidatedByMain = $altInfo->getAllMainUnvalidatedAlts(true);
		if (count($unvalidatedByMain)) {
			$this->sendMainValidationRequest($sender, ...$unvalidatedByMain);
		}
	}

	/** Send $sender a request to confirm that they are $altInfo->main's alt */
	public function sendAltValidationRequest(string $sender, AltInfo $altInfo): void {
		$main = $altInfo->main;
		$window = B::window("Decide if you are {$main}'s alt")->add(
			B::section("Are you an alt of {$main}?")->add(
				B::format('We received a request from <strong>{main}</strong> to add you as their alt.', main: $main),
				B::format(
					'Do you agree to this: [{yes}] [{no}]',
					yes: B::cmd("altvalidate {$main}", 'yes'),
					no: B::cmd("altdecline {$main}", 'no'),
				),
			),
		);
		$this->chatBot->sendTell(
			B::format('{main} requested to add you as their alt :: {decide}', main: $main, decide: $window->link('decide')),
			$sender
		);
	}

	/** Send $main a request to confirm that a given list of users are their alts */
	public function sendMainValidationRequest(string $main, string ...$alts): void {
		$requests = B::count(count($alts), 'player');
		$choices = B::ul();
		foreach ($alts as $alt) {
			$choices->addItem(B::format(
				'[{confirm}] [{decline}] {alt}',
				confirm: B::cmd("altvalidate {$alt}", 'confirm'),
				decline: B::cmd("altdecline {$alt}", 'decline'),
				alt: $alt,
			));
		}
		$window = B::window('Decide who is your alt')->add(
			B::section('Alt confirmation')->add("We received a request from {$requests} to be added to your alt list."),
			B::section('Choose what to do')->add($choices),
		);
		$this->chatBot->sendTell(
			B::format(
				'You have <strong>{count}</strong> unanswered {requests} :: {decide}',
				count: count($alts),
				requests: count($alts) === 1 ? 'alt request' : 'alt requests',
				decide: $window->link('decide'),
			),
			$main
		);
	}

	/**
	 * Get detailed information about the mains and alts of a player
	 *
	 * @param string $player         The name of either the main character or one of their alts
	 * @param bool   $includePending Whether to include alts who haven't been validated yet. Defaults to false
	 *
	 * @return AltInfo Information about the main and the alts
	 */
	#[ExposeToAI(name: 'get_alts_info')]
	public function getAltInfo(string $player, bool $includePending=false): AltInfo {
		$player = Utils::normalizeCharacter($player);

		$ai = new AltInfo(main: $player);
		Registry::injectDependencies($ai);
		$query = $this->db->table(Alt::getTable())
			->where(static function (QueryBuilder $query) use ($includePending, $player): void {
				$query->where('main', $player)
					->orWhere('main', static function (QueryBuilder $subQuery) use ($player, $includePending): void {
						$subQuery->from('alts')->where('alt', $player)->select('main');
						if (!$includePending) {
							$subQuery->where('validated_by_main', true)
								->where('validated_by_alt', true);
						}
					});
			});
		if (!$includePending) {
			$query->where('validated_by_main', true)->where('validated_by_alt', true);
		}
		$query->asObj(Alt::class)
			->filter(static fn (Alt $alt): bool => $alt->alt !== $alt->main)
			->each(function (Alt $row) use ($ai): void {
				$ai->main = $row->main;
				$ai->alts[$row->alt] = new AltValidationStatus(
					validated_by_alt: $row->validated_by_alt??false,
					validated_by_main: $row->validated_by_main??false,
					added_via: $row->added_via ?? $this->db->getMyname(),
				);
			});

		return $ai;
	}

	/** This method adds given $alt as $main's alt character. */
	public function addAlt(string $main, string $alt, bool $validatedByMain, bool $validatedByAlt, bool $sendEvent=true): int {
		$main = Utils::normalizeCharacter($main);
		$alt = Utils::normalizeCharacter($alt);

		$added = $this->db->insert(new Alt(
			alt: $alt,
			main: $main,
			validated_by_main: $validatedByMain,
			validated_by_alt: $validatedByAlt,
			added_via: $this->db->getMyname(),
		));
		if ($added && $sendEvent) {
			$event = new AltAddEvent(
				main: $main,
				alt: $alt,
				validated: $validatedByAlt && $validatedByMain,
			);
			$this->eventManager->dispatch($event);
		}
		if ($validatedByAlt && $validatedByMain) {
			$this->alts[$alt] = $main;
			$audit = new Audit(
				actor: $main,
				actee: $alt,
				action: AuditAction::AddAlt,
			);
			$this->accessManager->addAudit($audit);
		}
		return $added ? 1 : 0;
	}

	/** This method removes given a $alt from being $main's alt character. */
	public function remAlt(string $main, string $alt): int {
		$old = $this->db->table(Alt::getTable())
			->where('alt', $alt)
			->where('main', $main)
			->firstObj(Alt::class);
		$deleted = $this->db->table(Alt::getTable())
			->where('alt', $alt)
			->where('main', $main)
			->delete();
		if ($deleted > 0) {
			$event = new AltDelEvent(
				main: $main,
				alt: $alt,
				validated: isset($old) ? ($old->validated_by_alt === true && $old->validated_by_main === true) : false,
			);
			$this->eventManager->dispatch($event);

			if (isset($old) && $old->validated_by_alt === true && $old->validated_by_main === true) {
				unset($this->alts[$alt]);
				$audit = new Audit(
					actor: $main,
					actee: $alt,
					action: AuditAction::DelAlt,
				);
				$this->accessManager->addAudit($audit);
			}
		}
		return $deleted;
	}

	#[
		NCA\NewsTile(
			name: 'alts-info',
			description: 'Displays basic information about your alts',
			example: '<section title="Account">'.
				"Your main is <strong>Nady</strong>\n".
				'You have <u>15 alts</u>.'.
				'</section>'
		)
	]
	public function altsTile(string $sender): string {
		$altInfo = $this->getAltInfo($sender, true);
		$altsCmdText = 'no alts';
		if (count($altInfo->getAllAlts()) === 2) {
			$altsCmdText = '1 alt';
		} elseif (count($altInfo->getAllAlts()) > 2) {
			$altsCmdText = (count($altInfo->getAllAlts())-1) . ' alts';
		}
		if ($altInfo->hasUnvalidatedAlts()) {
			$numUnvalidated = 0;
			foreach ($altInfo->getAllAlts() as $alt) {
				if (!$altInfo->isValidated($alt)) {
					$numUnvalidated++;
				}
			}
			if ($numUnvalidated > 1) {
				$altsCmdText .= ", {$numUnvalidated} need validation";
			} else {
				$altsCmdText .= ", {$numUnvalidated} needs validation";
			}
		}
		$altsCommand = $altsCmdText;
		if (count($altInfo->getAllAlts()) > 1) {
			$altsCommand = B::cmd('alts', $altsCmdText);
		}
		$tile = B::section('Account')->add(B::format(
			'Your main is <strong>{main}</strong><br/>You have {alts}.',
			main: $altInfo->main,
			alts: $altsCommand,
		));
		return $this->markup->bbml($tile)[0];
	}

	#[
		NCA\NewsTile(
			name: 'alts-unvalidated',
			description: 'Show a notice if char has any unvalidated alts',
			example: '<section>'.
				'<h2>Unvalidated Alts [<u>see more</u>]</h2>'.
				'<ul>'.
				'<li>Char1</li>'.
				'<li>Char2</li>'.
				'</ul>'.
				'</section>'
		)
	]
	public function unvalidatedAltsTile(string $sender): ?string {
		$altInfo = $this->getAltInfo($sender, true);
		if (!$altInfo->hasUnvalidatedAlts()) {
			return null;
		}
		$alts = B::ul();
		foreach ($altInfo->getAllAlts() as $alt) {
			if (!$altInfo->isValidated($alt)) {
				$alts->addItem($alt);
			}
		}
		$tile = B::document(
			B::h2(B::format('Unvalidated Alts [{link}]', link: B::cmd('alts', 'see more'))),
			B::indent($alts),
		);
		return $this->markup->bbml($tile)[0];
	}

	protected function validateAsMain(string $toValidate, AltInfo $altInfo, CommandReply $sendto): void {
		if (!isset($altInfo->alts[$toValidate])
			|| !$altInfo->alts[$toValidate]->validated_by_alt) {
			$sendto->reply(B::formatError("You don't have a pending alt validation request from <strong>{name}</strong>.", name: $toValidate));
			return;
		}
		if ($altInfo->isValidated($toValidate)) {
			$sendto->reply(B::formatError('<strong>{name}</strong> is already a validated alt of you.', name: $toValidate));
			return;
		}

		$this->db->table(Alt::getTable())
			->where('alt', $toValidate)
			->where('main', $altInfo->main)
			->update(['validated_by_main' => true]);

		$this->alts[$toValidate] = $altInfo->main;
		$this->fireAltValidatedEvent($altInfo->main, $toValidate);

		$sendto->reply(B::formatSuccess('<strong>{name}</strong> has been validated as your alt.', name: $toValidate));
		$this->removeMainFromBuddyListIfPossible($altInfo->main);
	}

	protected function validateAsAlt(string $toValidate, string $sender, AltInfo $altInfo, CommandReply $sendto): void {
		if (!$altInfo->isValidated($toValidate)) {
			$sendto->reply(B::formatError("<strong>{name}</strong> didn't request to add you as their alt.", name: $toValidate));
			return;
		}
		if (!isset($altInfo->alts[$sender]) || !$altInfo->alts[$sender]->validated_by_main) {
			$sendto->reply(B::formatError("<strong>{name}</strong> didn't request to add you as their alt.", name: $toValidate));
			return;
		}

		$this->db->table(Alt::getTable())
			->where('alt', $sender)
			->where('main', $altInfo->main)
			->update(['validated_by_alt' => true]);

		$this->alts[$sender] = $altInfo->main;
		$this->fireAltValidatedEvent($altInfo->main, $sender);

		$audit = new Audit(
			actor: $altInfo->main,
			actee: $sender,
			action: AuditAction::AddAlt,
		);
		$this->accessManager->addAudit($audit);

		$sendto->reply(B::formatSuccess('<strong>{name}</strong> has been validated as your main.', name: $toValidate));
		$this->buddylistManager->remove($sender, static::ALT_VALIDATE);
	}

	protected function fireAltValidatedEvent(string $main, string $alt): void {
		$event = new AltValidateEvent(
			main: $main,
			alt: $alt,
			validated: true,
		);
		$this->eventManager->dispatch($event);
	}

	protected function declineAsMain(string $toDecline, AltInfo $altInfo, CommandReply $sendto): void {
		if (!isset($altInfo->alts[$toDecline])
			|| !$altInfo->alts[$toDecline]->validated_by_alt) {
			$sendto->reply(B::formatError("You don't have a pending alt validation request from <strong>{name}</strong>.", name: $toDecline));
			return;
		}
		if ($altInfo->isValidated($toDecline)) {
			$sendto->reply(B::formatError('<strong>{name}</strong> is already a validated alt of yours.', name: $toDecline));
		}

		$this->db->table(Alt::getTable())
			->where('alt', $toDecline)
			->where('main', $altInfo->main)
			->delete();

		$this->fireAltDeclinedEvent($altInfo->main, $toDecline);

		$sendto->reply(B::formatSuccess("You declined <strong>{name}'s</strong> request to become your alt.", name: $toDecline));
		$this->removeMainFromBuddyListIfPossible($altInfo->main);
	}

	protected function declineAsAlt(string $toDecline, string $sender, AltInfo $altInfo, CommandReply $sendto): void {
		if (!$altInfo->isValidated($toDecline)) {
			$sendto->reply(B::formatError("<strong>{name}</strong> didn't request to add you as their alt.", name: $toDecline));
			return;
		}
		if (!isset($altInfo->alts[$sender]) || !$altInfo->alts[$sender]->validated_by_main) {
			$sendto->reply(B::formatError("<strong>{name}</strong> didn't request to add you as their alt.", name: $toDecline));
			return;
		}

		$this->db->table(Alt::getTable())
			->where('alt', $sender)
			->where('main', $altInfo->main)
			->delete();

		$this->fireAltDeclinedEvent($altInfo->main, $sender);

		$sendto->reply(B::formatSuccess("You declined <strong>{name}'s</strong> request to be added as their alt.", name: $toDecline));
		$this->buddylistManager->remove($sender, static::ALT_VALIDATE);
	}

	protected function fireAltDeclinedEvent(string $main, string $alt): void {
		$event = new AltDeclineEvent(
			main: $main,
			alt: $alt,
			validated: true,
		);
		$this->eventManager->dispatch($event);
	}

	protected function removeMainFromBuddyListIfPossible(string $main): void {
		$hasUnvalidatedAlts = $this->db->table(Alt::getTable())
			->where('main', $main)->where('validated_by_main', false)->exists();
		if ($hasUnvalidatedAlts) {
			return;
		}
		$this->buddylistManager->remove($main, static::MAIN_VALIDATE);
	}

	/**
	 * Add $alts to the alt list of $main
	 * Security-wise, $user is the user triggering the command
	 *
	 * @return list<InlineContent> the result messages to print
	 */
	private function addAltsToMain(string $user, string $main, PCharacter ...$alts): array {
		/** @var list<InlineContent> */
		$result = [];

		$uid = $this->chatBot->getUid($main);
		if (!isset($uid)) {
			$result []= self::noSuchCharacter($main);
			return $result;
		}
		$modifierAltInfo = $this->getAltInfo($user, true);
		$mainAltInfo = $this->getAltInfo($main, true);
		$selfModify = $modifierAltInfo->main === $mainAltInfo->main;
		if (!$mainAltInfo->isValidated($main)) {
			if ($selfModify) {
				$result []= B::error('You can only add alts on a main or validated alt.');
				return $result;
			}
			$result []= B::error('You can only add alts to a main or validated alt.');
			return $result;
		}
		$rights = $this->accessManager->compareCharacterAccessLevels($user, $main);
		if (!$selfModify && $rights < 0) {
			$result []= B::error("You cannot manage someone's alts if they have a higher access level than you.");
			return $result;
		}
		$validated = !$selfModify || $this->altsRequireConfirmation === false;

		$success = 0;

		// Pop a name from the array until none are left
		foreach ($alts as $name) {
			$name = $name();
			if ($name === $main) {
				if ($selfModify) {
					$result []= B::error('You cannot add yourself as your own alt.');
				} else {
					$result []= B::formatError('You cannot add {name} as their own alt.', name: $name);
				}
				continue;
			}

			$uid = $this->chatBot->getUid($name);
			if ($uid === null) {
				$result []= self::noSuchCharacter($name);
				continue;
			}
			$rights = $this->accessManager->compareCharacterAccessLevels($user, $name);
			if (!$selfModify && $rights < 0) {
				$result []= B::formatError('{name} has a higher access level than you.', name: $name);
				continue;
			}

			$altInfo = $this->getAltInfo($name, true);
			if ($altInfo->main === $mainAltInfo->main) {
				if ($altInfo->isValidated($name)) {
					if ($selfModify) {
						$result []= B::formatError('<strong>{name}</strong> is already registered to you.', name: $name);
					} else {
						$result []= B::formatError('<strong>{name}</strong> is already registered to {main}.', name: $name, main: $main);
					}
				} elseif ($altInfo->alts[$name]->validated_by_main) {
					if ($selfModify) {
						$result []= B::formatError('You already requested adding <strong>{name}</strong> as your alt.', name: $name);
					} else {
						$result []= B::formatError('{main} already requested adding <strong>{name}</strong> as their alt.', name: $name, main: $main);
					}
				} else {
					if ($selfModify) {
						$result []= B::formatError('<strong>{name}</strong> already requested to be added as your alt.', name: $name);
					} else {
						$result []= B::formatError("<strong>{name}</strong> already requested to be added as {main}'s alt.", name: $name, main: $main);
					}
				}
				continue;
			}

			if (count($altInfo->alts) > 0) {
				// already registered to someone else
				if ($altInfo->main === $name) {
					$result []= B::formatError('Cannot add alt, because <strong>{name}</strong> is already registered as a main with alts.', name: $name);
				} else {
					if ($altInfo->isValidated($name)) {
						$result []= B::formatError('Cannot add alt, because <strong>{name}</strong> is already registered as an alt of <strong>{main}</strong>.', name: $name, main: $altInfo->main);
					} elseif ($altInfo->alts[$name]->validated_by_main) {
						$result []= B::formatError('Cannot add alt, because <strong>{name}</strong> has a pending alt add request from <strong>{main}</strong>.', name: $name, main: $altInfo->main);
					} else {
						$result []= B::formatError('Cannot add alt, because <strong>{name}</strong> already requested to be an alt of <strong>{main}</strong>.', name: $name, main: $altInfo->main);
					}
				}
				continue;
			}

			// insert into database
			$this->addAlt($mainAltInfo->main, $name, true, $validated);
			$success++;
			if (!$validated) {
				if ($this->buddylistManager->isOnline($name)) {
					$this->sendAltValidationRequest($name, $mainAltInfo);
				} else {
					$this->buddylistManager->addName($name, static::ALT_VALIDATE);
				}
			}

			// update character information
			async($this->playerManager->byName(...), $name)->ignore();
		}

		if ($success === 0) {
			return $result;
		}
		$s = ($success === 1) ? 's' : '';
		$numAlts = ($success === 1) ? 'Alt' : "{$success} alts";
		if ($validated) {
			$result []= B::success("{$numAlts} added successfully.");
		} else {
			$result []= B::formatSuccess(
				'{alts} added successfully, but <strong>require{s} confirmation</strong>. '.
				'Make sure to confirm you as their main.',
				alts: $numAlts,
				s: $s,
			);
		}
		// @todo Send a warning if the alt's access level is higher than ours
		return $result;
	}

	/**
	 * Set $newMain to be the new main out of $newMain's alts
	 * Security-wise, $user is the user triggering the command
	 *
	 * @return InlineContent the result message to print
	 */
	private function makeAltNewMain(string $user, string $newMain): InlineContent {
		$userAltInfo = $this->getAltInfo($user);
		$altInfo = $this->getAltInfo($newMain);
		$selfModify = $userAltInfo->main === $altInfo->main;

		if ($altInfo->main === $newMain) {
			if ($selfModify) {
				return B::formatError('<strong>{main}</strong> is already registered as your main.', main: $newMain);
			}
			return B::formatError('<strong>{main}</strong> is already registered as their main character.', main: $newMain);
		}

		if (!$selfModify) {
			$rightsMain = $this->accessManager->compareCharacterAccessLevels($user, $altInfo->main);
			$rightsNewMain = $this->accessManager->compareCharacterAccessLevels($user, $newMain);
			if ($rightsMain < 0 || $rightsNewMain < 0) {
				return B::error("You cannot change someone's main if they have a higher access level than you.");
			}
		}

		if (!$altInfo->isValidated($newMain)) {
			if ($selfModify) {
				return B::error('You must run this command from a validated character.');
			}
			return B::error('You cannot make an unvalidated alt the new main.');
		}

		$this->db->awaitBeginTransaction();
		try {
			// remove all the old alt information
			$this->db->table(Alt::getTable())->where('main', $altInfo->main)->delete();
			unset($this->alts[$newMain]);

			// add current main to new main as an alt
			$this->addAlt($newMain, $altInfo->main, true, true, false);

			// add current alts to new main
			foreach ($altInfo->alts as $alt => $validated) {
				if ($alt !== $newMain) {
					$this->addAlt($newMain, $alt, $validated->validated_by_main, $validated->validated_by_alt, false);
				}
			}
			$this->db->commit();
		} catch (SQLException $e) {
			$this->db->rollback();
			return B::error('There was a database error changing the main character. No changes were made.');
		}

		$audit = new Audit(
			actor: $newMain,
			action: AuditAction::SetMain,
		);
		$this->accessManager->addAudit($audit);

		// @todo Send a warning if the new main's access level is not the highest
		$event = new AltNewMainEvent(
			main: $newMain,
			alt: $altInfo->main,
			validated: true,
		);
		$this->eventManager->dispatch($event);

		if ($selfModify) {
			return B::formatSuccess('Your main is now <strong>{main}</strong>.', main: $newMain);
		}
		return B::formatSuccess('<strong>{main}</strong> is now the new main character.', main: $newMain);
	}

	/** The error that the character $name does not exist */
	private static function noSuchCharacter(string $name): InlineContent {
		return B::formatError('Character <strong>{name}</strong> does not exist.', name: $name);
	}

	private function cacheAlts(): void {
		$this->alts = [];
		$this->db->table(Alt::getTable())
			->where('validated_by_main', true)
			->where('validated_by_alt', true)
			->asObj(Alt::class)
			->filter(static fn (Alt $alt): bool => $alt->alt !== $alt->main)
			->each(function (Alt $alt): void {
				$this->alts[$alt->alt] = $alt->main;
			});
	}
}
