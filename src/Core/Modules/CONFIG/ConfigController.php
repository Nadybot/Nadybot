<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\ListBuilder;
use Exception;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Str,
	Attributes\Parameter\StrChoice,
	Attributes\Parameter\WordStr,
	ClassLoader,
	CmdContext,
	Collection,
	CommandAlias,
	CommandManager,
	DB,
	EventManager,
	Exceptions\InsufficientAccessException,
	Exceptions\UserException,
	Filesystem,
	HelpManager,
	Markup,
	ModuleInstance,
	Registry,
	Safe,
	SettingHandlers\SettingHandler,
	SettingManager,
	SubcommandManager,
	Types\AccessLevel,
	Types\ModuleInstanceInterface,
	Types\Status,
};
use Nadybot\Core\DBSchema\{
	CmdCfg,
	CmdPermission,
	EventCfg,
	Setting,
};
use ReflectionClass;
use ValueError;

#[
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'config',
		accessLevel: AccessLevel::Mod,
		description: 'Configure bot settings',
		defaultStatus: Status::Enabled
	),
	NCA\Instance
]
class ConfigController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private SubcommandManager $subcommandManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private HelpManager $helpManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private ClassLoader $classLoader;

	#[NCA\Setup]
	public function setup(): void {
		// construct list of command handlers
		$filename = [];
		$reflectedClass = new ReflectionClass($this);
		$className = Registry::formatName(static::class);
		foreach ($reflectedClass->getMethods() as $reflectedMethod) {
			if (str_ends_with(strtolower($reflectedMethod->name), 'command')) {
				$filename []= "{$className}.{$reflectedMethod->name}";
			}
		}
		$filename = implode(',', $filename);

		foreach ($this->commandManager->getPermissionSets() as $set) {
			$this->commandManager->activate($set->name, $filename, 'config', AccessLevel::Mod);
		}
	}

	/** Get a list of modules which can be configured */
	#[NCA\HandlesCommand('config')]
	public function configCommand(CmdContext $context): void {
		$quick = [];
		foreach ($this->commandManager->getPermissionSets() as $set) {
			$quick []= B::format(
				'{name} Commands [{enable}] [{disable}]',
				name: ucfirst(strtolower($set->name)),
				enable: B::cmd("config cmd enable {$set->name}", 'enable all'),
				disable: B::cmd("config cmd disable {$set->name}", 'disable all'),
			);
		}
		$quick []= B::format(
			'ALL Commands [{enable}] [{disable}]',
			enable: B::cmd('config cmd enable all', 'enable all'),
			disable: B::cmd('config cmd disable all', 'disable all'),
		);

		$modules = $this->getModules();
		$lines = [];
		foreach ($modules as $module) {
			$numEnabled = $module->num_commands_enabled + $module->num_events_enabled;
			$numDisabled = $module->num_commands_disabled + $module->num_events_disabled;
			if ($numEnabled > 0 && $numDisabled > 0) {
				$status = B::yellow('Partial');
			} elseif ($numDisabled === 0) {
				$status = B::on('Running');
			} else {
				$status = B::off('Disabled');
			}
			$lines []= B::format(
				'{on} {off} [{configure}] {name} ({status})',
				on: CommandlistController::toggleLink("config mod {$module->name} enable all", 'ON', $numDisabled > 0),
				off: CommandlistController::toggleLink("config mod {$module->name} disable all", 'OFF', $numEnabled > 0),
				configure: B::cmd("config {$module->name}", 'configure'),
				name: strtoupper($module->name),
				status: $status,
			);
		}

		$context->reply(
			B::window('Module Config (' . count($modules) . ')')->add(
				B::section('Quick config')->add(self::lines($quick)),
				self::lines($lines),
			)->asDocument()
		);
	}

	/** Turn a permission set for all modules on or off */
	#[NCA\HandlesCommand('config')]
	#[NCA\Help\Example('config cmd enable all')]
	#[NCA\Help\Example('config cmd disable guild')]
	public function toggleChannelOfAllModulesCommand(
		CmdContext $context,
		#[Str('cmd')] string $cmd,
		bool $status,
		#[WordStr] #[Str('all')] string $permissionSet,
	): void {
		$permissionSet = strtolower($permissionSet);
		if ($permissionSet !== 'all' && !$this->commandManager->hasPermissionSet($permissionSet)) {
			$context->reply(self::noSuchPermissionSet($permissionSet));
			return;
		}
		$permQuery = $this->db->table(CmdPermission::getTable());
		$query = $this->db->table(CmdCfg::getTable())
			->where('cmdevent', 'cmd')
			->where('cmd', '!=', 'config');
		$confirmString = 'all';
		if ($permissionSet !== 'all') {
			$permQuery->where('permission_set', $permissionSet);
			$confirmString = 'all ' . $permissionSet;
		}

		$data = $query->asObj(CmdCfg::class);
		$permissions = $permQuery->whereIn('cmd', $data->pluckStrings('cmd')->toList())
			->asObj(CmdPermission::class)
			->groupBy('cmd');
		$updated = [];

		foreach ($data as $row) {
			$cmdPerms = $permissions->get($row->cmd, new Collection());
			foreach ($cmdPerms as $perm) {
				if (!$this->accessManager->checkAccess($context->char->name, $perm->access_level)) {
					continue;
				}
				$updated []= $perm->id;
				if ($status) {
					$this->commandManager->activate($perm->permission_set, $row->file, $row->cmd, $perm->access_level);
				} else {
					$this->commandManager->deactivate($perm->permission_set, $row->file, $row->cmd);
				}
			}
		}

		$this->db->table(CmdPermission::getTable())
			->whereIn('id', $updated)
			->update(['enabled' => $status]);

		$context->reply(B::formatSuccess(
			'Successfully {status} {what} commands.',
			status: self::status($status),
			what: $confirmString,
		));
	}

	/** Turn one or all permission sets of a single module on or off */
	#[NCA\HandlesCommand('config')]
	#[NCA\Help\Example('config mod WEBSERVER_MODULE disable all')]
	#[NCA\Help\Example('config mod GUILD_MODULE enable guild')]
	public function toggleModuleChannelCommand(
		CmdContext $context,
		#[Str('mod')] string $action,
		string $module,
		bool $enable,
		#[WordStr] #[Str('all')] string $permissionSet,
	): void {
		$permissionSet = strtolower($permissionSet);
		if ($permissionSet !== 'all' && !$this->commandManager->hasPermissionSet($permissionSet)) {
			$context->reply(self::noSuchPermissionSet($permissionSet));
			return;
		}
		if (!$this->toggleModule($module, $permissionSet, $enable)) {
			$context->reply(B::formatError(
				'Could not find module <kbd>{module}</kbd>{inSet}.',
				module: $module,
				inSet: self::inPermissionSet($permissionSet, 'for'),
			));
			return;
		}
		$context->reply(B::formatSuccess(
			'Updated status of module <strong>{module}</strong>{inSet} to {status}.',
			module: $module,
			inSet: self::inPermissionSet($permissionSet),
			status: self::status($enable),
		));
	}

	/** Turn one or all permission set of a single command on or off */
	#[NCA\HandlesCommand('config')]
	#[NCA\Help\Example('config cmd raid enable all')]
	#[NCA\Help\Example('config subcmd points see other enable msg')]
	public function toggleCommandChannelCommand(
		CmdContext $context,
		#[StrChoice('cmd', 'subcmd')] string $type,
		string $cmd,
		bool $enable,
		#[WordStr, Str('all')] string $permissionSet,
	): void {
		$type = strtolower($type);
		$permissionSet = strtolower($permissionSet);
		if ($permissionSet !== 'all' && !$this->commandManager->hasPermissionSet($permissionSet)) {
			$context->reply(self::noSuchPermissionSet($permissionSet));
			return;
		}
		try {
			$result = $this->toggleCmd(
				$context->char->name,
				$type === 'subcmd',
				$cmd,
				$permissionSet,
				$enable
			);
		} catch (InsufficientAccessException $e) {
			$context->reply(B::error($e->getMessage()));
			return;
		}
		$type = str_replace('cmd', 'command', $type);
		if (!$result) {
			$context->reply(B::formatError(
				'Could not find {type} <kbd>{cmd}</kbd>{inSet}.',
				type: $type,
				cmd: $cmd,
				inSet: self::inPermissionSet($permissionSet, 'for'),
			));
			return;
		}
		$context->reply(B::formatSuccess(
			'Updated status of {type} <strong>{cmd}</strong> to {status}{inSet}.',
			type: $type,
			cmd: $cmd,
			status: self::status($enable),
			inSet: self::inPermissionSet($permissionSet),
		));
	}

	/** Turn one or all permission sets of a single event on or off */
	#[NCA\HandlesCommand('config')]
	public function toggleEventCommand(
		CmdContext $context,
		#[Str('event')] string $type,
		#[WordStr] string $event,
		string $eventHandler,
		bool $enable,
		#[WordStr] #[Str('all')] string $permissionSet,
	): void {
		$permissionSet = strtolower($permissionSet);
		if ($permissionSet !== 'all' && !$this->commandManager->hasPermissionSet($permissionSet)) {
			$context->reply(self::noSuchPermissionSet($permissionSet));
			return;
		}

		if (!$this->toggleEvent($event, $eventHandler, $enable)) {
			$context->reply(B::formatError(
				'Could not find event <kbd>{event}</kbd> for handler <kbd>{handler}</kbd>.',
				event: $event,
				handler: $eventHandler,
			));
			return;
		}

		$context->reply(B::formatSuccess(
			'Updated status of event <strong>{event}</strong> to {status}.',
			event: $event,
			status: self::status($enable),
		));
	}

	/** Enable or disable a command or subcommand for one or all permission sets */
	public function toggleCmd(string $sender, bool $subCmd, string $cmd, string $permSet, bool $enable): bool {
		$cmdEvent = $subCmd ? 'subcmd' : 'cmd';
		$cfg = $this->commandManager->get($cmd, ($permSet === 'all') ? null : $permSet);
		if (!isset($cfg) || $cmd === 'config' || $cfg->cmdevent !== $cmdEvent) {
			return false;
		}

		if (!$this->checkCommandAccessLevels($cfg, $sender)) {
			throw new InsufficientAccessException('You do not have the required access level to change this command.');
		}

		$this->toggleCmdCfg($cfg, $enable);
		$this->db->table(CmdPermission::getTable())
			->whereIn('id', array_column($cfg->permissions, 'id'))
			->update(['enabled' => $enable]);

		// for subcommands which are handled differently
		$this->subcommandManager->loadSubcommands();
		return true;
	}

	/** Enable or disable an event */
	public function toggleEvent(string $eventType, string $file, bool $enable): bool {
		if ($file === '') {
			return false;
		}
		$query = $this->db->table(EventCfg::getTable())
			->where('file', $file)
			->where('type', $eventType)
			->select('*');

		$data = $query->asObj(EventCfg::class);
		$data->each(function (EventCfg $cfg) use ($enable): void {
			$this->toggleEventCfg($cfg, $enable);
		});

		$query->update(['status' => (int)$enable]);

		return true;
	}

	/**
	 * Enable or disable all commands and events for a module
	 *
	 * @param string $module        Name of the module
	 * @param string $permissionSet msg, priv, guild or all
	 * @param bool   $enable        true for enabling, false for disabling
	 *
	 * @return bool True for success, False if the module doesn't exist
	 */
	public function toggleModule(string $module, string $permissionSet, bool $enable): bool {
		$commands = $this->commandManager->getAllForModule($module, true)
			->where('cmd', '!=', 'config');
		$events = new Collection();
		$eventQuery = null;
		if ($permissionSet === 'all') {
			$eventQuery = $this->db->table(EventCfg::getTable())
				->where('module', $module);
			$events = $eventQuery->asObj(EventCfg::class);
		}
		if ($permissionSet !== 'all') {
			$commands = $commands->filter(static function (CmdCfg $cfg) use ($permissionSet): bool {
				$cfg->permissions = (new Collection($cfg->permissions))
					->where('permission_set', $permissionSet)->toArray();
				return !(!count($cfg->permissions));
			});
		}

		$ids = [];
		foreach ($commands as $cmd) {
			$ids = array_merge($ids, array_column($cmd->permissions, 'id'));
			$this->toggleCmdCfg($cmd, $enable);
		}
		foreach ($events as $event) {
			$this->toggleEventCfg($event, $enable);
		}

		$this->db->table(CmdPermission::getTable())
			->whereIn('id', $ids)
			->update(['enabled' => $enable]);
		if ($events->isNotEmpty() && isset($eventQuery)) {
			$eventQuery->update(['status' => (int)$enable]);
		}

		// for subcommands which are handled differently
		$this->subcommandManager->loadSubcommands();
		return true;
	}

	public function toggleCmdCfg(CmdCfg $cfg, bool $enable): void {
		foreach ($cfg->permissions as $perm) {
			if ($perm->enabled === $enable) {
				continue;
			}
			if ($cfg->cmdevent === 'cmd') {
				if ($enable) {
					$this->commandManager->activate($perm->permission_set, $cfg->file, $cfg->cmd, $perm->access_level);
				} else {
					$this->commandManager->deactivate($perm->permission_set, $cfg->file, $cfg->cmd);
				}
			}
		}
	}

	public function toggleEventCfg(EventCfg $cfg, bool $enable): void {
		if (($cfg->status === Status::Enabled) === $enable) {
			return;
		}
		if ($cfg->verify !== 0) {
			if ($enable) {
				$this->eventManager->activate($cfg->type, $cfg->file);
			} else {
				$this->eventManager->deactivate($cfg->type, $cfg->file);
			}
		}
	}

	/** Sets a command's access level for one or all permission sets */
	#[NCA\HandlesCommand('config')]
	#[NCA\Help\Example('config cmd raid admin all member')]
	#[NCA\Help\Example('config subcmd points modify admin msg mod')]
	public function setAccessLevelOfChannelCommand(
		CmdContext $context,
		#[StrChoice('subcmd', 'cmd')] string $category,
		string $cmd,
		#[Str('admin')] string $admin,
		#[WordStr] #[Str('all')] string $permissionSet,
		string $accessLevel
	): void {
		try {
			$alEnum = AccessLevel::fromName($accessLevel);
		} catch (ValueError) {
			$context->reply(B::formatError('Invalid access level <kbd>{al}</kbd>.', al: $accessLevel));
			return;
		}
		$category = strtolower($category);
		$command = strtolower($cmd);
		$permissionSet = strtolower($permissionSet);
		if ($permissionSet !== 'all' && !$this->commandManager->hasPermissionSet($permissionSet)) {
			$context->reply(self::noSuchPermissionSet($permissionSet));
			return;
		}

		$type = 'command';
		try {
			if ($category === 'cmd') {
				$result = $this->changeCommandAL($context->char->name, $command, $permissionSet, $alEnum);
			} else {
				$type = 'subcommand';
				$result = $this->changeSubcommandAL($context->char->name, $command, $permissionSet, $alEnum);
			}
		} catch (InsufficientAccessException $e) {
			$context->reply(B::error("You do not have the required access level to change this {$type}."));
			return;
		} catch (Exception $e) {
			$context->reply(B::error($e->getMessage()));
			return;
		}

		if ($result === 0) {
			$context->reply(B::formatError(
				'Could not find {type} <kbd>{cmd}</kbd>{inSet}.',
				type: $type,
				cmd: $command,
				inSet: self::inPermissionSet($permissionSet, 'for'),
			));
			return;
		}
		if ($result === -1) {
			$context->reply(B::error("You may not set the access level for a {$type} above your own access level."));
			return;
		}
		$context->reply(B::formatSuccess(
			'Updated access of {type} <strong>{cmd}</strong>{inSet} to <strong>{al}</strong>.',
			type: $type,
			cmd: $command,
			inSet: self::inPermissionSet($permissionSet),
			al: $alEnum->displayNameUC(),
		));
	}

	public function changeCommandAL(string $sender, string $command, string $permSet, AccessLevel $accessLevel): int {

		$cfg = $this->commandManager->get($command, ($permSet === 'all') ? null : $permSet);

		if (!isset($cfg)) {
			return 0;
		} elseif (!$this->checkCommandAccessLevels($cfg, $sender)) {
			throw new InsufficientAccessException('You do not have the required access level to change this command.');
		} elseif (!$this->accessManager->checkAccess($sender, $accessLevel)) {
			return -1;
		}
		$this->commandManager->updateStatus($permSet, $command, null, Status::Enabled, $accessLevel);
		return 1;
	}

	public function changeSubcommandAL(string $sender, string $command, string $permSet, AccessLevel $accessLevel): int {
		$cfg = $this->commandManager->get($command, $permSet);
		if (!isset($cfg)) {
			return 0;
		} elseif (!$this->checkCommandAccessLevels($cfg, $sender)) {
			throw new InsufficientAccessException('You do not have the required access level to change this subcommand.');
		} elseif (!$this->accessManager->checkAccess($sender, $accessLevel)) {
			return -1;
		}
		$this->db->table(CmdPermission::getTable())
			->whereIn('id', array_column($cfg->permissions, 'id'))
			->update(['access_level' => $accessLevel]);
		$this->subcommandManager->loadSubcommands();
		return 1;
	}

	/** Check if sender has access to all commands in $data */
	public function checkCommandAccessLevels(CmdCfg $data, string $sender): bool {
		foreach ($data->permissions as $permission) {
			if (!$this->accessManager->checkAccess($sender, $permission->access_level)) {
				return false;
			}
		}
		return true;
	}

	/** Show information and permissions of a command, detailed by permission set */
	#[NCA\HandlesCommand('config')]
	public function configCommandCommand(
		CmdContext $context,
		#[Str('cmd')] string $action,
		#[WordStr] string $cmd
	): void {
		$cmd = strtolower($cmd);

		$aliasCmd = $this->commandAlias->getBaseCommandForAlias($cmd);
		if ($aliasCmd !== null) {
			$cmd = $aliasCmd;
		}

		$cfg = $this->commandManager->get($cmd);
		if (!isset($cfg) || $cmd === 'config') {
			$context->reply(B::formatError('Could not find command <kbd>{cmd}</kbd>.', cmd: $cmd));
			return;
		}
		$window = B::window(ucfirst($cmd).' Config');
		$permSets = $this->commandManager->getPermissionSets();
		foreach ($permSets as $permSet) {
			$window->add(
				B::section(ucfirst(strtolower($permSet->name)))->add($this->getCommandInfo($cmd, $permSet->name))
			);
		}

		foreach ($permSets as $permSet) {
			$subcommands = $this->getSubCommandInfo($cmd, $permSet->name);
			if (count($subcommands) > 0) {
				$window->add(B::h1("Available Subcommands in {$permSet->name}"), ...$subcommands);
			}
		}

		$help = $this->helpManager->findDocument($cmd, $context->char->name);
		if ($help !== null) {
			$window->add(B::h1("Help ({$cmd})"), $help);
		}

		$context->reply($window->asDocument());
	}

	/** A line like "Aliases: alias1, alias2" for command $cmd, or null if it has none */
	public function getAliasInfo(string $cmd): ?Content {
		$aliases = $this->commandAlias->findAliasesByCommand($cmd)
			->where('status', 1)
			->pluckStrings('alias');
		if ($aliases->isEmpty()) {
			return null;
		}
		return B::p(B::format(
			'Aliases: {aliases}',
			aliases: B::join($aliases->map(B::strong(...))->toList()),
		));
	}

	/**
	 * The module's README as a document
	 *
	 * README.aoxml is AoXML. Modules of others can still have a README.txt, which is
	 * BBML, and has no links, so its URLs are made some.
	 */
	public function getModuleDescriptionDocument(string $module): ?Document {
		$path = $this->classLoader->getModulePath(strtoupper($module));
		if (!isset($path)) {
			return null;
		}
		$files = [];
		foreach ($this->fs->listFiles($path) as $file) {
			$files[strtolower($file)] = $path . \DIRECTORY_SEPARATOR . $file;
		}
		if (isset($files['readme.aoxml'])) {
			return $this->markup->parse(trim($this->fs->read($files['readme.aoxml'])));
		}
		if (!isset($files['readme.txt'])) {
			return null;
		}
		return $this->markup->importBbml(Safe::pregReplaceCallback(
			"/(https?:\/\/[^\s\n<]+)/s",
			static fn (array $matches): string => "<a href='chatcmd:///start {$matches[1]}'>{$matches[1]}</a>",
			trim($this->fs->read($files['readme.txt'])),
		));
	}

	/**
	 * The module's README for the web UI
	 *
	 * The UI inserts it as HTML and turns URLs into links by itself, so this is
	 * text without any formatting, in which only the special characters are escaped.
	 */
	public function getModuleDescription(string $module): ?string {
		$description = $this->getModuleDescriptionDocument($module);
		return isset($description)
			? htmlspecialchars($this->markup->plain($description), \ENT_NOQUOTES)
			: null;
	}

	/** Show configuration and controls for a single module */
	#[NCA\HandlesCommand('config')]
	public function configModuleCommand(CmdContext $context, #[WordStr] string $module): void {
		$module = strtoupper($module);
		$found = false;

		$window = B::window("{$module} Configuration")->add(B::format(
			'Enable/disable entire module: [{on}] [{off}]',
			on: B::cmd("config mod {$module} enable all", 'enable'),
			off: B::cmd("config mod {$module} disable all", 'disable'),
		));
		$description = $this->getModuleDescriptionDocument($module);
		if (isset($description)) {
			$window->add(B::section('Description', $description));
		}

		$data = $this->getModuleSettings($module);
		if (count($data) > 0) {
			$found = true;
			$settings = B::ul();
			foreach ($data as $row) {
				$settings->addItem($this->renderSetting($row, $context));
			}
			$window->add(B::section('Settings')->add($settings));
		}

		$data = $this->commandManager->getAll(true)->where('module', $module);
		if ($data->isNotEmpty()) {
			$found = true;
			$data = $data->uasort(static function (CmdCfg $a, CmdCfg $b): int {
				return strcmp($a->cmd, $b->cmd);
			});
			$window->add(B::section('Commands')->add($this->renderCommands($data)));
		}

		$data = $this->db->table(EventCfg::getTable())
			->where('module', $module)
			->orderBy('type')
			->asObj(EventCfg::class);
		if ($data->isNotEmpty()) {
			$found = true;
			$events = B::ul();
			foreach ($data as $row) {
				$enabled = $row->status === Status::Enabled;
				$events->addItem(B::format(
					'<strong>{type}</strong>{description} - ({status}): [{link}]',
					type: $row->type,
					description: ($row->description !== '' && $row->description !== 'none') ? " ({$row->description})" : null,
					status: $enabled ? B::on('Enabled') : B::off('Disabled'),
					link: $enabled
						? B::cmd("config event {$row->type} {$row->file} disable all", 'disable')
						: B::cmd("config event {$row->type} {$row->file} enable all", 'enable'),
				));
			}
			$window->add(B::section('Events')->add($events));
		}

		if (!$found) {
			$context->reply(B::formatError('Could not find module <kbd>{module}</kbd>.', module: $module));
			return;
		}
		$context->reply($window->asDocument());
	}

	/** Gets a setting's access level */
	#[NCA\HandlesCommand('config')]
	#[NCA\Help\Example('config setting symbol')]
	public function getAccessLevelOfSetting(
		CmdContext $context,
		#[StrChoice('setting')] string $category,
		#[WordStr] string $setting,
	): void {
		$setting = strtolower($setting);

		$row = $this->db->table(Setting::getTable())
			->where('name', $setting)
			->firstObj(Setting::class);
		if ($row === null) {
			$context->reply(self::noSuchSetting($setting));
			return;
		}
		$context->reply(B::format(
			'The current access level to change the setting <strong>{setting}</strong> is <strong>{al}</strong>.',
			setting: $setting,
			al: $row->access_level?->displayNameUC(),
		));
	}

	/** Sets a setting's access level */
	#[NCA\HandlesCommand('config')]
	#[NCA\Help\Example('config setting symbol admin superadmin')]
	public function setAccessLevelOfSetting(
		CmdContext $context,
		#[StrChoice('setting')] string $category,
		#[WordStr] string $setting,
		#[Str('admin')] string $admin,
		string $accessLevel
	): void {
		$setting = strtolower($setting);

		try {
			$enumAL = AccessLevel::fromName($accessLevel);
			$result = $this->changeSettingAL($context->char->name, $setting, $enumAL);
		} catch (ValueError) {
			$context->reply(B::formatError('<kbd>{al}</kbd> is not a valid access level.', al: $accessLevel));
			return;
		} catch (InsufficientAccessException) {
			$context->reply(B::error("You do not have the required access level to change this setting's access level."));
			return;
		} catch (UserException $e) {
			$context->reply($this->markup->error($e->markup));
			return;
		}
		if ($result === 0) {
			$context->reply(self::noSuchSetting($setting));
			return;
		}
		$context->reply(B::formatSuccess(
			'Required access level to change setting <strong>{setting}</strong> changed to <strong>{al}</strong>.',
			setting: $setting,
			al: $enumAL->displayNameUC(),
		));
	}

	public function changeSettingAL(string $sender, string $setting, AccessLevel $accessLevel): int {
		$row = $this->db->table(Setting::getTable())
			->where('name', $setting)
			->firstObj(Setting::class);
		if ($row === null) {
			return 0;
		}
		$charAL = $this->accessManager->getAccessLevelForCharacter($sender);
		if ($charAL->lowerThan($accessLevel)) {
			throw new UserException('You cannot change the required access level above your own.');
		}

		if (!$this->accessManager->checkAccess($sender, $row->access_level??AccessLevel::Superadmin)) {
			throw new InsufficientAccessException("You do not have the required access level to change this setting's access level.");
		}
		return $this->db->table(Setting::getTable())
			->where('name', $setting)
			->update(['admin' => $accessLevel]);
	}

	/**
	 * Get a list of all installed modules and some stats regarding the settings
	 *
	 * @return list<ConfigModule>
	 */
	public function getModules(): array {
		$modules = [];
		foreach (Registry::getAllInstances() as $name => $instance) {
			if (!($instance instanceof ModuleInstanceInterface)) {
				continue;
			}
			$moduleName = $instance->getModuleName();
			if ($moduleName === '') {
				continue;
			}
			$modules[$moduleName] = true;
		}
		ksort($modules);
		$eventQuery = $this->db->table(EventCfg::getTable())
			->select('module');
		$eventQuery->selectRaw($eventQuery->grammar->wrap('status') . '+2 ' . $eventQuery->as('status'));
		$settingsQuery = $this->db->table(Setting::getTable())
			->select('module');
		$settingsQuery->selectRaw('4 ' . $settingsQuery->as('status'));

		$outerQuery = $this->db->fromSub(
			$eventQuery->unionAll($settingsQuery),
			't'
		)->groupBy('t.module')
		->orderBy('module')
		->select('t.module');
		$stat = $outerQuery->grammar->wrap('status');
		$outerQuery->selectRaw(
			"SUM(CASE WHEN {$stat} = 2 then 1 ELSE 0 END)".
			$outerQuery->as('count_events_disabled')
		);
		$outerQuery->selectRaw(
			"SUM(CASE WHEN {$stat} = 3 then 1 ELSE 0 END)".
			$outerQuery->as('count_events_enabled')
		);
		$outerQuery->selectRaw(
			"SUM(CASE WHEN {$stat} = 4 then 1 ELSE 0 END)".
			$outerQuery->as('count_settings')
		);

		$data = $outerQuery->asObj(ModuleStats::class)->keyByString('module');

		/** @var Collection<string,Collection<int,CmdCfg>> */
		$commands = $this->commandManager->getAll()->groupByString('module');
		$result = [];

		foreach ($modules as $module => $dummy) {
			$row = $data->get($module);

			/** @var Collection<int,CmdCfg> */
			$dummy = new Collection();
			$moduleCmds = $commands->get($module, $dummy);
			if ($moduleCmds->isEmpty() && !isset($row)) {
				continue;
			}
			$numCommandsEnabled = 0;
			$numCommandsDisabled = 0;
			if ($moduleCmds->isNotEmpty()) {
				$numCommandsEnabled = $moduleCmds
					->reduce(static function (int $enabled, CmdCfg $cfg): int {
						return $enabled + (new Collection($cfg->permissions))
							->where('enabled', true)->count();
					}, 0);
				$numCommandsDisabled = $moduleCmds
					->reduce(static function (int $disabled, CmdCfg $cfg): int {
						return $disabled + (new Collection($cfg->permissions))
							->where('enabled', false)->count();
					}, 0);
			}
			$result []= new ConfigModule(
				name: $module,
				description: $this->getModuleDescription($module),
				num_commands_enabled: $numCommandsEnabled,
				num_commands_disabled: $numCommandsDisabled,
				num_events_disabled: isset($row) ? $row->count_events_disabled : 0,
				num_events_enabled: isset($row) ? $row->count_events_enabled : 0,
				num_settings: isset($row) ? $row->count_settings : 0,
			);
		}
		return $result;
	}

	/**
	 * Get all access levels, their name, full name and numeric value
	 *
	 * @return list<ModuleAccessLevel>
	 */
	public function getValidAccessLevels(): array {
		$result = [];
		$showRaidAL = $this->showRaidAL();
		foreach (AccessLevel::cases() as $accessLevel) {
			if ($accessLevel === AccessLevel::None) {
				continue;
			}
			$enabled = true;
			if ($accessLevel->isRaidAL() && !$showRaidAL) {
				$enabled = false;
			}
			$result []= new ModuleAccessLevel(
				name: $accessLevel->displayNameUC(),
				value: $accessLevel->value,
				numeric_value: $accessLevel->toInt(),
				enabled: $enabled,
			);
		}
		return $result;
	}

	/**
	 * Get all settings for a module
	 *
	 * @return SettingHandler[]
	 *
	 * @psalm-return list<SettingHandler>
	 */
	public function getModuleSettings(string $module): array {
		$module = strtoupper($module);

		/**
		 * @var SettingHandler[]
		 *
		 * @psalm-var list<SettingHandler>
		 */
		$handlers = $this->db->table(Setting::getTable())
			->where('module', $module)
			->orderBy('mode')
			->orderBy('description')
			->asObj(Setting::class)
			->map(function (Setting $setting): ?SettingHandler {
				return $this->settingManager->getSettingHandler($setting);
			})
			->filter(static fn (?SettingHandler $handler): bool => isset($handler))
			->each(static function (?SettingHandler $handler): void {
				if (isset($handler)) {
					Registry::injectDependencies($handler);
				}
			})->toList();
		return $handlers;
	}

	/** Check if we need to show the raid access levels */
	private function showRaidAL(): bool {
		return $this->db->table(CmdCfg::getTable(), 'c')
			->join(CmdPermission::getTable() . ' as p', 'c.cmd', 'p.cmd')
			->where('c.module', 'RAID_MODULE')
			->where('p.enabled', true)
			->exists();
	}

	/** This helper method builds information and controls for given command. */
	private function getCommandInfo(string $cmd, string $permSet): Content {
		$cfg = $this->commandManager->get($cmd, $permSet);
		if (!isset($cfg) || !isset($cfg->permissions[$permSet])) {
			$status = B::off('Unused');
		} else {
			$perm = $cfg->permissions[$permSet];
			$status = B::format(
				'{status} (Access: {al})',
				status: $perm->enabled ? B::on('Enabled') : B::off('Disabled'),
				al: $perm->access_level->displayNameUC(),
			);
		}
		return self::lines([
			$status,
			B::format(
				'Set status: [{enable}] [{disable}]',
				enable: B::cmd("config cmd {$cmd} enable {$permSet}", 'enabled'),
				disable: B::cmd("config cmd {$cmd} disable {$permSet}", 'disabled'),
			),
			B::format('Set access level: {links}', links: $this->accessLevelLinks("config cmd {$cmd} admin {$permSet}")),
		]);
	}

	/**
	 * Information and controls for the subcommands of $cmd, one section each
	 *
	 * @return list<Content>
	 */
	private function getSubCommandInfo(string $cmd, string $permSet): array {
		$commands = $this->db->table(CmdCfg::getTable())
			->where('dependson', $cmd)
			->where('cmdevent', 'subcmd')
			->asObj(CmdCfg::class);
		$permissions = $this->db->table(CmdPermission::getTable())
			->where('permission_set', $permSet)
			->whereIn('cmd', $commands->pluckStrings('cmd')->toList())
			->asObj(CmdPermission::class)
			->groupBy('cmd');
		$commands->each(static function (CmdCfg $row) use ($permissions): void {
			$tmp = $permissions->get($row->cmd, new \Nadybot\Core\Collection())
				->keyByString('permission_set');
			$row->permissions = $tmp->toArray();
		});

		$sections = [];
		foreach ($commands as $command) {
			$perms = $command->permissions[$permSet] ?? null;
			if (!isset($perms)) {
				continue;
			}
			$fields = B::dl();
			if ($command->description !== '') {
				$fields->addField('Description', $command->description);
			}
			$fields->addField('Current Status', B::format(
				'{status} (Access: {al})',
				status: $perms->enabled ? B::on('Enabled') : B::off('Disabled'),
				al: $perms->access_level->displayNameUC(),
			));
			$sections []= B::section("{$command->cmd} ({$permSet})")->add(
				$fields,
				self::lines([
					B::format(
						'Set status: [{enable}] [{disable}]',
						enable: B::cmd("config subcmd {$command->cmd} enable {$permSet}", 'enabled'),
						disable: B::cmd("config subcmd {$command->cmd} disable {$permSet}", 'disabled'),
					),
					B::format(
						'Set access level: {links}',
						links: $this->accessLevelLinks("config subcmd {$command->cmd} admin {$permSet}"),
					),
				]),
			);
		}
		return $sections;
	}

	/** Links to set every access level, by appending its name to $command */
	private function accessLevelLinks(string $command): InlineContent {
		$showRaidAL = $this->showRaidAL();
		$links = [];
		foreach (AccessLevel::cases() as $accessLevel) {
			if ($accessLevel === AccessLevel::None) {
				continue;
			}
			if ($accessLevel->isRaidAL() && !$showRaidAL) {
				continue;
			}
			$links []= B::cmd("{$command} {$accessLevel->value}", $accessLevel->displayNameUC());
		}
		return B::join($links, separator: '  ');
	}

	/** A setting with its value and a link to change it */
	private function renderSetting(SettingHandler $row, CmdContext $context): InlineContent {
		$alToChange = $row->getData()->access_level ?? AccessLevel::Superadmin;
		$canChangeSetting = $this->accessManager->checkAccess($context->char->name, $alToChange);
		return B::format(
			'{description}{modify}: {value}',
			description: B::join(explode("\n", $row->getData()->description ?? ''), separator: B::br()),
			modify: ($row->isEditable() && $canChangeSetting)
				? B::format(' [{link}]', link: $row->getModifyLink())
				: null,
			value: $row->canViewValue($context)
				? $row->displayValue($context->char->name)
				: B::strong('*********'),
		);
	}

	/**
	 * The commands and subcommands of a module, with their status and links to change it
	 *
	 * @param iterable<CmdCfg> $data
	 */
	private function renderCommands(iterable $data): ListBuilder {
		$permissionSets = $this->commandManager->getPermissionSets()->keyByString('name');
		$list = B::ul();
		foreach ($data as $row) {
			$type = ($row->cmdevent === 'subcmd') ? 'subcmd' : 'cmd';
			$enabled = array_column($row->permissions, 'enabled');
			$statusLinks = [];
			if (in_array(false, $enabled, true)) {
				$statusLinks []= B::format('[{link}]', link: B::cmd("config {$type} {$row->cmd} enable all", 'enable'));
			}
			if (in_array(true, $enabled, true)) {
				$statusLinks []= B::format('[{link}]', link: B::cmd("config {$type} {$row->cmd} disable all", 'disable'));
			}
			$status = [];
			foreach ($permissionSets as $set) {
				if (!isset($row->permissions[$set->name])) {
					$status []= '_';
				} elseif ($row->permissions[$set->name]->enabled) {
					$status []= B::on(strtoupper($set->letter));
				} else {
					$status []= B::off(strtoupper($set->letter));
				}
			}
			$list->addItem(B::format(
				'{name} ({status}): {links}{description}',
				name: ($type === 'cmd')
					? B::cmd("config cmd {$row->cmd}", $row->cmd)
					: B::format('<i>{sub}</i>', sub: $row->cmd),
				status: B::join($status, separator: '|'),
				links: B::join($statusLinks, separator: ' '),
				description: ($row->description !== '') ? " - ({$row->description})" : null,
			));
		}
		return $list;
	}

	/**
	 * Lines of inline content, one paragraph
	 *
	 * @param list<InlineContent> $lines
	 */
	private static function lines(array $lines): Content {
		return B::p(B::join($lines, separator: B::br()));
	}

	/** "enabled" or "disabled", in their colours */
	private static function status(bool $enabled): InlineContent {
		return $enabled ? B::on('enabled') : B::off('disabled');
	}

	/** " in permission set X", or nothing for all permission sets */
	private static function inPermissionSet(string $permissionSet, string $preposition='in'): ?InlineContent {
		if ($permissionSet === 'all') {
			return null;
		}
		return B::format(' {preposition} permission set <strong>{set}</strong>', preposition: $preposition, set: $permissionSet);
	}

	private static function noSuchPermissionSet(string $permissionSet): Content {
		return B::formatError('No such permission set <kbd>{set}</kbd>.', set: $permissionSet);
	}

	private static function noSuchSetting(string $setting): Content {
		return B::formatError('No setting <kbd>{setting}</kbd> found.', setting: $setting);
	}
}
