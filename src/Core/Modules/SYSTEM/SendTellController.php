<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

use AO\Markup\Build as B;
use AO\SendPriority;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	LoggerWrapper,
	ModuleInstance,
	Nadybot,
	ParamClass\PCharacter,
	Types\AccessLevel,
};
use Nadybot\Core\ParamClass\PCommandLine;
use Psr\Log\LoggerInterface;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'sendtell',
		accessLevel: AccessLevel::Superadmin,
		description: 'Send a tell to another character from the bot',
	)
]
class SendTellController extends ModuleInstance {
	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Nadybot $chatBot;

	/** Have the bot send a tell to a character */
	#[NCA\HandlesCommand('sendtell')]
	public function sendtellCommand(CmdContext $context, PCharacter $character, PCommandLine $message): void {
		$uid = $this->chatBot->getUid($character());
		if (!isset($uid)) {
			$context->reply(B::formatError('The character <kbd>{name}</kbd> does not exist.', name: $character()));
			return;
		}
		if ($this->logger instanceof LoggerWrapper) {
			$this->logger->logChat('Out. Msg.', $character(), $message());
		}
		$this->chatBot->sendRawTell($uid, $message(), SendPriority::Medium);
		$context->reply(B::formatSuccess('Message has been sent to <strong>{name}</strong>.', name: $character()));
	}
}
