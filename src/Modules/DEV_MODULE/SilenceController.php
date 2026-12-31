<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandManager,
	DB,
	DBSchema\CmdCfg,
	Events\ConnectEvent,
	ModuleInstance,
	Types\AccessLevel,
};
use Psr\Log\LoggerInterface;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'silence',
		accessLevel: AccessLevel::Mod,
		description: 'Silence commands in a particular permission set',
	),
	NCA\DefineCommand(
		command: 'unsilence',
		accessLevel: AccessLevel::Mod,
		description: 'Unsilence commands in a particular permission set',
	)
]
class SilenceController extends ModuleInstance {
	public const string NULL_COMMAND_HANDLER = 'SilenceController.nullCommand';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private CommandManager $commandManager;

	/** Get a list of all commands that have been silenced */
	#[NCA\HandlesCommand('silence')]
	public function silenceCommand(CmdContext $context): void {
		$data = $this->db->table(SilenceCmd::getTable())
			->orderBy('cmd')
			->orderBy('channel')
			->asObj(SilenceCmd::class);
		if ($data->count() === 0) {
			$context->reply('No commands have been silenced.');
			return;
		}
		$list = B::ul();
		foreach ($data as $row) {
			$list->add(B::li(B::text(
				B::strong($row->cmd),
				" ({$row->channel}) - ",
				B::cmd("unsilence {$row->cmd} {$row->channel}", 'Unsilence'),
			)));
		}
		$context->reply(B::window('Silenced Commands')->add($list)->asDocument());
	}

	/** Silence a command for a specific permission set */
	#[NCA\HandlesCommand('silence')]
	public function silenceAddCommand(
		CmdContext $context,
		string $command,
		#[NCA\Parameter\WordStr] string $permissionSet
	): void {
		$command = strtolower($command);
		$permissionSet = strtolower($permissionSet);

		$success = false;
		$cmdCfg = $this->commandManager->get($command);
		if (!isset($cmdCfg) || !isset($cmdCfg->permissions[$permissionSet]) || !$cmdCfg->permissions[$permissionSet]->enabled) {
			$format = 'Could not find command <kbd>{command}</kbd> for channel <kbd>{channel}</kbd>.';
		} elseif ($this->isSilencedCommand($cmdCfg, $permissionSet)) {
			$format = 'Command <strong>{command}</strong> for channel <strong>{channel}</strong> has already been silenced.';
		} else {
			$this->addSilencedCommand($cmdCfg, $permissionSet);
			$success = true;
			$format = 'Command <strong>{command}</strong> for channel <strong>{channel}</strong> has been silenced.';
		}
		$context->reply($success
			? B::formatSuccess($format, command: $command, channel: $permissionSet)
			: B::formatError($format, command: $command, channel: $permissionSet));
	}

	/** Un-silence a command for a specific permission set */
	#[NCA\HandlesCommand('unsilence')]
	public function unsilenceAddCommand(
		CmdContext $context,
		string $command,
		#[NCA\Parameter\WordStr] string $permissionSet
	): void {
		$command = strtolower($command);
		$permissionSet = strtolower($permissionSet);

		$success = false;
		$cmdCfg = $this->commandManager->get($command);
		if (!isset($cmdCfg) || !isset($cmdCfg->permissions[$permissionSet]) || !$cmdCfg->permissions[$permissionSet]->enabled) {
			$format = 'Could not find command <kbd>{command}</kbd> for channel <kbd>{channel}</kbd>.';
		} elseif (!$this->isSilencedCommand($cmdCfg, $permissionSet)) {
			$format = 'Command <strong>{command}</strong> for channel <strong>{channel}</strong> has not been silenced.';
		} else {
			$this->removeSilencedCommand($cmdCfg, $permissionSet);
			$success = true;
			$format = 'Command <strong>{command}</strong> for channel <strong>{channel}</strong> has been unsilenced.';
		}
		$context->reply($success
			? B::formatSuccess($format, command: $command, channel: $permissionSet)
			: B::formatError($format, command: $command, channel: $permissionSet));
	}

	public function nullCommand(CmdContext $context): void {
		$this->logger->info("Silencing command '{command}' for permission set '{permission_set}'", [
			'command' => $context->message,
			'permission_set' => $context->permissionSet ?? '<all>',
		]);
	}

	public function addSilencedCommand(CmdCfg $row, string $channel): void {
		$this->commandManager->activate($channel, self::NULL_COMMAND_HANDLER, $row->cmd, AccessLevel::All);
		$this->db->insert(new SilenceCmd(
			cmd: $row->cmd,
			channel: $channel,
		));
	}

	public function isSilencedCommand(CmdCfg $row, string $channel): bool {
		return $this->db->table(SilenceCmd::getTable())
			->where('cmd', $row->cmd)
			->where('channel', $channel)
			->exists();
	}

	public function removeSilencedCommand(CmdCfg $row, string $channel): void {
		$this->commandManager->activate($channel, $row->file, $row->cmd, $row->permissions[$channel]->access_level);
		$this->db->table(SilenceCmd::getTable())
			->where('cmd', $row->cmd)
			->where('channel', $channel)
			->delete();
	}

	/** Overwrite command handlers for silenced commands */
	#[NCA\HandlesEvent]
	public function overwriteCommandHandlersEvent(ConnectEvent $eventObj): void {
		$this->db->table(SilenceCmd::getTable())
			->asObj(SilenceCmd::class)
			->each(function (SilenceCmd $row): void {
				$this->commandManager->activate($row->channel, self::NULL_COMMAND_HANDLER, $row->cmd, AccessLevel::All);
			});
	}
}
