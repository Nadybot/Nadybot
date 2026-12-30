<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Regexp,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	CmdContext,
	CommandAlias,
	CommandManager,
	DBSchema\CmdAlias,
	ModuleInstance,
	Types\AccessLevel,
	Types\Status,
};
use Nadybot\Core\CommandText;
use Nadybot\Core\ParamClass\PCommandLine;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'alias',
		accessLevel: AccessLevel::Mod,
		description: 'Manage command aliases',
		defaultStatus: Status::Enabled
	)
]
class AliasController extends ModuleInstance {
	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Inject]
	private CommandManager $commandManager;

	/** Add a new alias with spaces for a command */
	#[NCA\HandlesCommand('alias')]
	public function aliasAddCommand1(
		CmdContext $context,
		#[Str('add')] string $action,
		#[Regexp('"[a-z 0-9]+"', example: '&lt;"alias with spaces"&gt;')] string $alias,
		PCommandLine $command
	): void {
		$this->aliasAddCommand($context, substr($alias, 1, -1), $command);
	}

	/** Add a new alias with spaces for a command */
	#[NCA\HandlesCommand('alias')]
	#[NCA\Help\Example(
		command: "alias add 'raid shutdown' macro cmd That is all for today folks!|raid stop|kickall",
	)]
	public function aliasAddCommand2(
		CmdContext $context,
		#[Str('add')] string $action,
		#[Regexp("'[a-z 0-9]+'", example: "&lt;'alias with spaces'&gt;")] string $alias,
		PCommandLine $command
	): void {
		$this->aliasAddCommand($context, substr($alias, 1, -1), $command);
	}

	/**
	 * Add a new alias for a command
	 *
	 * You can refer to the parameters of your command with a numeric placeholder {1} to whatever
	 * you want to go. The alias will throw an error, though, when you do not give enough
	 * arguments to the alias. If an alias defines a placeholder {4}, then you have to give
	 * at least 4 parameters. The highest parameter will always get all remaining parameters
	 * given to the alias and you can define default values like {3:Default value} if the
	 * parameter is not given. The placeholder {0} always contains all arguments as one.
	 */
	#[NCA\HandlesCommand('alias')]
	#[NCA\Help\Example(
		command: 'alias add o online',
		description: 'Lets you use <symbol>o instead of <symbol>online'
	)]
	#[NCA\Help\Example(
		command: 'alias add orgwins victory org Nadybot Testers',
		description: 'Lets you use <syntax>orgwins</syntax> instead of '.
			'<syntax>victory org Nadybot Testers</syntax> '.
			'to see recent tower victories of your org'
	)]
	#[NCA\Help\Example(
		command: 'alias add c cmd !!! {0} !!!',
		description: 'Encapsulate your commands into exclamation marks'
	)]
	#[NCA\Help\Example(
		command: 'alias add c cmd !!! {0:Party on guys} !!!',
		description: 'Same, but with a default text'
	)]
	public function aliasAddCommand3(
		CmdContext $context,
		#[Str('add')] string $action,
		#[WordStr] string $alias,
		PCommandLine $command
	): void {
		$this->aliasAddCommand($context, $alias, $command);
	}

	public function aliasAddCommand(CmdContext $context, string $alias, PCommandLine $cmd): void {
		$alias = strtolower($alias);

		$aliasObj = new CmdAlias(
			module: '',
			cmd: $cmd(),
			alias: $alias,
			status: Status::Enabled,
		);

		$command = $this->commandManager->get($alias);
		$enabled = false;
		if (isset($command)) {
			foreach ($command->permissions as $permission) {
				if ($permission->enabled) {
					$enabled = true;
					break;
				}
			}
		}
		$row = $this->commandAlias->get($alias);
		if ($enabled) {
			$context->reply(B::formatError(
				'Cannot add alias <strong>{alias}</strong> since there is already an active command with that name.',
				alias: $alias,
			));
			return;
		}
		if ($row !== null && $row->status !== Status::Disabled && $row->cmd !== $cmd()) {
			$context->reply(B::formatError(
				'Cannot add alias <strong>{alias}</strong> since an alias with that name already exists.',
				alias: $alias,
			));
			return;
		}
		if ($row === null) {
			$this->commandAlias->add($aliasObj);
		} else {
			$this->commandAlias->update($aliasObj);
		}
		$this->commandAlias->activate($cmd(), $alias);
		$context->reply(B::formatSuccess(
			'Alias <strong>{alias}</strong> for command <strong>{cmd}</strong> added successfully.',
			alias: $alias,
			cmd: (string)$cmd,
		));
	}

	/** List all currently defined aliases */
	#[NCA\HandlesCommand('alias')]
	public function aliasListCommand(CmdContext $context, #[Str('list')] string $action): void {
		$window = B::window('Alias List');

		/** @var array<string,list<CmdAlias>> */
		$grouped = [];
		foreach ($this->commandAlias->getEnabledAliases() as $alias) {
			$key = explode(' ', $alias->cmd)[0];
			if (!isset($grouped[$key])) {
				$grouped[$key] = [];
			}
			$grouped[$key] []= $alias;
		}
		ksort($grouped);
		foreach ($grouped as $key => $aliases) {
			$list = B::ul();
			foreach ($aliases as $alias) {
				$removeLink = B::cmd("alias rem {$alias->alias}", 'Remove');
				if ($alias->cmd === $key) {
					$list->addItem(B::format('{alias} [{remove}]', alias: $alias->alias, remove: $removeLink));
				} else {
					$list->addItem(B::format(
						'<strong>{args}</strong>: {alias} [{remove}]',
						args: CommandText::toPlain(implode(' ', array_slice(explode(' ', $alias->cmd), 1))),
						alias: $alias->alias,
						remove: $removeLink,
					));
				}
			}
			$window->add(B::section($key)->add($list));
		}

		$context->reply($window->asDocument());
	}

	/** Remove a command alias */
	#[NCA\HandlesCommand('alias')]
	public function aliasRemCommand(CmdContext $context, #[Remove] string $rem, string $alias): void {
		$alias = strtolower($alias);

		$row = $this->commandAlias->get($alias);
		if ($row === null || $row->status === Status::Disabled) {
			$context->reply(B::formatError('Could not find alias <kbd>{alias}</kbd>.', alias: $alias));
			return;
		}
		$row->status = Status::Disabled;
		$this->commandAlias->update($row);
		$this->commandAlias->deactivate($alias);

		$context->reply(B::formatSuccess('Alias <strong>{alias}</strong> removed successfully.', alias: $alias));
	}
}
