<?php declare(strict_types=1);

namespace Nadybot\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	EventManager,
	Markup,
	ModuleInstance,
	Nadybot,
	SettingHandlers\ColorSettingHandler,
	Types\AccessLevel,
};
use Nadybot\Core\Markup\Widgets\Frame;
use Nadybot\Modules\GUILD_MODULE\GuildController;

/**
 * @author Legendadv (RK2)
 * @author Derroylo (RK2)
 * @author Marebone (RK2)
 *
 * The ChatSayController class allows users to send messages to either org
 * channel or to private (guest) channel.
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'say',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Sends message to org chat or private chat',
	),
	NCA\DefineCommand(
		command: 'tell',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Repeats a message 3 times',
	),
	NCA\DefineCommand(
		command: 'cmd',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Creates a highly visible message',
	),
]
class ChatSayController extends ModuleInstance {
	/** The color that !cmd wraps the message in */
	#[NCA\Setting\Color]
	public string $bcmCmdColor = '#FF0000';

	/** The color that !tell wraps the message in */
	#[NCA\Setting\Color]
	public string $bcmTellColor = '#FFFF00';
	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private ChatLeaderController $chatLeaderController;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private GuildController $guildController;

	/** Have the bot say something in the org channel */
	#[NCA\HandlesCommand('say')]
	public function sayOrgCommand(CmdContext $context, #[NCA\Parameter\Str('org')] string $channel, string $message): void {
		if (!$this->guildController->isGuildBot()) {
			$context->reply(B::error('You can only use this command on a bot in a guild.'));
			return;
		}
		if ($this->chatBot->guildChannelStatus === false) {
			$context->reply(B::error('The bot is currently muted on the org channel.'));
			return;
		}
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->chatBot->sendGuild(B::text("{$context->char->name}: ", $this->typed($message)));
		$event = new SayEvent(
			player: $context->char->name,
			message: $message
		);
		$this->eventManager->dispatch($event);
	}

	/** Have the bot say something in the private channel */
	#[NCA\HandlesCommand('say')]
	public function sayPrivCommand(CmdContext $context, #[NCA\Parameter\Str('priv')] string $channel, string $message): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$this->chatBot->sendPrivate(B::text("{$context->char->name}: ", $this->typed($message)));
		$event = new SayEvent(
			player: $context->char->name,
			message: $message,
		);
		$this->eventManager->dispatch($event);
	}

	/** Show a highly visible message */
	#[NCA\HandlesCommand('cmd')]
	#[NCA\Help\Group('cmd')]
	public function cmdCommand(CmdContext $context, string $message): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$msg = B::text(
			B::br(),
			B::widget(
				new Frame(42),
				B::color(ColorSettingHandler::hexOf($this->bcmCmdColor) ?? '#FF0000', $this->typed($message)),
			),
		);

		if ($context->isDM()) {
			$this->chatBot->sendGuild($msg, true);
			$this->chatBot->sendPrivate($msg, true);
		} else {
			$context->reply($msg);
		}
		$event = new CmdEvent(
			player: $context->char->name,
			message: $message,
		);
		$this->eventManager->dispatch($event);
	}

	/** Repeat a message 3 times */
	#[NCA\HandlesCommand('tell')]
	#[NCA\Help\Group('cmd')]
	public function tellCommand(CmdContext $context, string $message): void {
		if (!$this->chatLeaderController->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}

		$message = B::color(ColorSettingHandler::hexOf($this->bcmTellColor) ?? '#FFFF00', $this->typed($message));
		for ($i = 0; $i < 3; $i++) {
			if ($context->isDM()) {
				$this->chatBot->sendGuild($message, true);
				$this->chatBot->sendPrivate($message, true);
			} else {
				$context->reply($message);
			}
		}
	}

	/** A message as the raid leader typed it, with item links they pasted */
	private function typed(string $message): InlineContent {
		return $this->markup->inlineBbml($message) ?? B::text(strip_tags($message));
	}
}
