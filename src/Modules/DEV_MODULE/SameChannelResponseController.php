<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	CommandManager,
	Config\BotConfig,
	Markup,
	ModuleInstance,
	SettingManager,
	Types\AccessLevel,
};
use Nadybot\Core\ParamClass\PCommandLine;

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'demo',
		accessLevel: AccessLevel::Guest,
		description: 'Execute a command so that links will execute in the same channel',
	)
]
class SameChannelResponseController extends ModuleInstance {
	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private SettingManager $settingManager;

	/**
	 * Run a command and have the bot create all links so they open in the same source
	 * where the '<symbol>demo'-command was run. Only works in orgchat and private channels
	 */
	#[NCA\HandlesCommand('demo')]
	public function demoCommand(CmdContext $context, PCommandLine $commandString): void {
		if (!isset($context->source) || !isset($context->sendto)) {
			return;
		}
		$context->sendto = new DemoResponseCommandReply(
			$context->sendto,
			new DemoLinks(
				$context->source,
				$this->config->main->character,
				$this->settingManager->getString('symbol') ?? '!',
			),
			$this->markup,
		);
		$context->message = $commandString();
		$this->commandManager->syncProcessCmd($context);
	}
}
