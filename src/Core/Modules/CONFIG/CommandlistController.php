<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	Collection,
	CommandManager,
	DBSchema\CmdCfg,
	ModuleInstance,
	Types\AccessLevel,
	Types\Status,
};

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'cmdlist',
		accessLevel: AccessLevel::Guild,
		description: 'Shows a list of all commands on the bot',
		defaultStatus: Status::Enabled,
	)
]
class CommandlistController extends ModuleInstance {
	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private CommandManager $commandManager;

	/** Show a list of all commands, optionally only for the given access level */
	#[NCA\HandlesCommand('cmdlist')]
	public function cmdlistCommand(CmdContext $context, ?string $accessLevel): void {
		$cmds = $this->commandManager->getAll(true);
		if (isset($accessLevel)) {
			$alEnum = AccessLevel::tryFromName($accessLevel);
			if (!isset($alEnum)) {
				$context->reply(B::error(B::format('Unknown access level <kbd>{al}</kbd>.', al: $accessLevel)));
				return;
			}
			$cmds = $cmds->filter(static function (CmdCfg $cmd) use ($alEnum): bool {
				$cmd->permissions = (new Collection($cmd->permissions))->where('access_level', $alEnum)
					->toArray();
				return count($cmd->permissions) > 0;
			});
		}
		$cmds = $cmds->sortBy('cmd');
		if ($cmds->isEmpty()) {
			$msg = 'No commands were found.';
			$context->reply($msg);
			return;
		}
		$sets = $this->commandManager->getPermissionSets();
		$isMod = $this->accessManager->checkAccess($context->char->name, AccessLevel::Mod);
		$lines = [];
		foreach ($cmds as $cmd) {
			$perms = new Collection($cmd->permissions);
			$numEnabled = $perms->where('enabled', true)->count();
			$numDisabled = $perms->where('enabled', false)->count();

			$links = null;
			if ($isMod) {
				$links = B::format(
					'[{rights}] {on} {off} ',
					rights: B::cmd("config cmd {$cmd->cmd}", 'rights'),
					on: self::toggleLink("config cmd {$cmd->cmd} enable all", 'on', $numDisabled > 0),
					off: self::toggleLink("config cmd {$cmd->cmd} disable all", 'off', $numEnabled > 0),
				);
			}
			$status = [];
			foreach ($sets as $set) {
				if (!isset($cmd->permissions[$set->name])) {
					$status []= '_';
				} elseif ($cmd->permissions[$set->name]->enabled) {
					$status []= B::on($set->letter);
				} else {
					$status []= B::off($set->letter);
				}
			}

			$lines []= B::format(
				'{links}[{status}] <strong>{cmd}</strong>: {description}',
				links: $links,
				status: B::join($status, separator: '|'),
				cmd: $cmd->cmd,
				description: $cmd->description,
			);
		}

		$context->reply(
			B::window('Command List (' . $cmds->count() . ')')
				->add(B::p(B::join($lines, separator: B::br())))
				->asDocument()
		);
	}

	/**
	 * A link "[label]" to $command, or the same, invisible, if it is not available
	 *
	 * Both have the same width, so the columns stay aligned.
	 */
	public static function toggleLink(string $command, string $label, bool $available): InlineContent {
		if (!$available) {
			return B::cmd($command, "[{$label}]", unavailable: true);
		}
		return B::format('[{link}]', link: B::cmd($command, $label));
	}
}
