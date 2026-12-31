<?php declare(strict_types=1);

namespace Nadybot\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Utils;
use Nadybot\Core\{
	Attributes as NCA,
	BuddylistManager,
	CmdContext,
	Config\BotConfig,
	DBSchema\Player,
	EventManager,
	Exceptions\UserException,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\PlayerManager,
	MyOrg,
	Nadybot,
	ParamClass\PCharacter,
	Types\AccessLevel,
	Types\Profession,
	Util,
};
use Nadybot\Core\Attributes\Parameter\{Regexp,Remove,Str,WordStr};
use Nadybot\Modules\RAID_MODULE\RaidController;
use Throwable;

#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'assist',
		accessLevel: AccessLevel::Guest,
		description: 'Shows the assist macro',
		alias: 'callers'
	),
	NCA\DefineCommand(
		command: ChatAssistController::CMD_SET_ADD_CLEAR,
		accessLevel: AccessLevel::RaidLeader,
		description: 'Set, add or clear assists',
	),
]
class ChatAssistController extends ModuleInstance {
	public const string CMD_SET_ADD_CLEAR = 'assist set/add/clear';

	/** Max stored undo steps */
	#[NCA\Setting\Number]
	public int $callersUndoSteps = 5;

	/** List of classes never to pick as random callers */
	#[NCA\Setting\Text(options: [
		'doc',
		'crat',
		'enforcer',
		'doc:crat',
		'doc:crat:enforcer',
	])]
	public string $neverAutoCallers = 'doc:crat:enforcer';

	/**
	 * Names of all callers
	 *
	 * @var array<string,CallerList>
	 */
	protected array $callers = [];

	/**
	 * Backups of last callers
	 *
	 * @var CallerBackup[]
	 */
	protected array $lastCallers = [];

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private ChatLeaderController $chatLeaderController;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private RaidController $raidController;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\SettingChangeHandler('never_auto_callers')]
	public function validateNeverAutoCallers(string $setting, string $old, string $new): void {
		$profs = explode(':', $new);
		foreach ($profs as $prof) {
			try {
				Profession::fromName($prof);
			} catch (Throwable $e) {
				throw new UserException(B::format('<kbd>{prof}</kbd> is not a recognized profession.', prof: $prof), 0, $e);
			}
		}
	}

	/** Save the last callers configuration */
	public function backupCallers(string $sender, string $command): CallerBackup {
		$lastCallers = [];
		foreach ($this->callers as $name => $callerList) {
			$lastCallers[$name]= clone $callerList;
		}
		$commands = explode(' ', $command, 2);
		if (strtolower($commands[0]) === 'assist') {
			$commands[0] = 'callers';
		}
		return new CallerBackup(
			changer: $sender,
			command: implode(' ', $commands),
			callers: $lastCallers
		);
	}

	/** Return the total amount of callers */
	public function countCallers(): int {
		$count = array_sum(
			array_map(
				static function (CallerList $list): int {
					return $list->count();
				},
				$this->callers
			)
		);
		return $count;
	}

	/** Remove empty caller lists */
	public function cleanupEmptyLists(): void {
		// Remove all empty caller lists
		$this->callers = array_filter(
			$this->callers,
			static function (CallerList $list): bool {
				return $list->count() > 0;
			}
		);
	}

	/**
	 * One section per list of callers
	 *
	 * @return list<Content>
	 */
	public function getAssistMessage(): array {
		$sections = [];
		foreach ($this->callers as $name => $callerList) {
			$title = B::text(
				strlen($name) ? $callerList->name : 'Callers',
				' [',
				B::cmd("callers clear {$callerList->name}", 'Clear'),
				']',
			);
			$list = B::ol();
			foreach ($callerList->callers as $caller) {
				$list->addItem(
					B::strong($caller->name),
					' [',
					B::client("/macro {$caller->name} /assist {$caller->name}", 'Macro'),
					'] [',
					B::client("/assist {$caller->name}", 'Assist'),
					'] [',
					B::cmd("callers rem {$name}.{$caller->name}", 'Remove'),
					']',
				);
			}
			$assists = '/assist ' . implode(' \\n /assist ', $callerList->getNames());
			$macroName = strlen($name) ? $callerList->name : $this->config->main->character;
			$sections []= B::section(
				$title,
				$list,
				B::p(
					'Macro: ',
					B::strong("/macro {$macroName} {$assists}"),
					B::br(),
					'Once: ',
					B::client($assists, 'Assist'),
				),
			);
		}
		return $sections;
	}

	/** The popup link to the current callers, with $label as link text */
	public function getAssistLink(string $label): InlineContent {
		return B::window('Current callers')->add(...$this->getAssistMessage())->link($label);
	}

	/** Show the current caller(s) and assist macro */
	#[NCA\HandlesCommand('assist')]
	public function assistCommand(CmdContext $context): void {
		if (!count($this->callers)) {
			$context->reply(B::text('No callers have been set yet.'));
			return;
		}
		$context->reply(B::window('Current callers')->add(...$this->getAssistMessage())->asDocument());
	}

	/** Remove a player from all or only a specific assist list */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	#[NCA\Help\Example('assist rem Nady', 'Remove Nady from all assist lists')]
	#[NCA\Help\Example('assist rem FOO.Nady', 'Remove Nady from the assist lists FOO')]
	public function assistRemCommand(
		CmdContext $context,
		#[Remove] string $action,
		string $toRemove
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		$parts = explode('.', $toRemove, 2);
		$group = null;
		if (count($parts) === 2) {
			$toRemove = Utils::normalizeCharacter($parts[1]);
			$group = strtolower($parts[0]);
		} else {
			$toRemove = Utils::normalizeCharacter($toRemove);
		}
		$removed = false;
		$backup = $this->backupCallers($context->char->name, $context->message);
		foreach ($this->callers as $name => $list) {
			if (isset($group) && $group !== $name) {
				continue;
			}
			$list->callers = array_values(
				array_filter(
					$list->callers,
					static function (Caller $caller) use (&$removed, $toRemove): bool {
						if ($caller->name === $toRemove) {
							$removed = true;
							return false;
						}
						return true;
					}
				)
			);
		}
		if (!$removed) {
			$context->reply(B::formatError('<kbd>{name}</kbd> is not in the list of callers.', name: $toRemove));
			return;
		}
		$this->storeBackup($backup);
		$this->cleanupEmptyLists();
		$context->reply(B::formatSuccess('Removed <kbd>{name}</kbd> from the list of callers.', name: $toRemove));
	}

	/** Clear a specific assist list */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	#[NCA\Help\Example('assist clear FOO', 'Clear the assist list FOO')]
	#[NCA\Help\Example(
		'assist clear mine',
		'Clear the assist list from all callers added by yourself'
	)]
	#[NCA\Help\Example(
		'assist clear notmine',
		'Clear the assist list from all callers not added by yourself'
	)]
	public function assistClearListCommand(
		CmdContext $context,
		#[Str('clear')] string $action,
		#[Regexp('.*')] string $assistList
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$backup = $this->backupCallers($context->char->name, $context->message);
		$countBefore = $this->countCallers();
		$assistList = strtolower($assistList);
		if ($assistList === '' || isset($this->callers[$assistList])) {
			$name = $this->callers[$assistList]->name;
			unset($this->callers[$assistList]);
			if ($assistList === '') {
				$msg = B::text('Global callers have been cleared');
			} else {
				$msg = B::format('Callers for <strong>{name}</strong> have been cleared', name: $name);
			}
		} elseif ($assistList === 'mine') {
			foreach ($this->callers as $list) {
				$list->removeCallersAddedBy($context->char->name, false, false);
			}
			$msg = B::text('All your callers have been cleared');
		} elseif ($assistList === 'notmine') {
			foreach ($this->callers as $list) {
				$list->removeCallersAddedBy($context->char->name, false, true);
			}
			$msg = B::text('All callers not added by you have been cleared');
		} else {
			/** @var list<Caller> */
			$removed = [];
			foreach ($this->callers as $list) {
				array_push($removed, ...$list->removeCallersAddedBy($assistList, true, false));
			}
			$addedBy = array_unique(array_column($removed, 'addedBy'));
			if (!count($addedBy)) {
				$context->reply(B::formatError('No callers found that were added by <kbd>{search}</kbd>.', search: $assistList));
				return;
			}
			$msg = B::text('All callers added by ', self::enumerate(...$addedBy), ' have been cleared');
		}
		$countAfter = $this->countCallers();
		$context->reply(B::success($msg, ' (' . ($countBefore - $countAfter) . "/{$countBefore})"));
		$this->cleanupEmptyLists();
		$this->storeBackup($backup);

		$event = new AssistClearEvent();
		$this->eventManager->dispatch($event);
	}

	/** Clear all assist lists */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	public function assistClearCommand(CmdContext $context, #[Str('clear')] string $action): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		$this->clearCallers($context->char->name, $context->message);
		$context->reply(B::success('Callers have been cleared.'));
	}

	/**
	 * Clear the list of callers
	 *
	 * @param string $sender  The person who clears the callers
	 * @param string $command The command to log in the caller history
	 */
	public function clearCallers(string $sender, string $command): void {
		if (count($this->callers)) {
			$this->storeBackup($this->backupCallers($sender, $command));
		}
		$this->callers = [];
		$event = new AssistClearEvent();
		$this->eventManager->dispatch($event);
	}

	/** Create an assist macro for multiple characters */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	public function assistSetCommand(
		CmdContext $context,
		#[Str('set')] string $action,
		PCharacter ...$callers
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		$errors = [];
		$newCallers = [];
		$groupName = '';
		for ($i = 0; $i < count($callers); $i++) {
			$name = $callers[$i]();
			$uid = $this->chatBot->getUid($name);
			if (!isset($uid)) {
				$errors []= B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name);
			} elseif (
				!$this->myOrg->isMember($name)
				&& !$this->buddylistManager->isUidOnline($uid)
				&& !$this->chatBot->inChatlist($name)
			) {
				$errors []= B::formatError('Character <kbd>{name}</kbd> is not in this bot.', name: $name);
			} else {
				$newCallers []= $name;
			}
			if (count($errors) && $i === 0) {
				$groupName = $callers[$i]();
				$errors = [];
			}
		}
		if (count($errors)) {
			$context->reply(B::join($errors, B::br()));
			return;
		}

		// reverse array so that the first character will be the primary assist, and so on
		$newCallers = array_map(
			static function (string $name) use ($context): Caller {
				return new Caller($name, $context->char->name);
			},
			array_reverse($newCallers)
		);
		$backup = $this->backupCallers($context->char->name, $context->message);
		$groupKey = strtolower($groupName);
		$this->callers[$groupKey] = new CallerList(
			creator: $context->char->name,
			name: $groupName,
			callers: $newCallers,
		);
		$this->storeBackup($backup);

		$link = $this->getAssistLink('list of callers');
		if ($groupName === '') {
			$context->reply(B::success('Callers set, here is the ', $link));
		} else {
			$context->reply(B::formatSuccess('Callers set for <kbd>{group}</kbd>, here is the {link}', group: $groupName, link: $link));
		}
		$event = new AssistSetEvent(
			lists: array_values($this->callers),
		);
		$this->eventManager->dispatch($event);
	}

	/** Add a new player to the global assist list, or the one given */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	public function assistAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		#[WordStr] ?string $assistList,
		PCharacter $caller
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$assistList ??= '';
		$name = $caller();
		$groupKey = strtolower($assistList);

		$name = Utils::normalizeCharacter($name);
		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name));
			return;
		} elseif (
			!$this->myOrg->isMember($name)
			&& !$this->buddylistManager->isUidOnline($uid)
			&& !$this->chatBot->inChatlist($name)
		) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> is not in this bot.', name: $name));
			return;
		}
		$backup = $this->backupCallers($context->char->name, $context->message);
		if (!isset($this->callers[$groupKey])) {
			$this->callers[$groupKey] = new CallerList(
				creator: $context->char->name,
				name: $assistList,
				callers: [new Caller($name, $context->char->name)],
			);
			$msg = B::text('Added ', B::kbd($name), ' to the new list of callers');
		} else {
			if ($this->callers[$groupKey]->isInList($name)) {
				$context->reply(B::formatError('<kbd>{name}</kbd> is already in the list of callers.', name: $name));
				return;
			}
			array_unshift($this->callers[$groupKey]->callers, new Caller($name, $context->char->name));
			$msg = B::text('Added ', B::kbd($name), ' to the list of callers');
		}
		$this->storeBackup($backup);

		$context->reply(B::success(
			$msg,
			strlen($assistList) ? B::text(' "', B::kbd($assistList), '"') : null,
			'. ',
			$this->getAssistLink('List of callers'),
		));
		$event = new AssistAddEvent(
			lists: array_values($this->callers),
		);
		$this->eventManager->dispatch($event);
	}

	/** Undo the last &lt;steps&gt; or 1 modification(s) of the caller list */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	public function assistUndoCommand(
		CmdContext $context,
		#[Str('undo')] string $action,
		?int $steps
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		if (!count($this->lastCallers)) {
			$context->reply(B::error('No last caller configuration found.'));
			return;
		}
		$steps ??= 1;
		$this->callers = Util::arrayLast($this->lastCallers)->callers;
		$context->reply(B::success(
			'Callers configuration restored. ',
			(count($this->callers) > 0) ? $this->getAssistLink('List of callers') : 'No callers set.',
		));
		$event = new AssistSetEvent(
			lists: array_values($this->callers),
		);
		$this->eventManager->dispatch($event);
	}

	/** See the most recent changes to the list of callers */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	public function assistHistoryCommand(CmdContext $context, #[Str('history')] string $action): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		if (!count($this->lastCallers)) {
			$context->reply(B::error('No last caller configuration found.'));
			return;
		}
		$undo = $count = count($this->lastCallers);
		$list = B::ol();
		foreach ($this->lastCallers as $backup) {
			$list->addItem(
				'[',
				B::cmd("callers undo {$undo}", 'Undo to here'),
				']',
				B::br(),
				B::datetime($backup->time->getTimestamp()),
				' ',
				B::strong(B::symbol(), $backup->command),
				" ({$backup->changer})",
			);
			$undo--;
		}
		$window = B::window("Caller history ({$count})")->add(B::section('Last changes to callers', $list));
		$context->reply($window->asDocument());
	}

	/** Create an assist macro for a single character */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	public function assistOnceCommand(CmdContext $context, PCharacter $char): void {
		$name = $char();
		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			$context->reply(B::formatError('No player named <kbd>{name}</kbd> found.', name: $name));
			return;
		}
		$window = B::window("Quick assist macro for {$name}")->add(
			B::section('Assist macro', B::p(B::client("/macro {$name} /assist {$name}", 'Click me for a macro'))),
		);
		$context->reply(B::text('Please all ', $window->link("assist {$name}")));
	}

	/** Set a given number of random raid members to be callers */
	#[NCA\HandlesCommand(ChatAssistController::CMD_SET_ADD_CLEAR)]
	public function assistRandomCommand(
		CmdContext $context,
		#[Str('random')] string $action,
		int $numCallers
	): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		if (!isset($this->raidController->raid)) {
			$context->reply(B::error('Picking random callers only works in raids.'));
			return;
		}
		if ($numCallers < 1) {
			$context->reply(B::error('You have to pick at least 1 caller.'));
			return;
		}
		$potentialCallers = [];
		foreach ($this->raidController->raid->raiders as $name => $raider) {
			if (!isset($raider->left)) {
				$potentialCallers []= $raider->player;
			}
		}
		if (!count($potentialCallers)) {
			$context->reply(B::error('There is no one in the raid right now.'));
			return;
		}
		$potentialCallers = $this->removeNeverCallers(...$potentialCallers);
		if (!count($potentialCallers)) {
			$context->reply(B::error('There are no potential callers in the raid.'));
			return;
		}
		$pickedCallerIDs = (array)array_rand(
			$potentialCallers,
			min($numCallers, count($potentialCallers))
		);
		$pickedCallers = [];
		$callerNames = [];
		foreach ($pickedCallerIDs as $callerID) {
			$callerNames []= $potentialCallers[$callerID];
			$pickedCallers []= new Caller($potentialCallers[$callerID], $context->char->name);
		}

		$backup = $this->backupCallers($context->char->name, $context->message);
		$this->callers = [];
		$this->callers[''] = new CallerList(
			creator: $context->char->name,
			name: '',
			callers: $pickedCallers,
		);
		$this->storeBackup($backup);

		$context->reply(B::success(
			'Set ',
			self::enumerate(...$callerNames),
			' to be the new callers. ',
			$this->getAssistLink('List of callers'),
		));
		$event = new AssistSetEvent(
			lists: array_values($this->callers),
		);
		$this->eventManager->dispatch($event);
	}

	protected function storeBackup(CallerBackup $backup): void {
		$this->lastCallers []= $backup;
		$this->lastCallers = array_slice(
			$this->lastCallers,
			-1 * $this->callersUndoSteps
		);
	}

	/**
	 * From a list of character names, return only those whose profession
	 * is not in the never_auto_callers profession list
	 *
	 * @return list<string>
	 */
	protected function removeNeverCallers(string ...$members): array {
		$forbiddenProfs = array_map(
			Profession::fromName(...),
			explode(':', $this->neverAutoCallers)
		);
		$players = $this->playerManager->searchByNames(
			$this->config->main->dimension,
			...$members
		);
		return $players->filter(static function (Player $member) use ($forbiddenProfs): bool {
			return !isset($member->profession)
				|| !in_array($member->profession, $forbiddenProfs, true);
		})->pluckStrings('name')
		->values()
		->toList();
	}

	/** Store a caller backup */
	/** "<strong>A</strong>, <strong>B</strong> and <strong>C</strong>" */
	private static function enumerate(string ...$names): InlineContent {
		return B::join(array_map(static fn (string $name): InlineContent => B::strong($name), $names), ', ', ' and ');
	}
}
