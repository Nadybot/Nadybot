<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

use AO\Markup\Build as B;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	CommandManager,
	ModuleInstance,
	Nadybot,
	ParamClass\PCharacter,
	Routing\Character,
	Types\AccessLevel,
};
use Nadybot\Core\ParamClass\PCommandLine;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'runas',
		accessLevel: AccessLevel::Superadmin,
		description: 'Execute a command as another character',
	)
]
class RunAsController extends ModuleInstance {
	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private Nadybot $chatBot;

	/** Run a command as another character */
	#[NCA\HandlesCommand('runas')]
	public function runasCommand(CmdContext $context, PCharacter $character, PCommandLine $command): void {
		$context->message = $command();
		$uid = $this->chatBot->getUid($character());
		if (!isset($uid)) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $character()));
			return;
		}
		if (!$this->accessManager->checkAccess($context->char->name, AccessLevel::Superadmin)
			&& $this->accessManager->compareCharacterAccessLevels($context->char->name, $character()) <= 0
		) {
			$context->reply(B::formatError(
				'Access level not sufficient to run commands as <strong>{name}</strong>.',
				name: $character(),
			));
			return;
		}
		$context->char = new Character($character(), $uid);
		$this->commandManager->syncProcessCmd($context);
	}
}
