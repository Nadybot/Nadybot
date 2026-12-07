<?php declare(strict_types=1);

namespace Nadybot\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Utils;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	EventManager,
	Events\LeaveMyPrivEvent,
	Events\MyPrivateChannelMsgEvent,
	ModuleInstance,
	Nadybot,
	ParamClass\PCharacter,
	SettingManager,
	Types\AccessLevel,
	Types\AccessLevelProvider,
	Types\SettingMode,
};
use Nadybot\Core\Markup;
use Nadybot\Core\Types\TemplateFormat;

#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'leader',
		accessLevel: AccessLevel::Guest,
		description: 'Become the Leader of the raid',
	),
	NCA\DefineCommand(
		command: ChatLeaderController::CMD_LEADER_SET,
		accessLevel: AccessLevel::RaidLeader,
		description: 'Sets a specific Leader',
	),
	NCA\DefineCommand(
		command: 'leaderecho',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Set if the text of the leader will be repeated',
	),
]
class ChatLeaderController extends ModuleInstance implements AccessLevelProvider {
	public const string CMD_LEADER_SET = 'leader set leader';

	/** Repeat the text of the leader */
	#[NCA\Setting\Boolean(mode: SettingMode::NoEdit)]
	public bool $leaderecho = true;

	/** Message format for leader echo */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		exampleValues: [
			'message' => 'Example message',
		],
		options: [
			'<yellow>{message}</yellow>',
			"<yellow>------------------------------------------</yellow>\n".
			"<red>{message}</red>\n".
			'<yellow>------------------------------------------</yellow>',
		]
	)]
	public string $leaderEchoFormat = '<yellow>{message}</yellow>';

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private EventManager $eventManager;

	/** Name of the leader character. */
	private ?string $leader = null;

	#[NCA\Setup]
	public function setup(): void {
		$this->accessManager->registerProvider($this);
	}

	public function getSingleAccessLevel(string $sender): ?AccessLevel {
		if ($this->getLeader() === $sender) {
			return AccessLevel::RaidLeader;
		}
		return null;
	}

	/** Sets the leader of the raid, granting special access */
	#[NCA\HandlesCommand('leader')]
	public function leaderCommand(CmdContext $context): void {
		if ($this->leader === $context->char->name) {
			$this->leader = null;
			$this->chatBot->sendPrivate(B::text('Raid Leader cleared.'));
			$event = new LeaderClearEvent(player: $context->char->name);
			$this->eventManager->dispatch($event);
			return;
		}

		$msg = $this->setLeader($context->char->name, $context->char->name);
		if ($msg !== null) {
			$context->reply($msg);
		}
	}

	/** Set someone to be raid leader */
	#[NCA\HandlesCommand(self::CMD_LEADER_SET)]
	public function leaderSetCommand(CmdContext $context, PCharacter $newLeader): void {
		$msg = $this->setLeader($newLeader(), $context->char->name);
		if ($msg !== null) {
			$context->reply($msg);
		}
	}

	public function setLeader(string $name, string $sender): ?Content {
		$name = Utils::normalizeCharacter($name);
		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			return B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name);
		}
		if (!$this->chatBot->inChatlist($name)) {
			return B::formatError('Character <kbd>{name}</kbd> is not in the private channel.', name: $name);
		}
		if (isset($this->leader)
			&& $sender !== $this->leader
			&& $this->accessManager->compareCharacterAccessLevels($sender, $this->leader) <= 0) {
			return B::formatError('You cannot take Raid Leader from <strong>{leader}</strong>.', leader: $this->leader);
		}
		$this->leader = $name;
		$this->chatBot->sendPrivate($this->getLeaderStatusText());
		$event = new LeaderSetEvent(player: $name);
		$this->eventManager->dispatch($event);
		return null;
	}

	/** Enable or disable leader echoing in the private channel */
	#[NCA\HandlesCommand('leaderecho')]
	public function leaderEchoOnCommand(CmdContext $context, bool $on): void {
		if (!$this->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		$this->settingManager->save('leaderecho', $on ? '1' : '0');
		$this->chatBot->sendPrivate(B::text('Leader echo has been ', $this->getEchoStatusText()));
	}

	/** Shows the current echoing state */
	#[NCA\HandlesCommand('leaderecho')]
	public function leaderEchoCommand(CmdContext $context): void {
		if (!$this->checkLeaderAccess($context->char->name)) {
			$context->reply(B::error('You must be Raid Leader to use this command.'));
			return;
		}
		$this->chatBot->sendPrivate(B::text('Leader echo is currently ', $this->getEchoStatusText()));
	}

	/** Repeats what the leader says in the color of leaderecho_color setting */
	#[NCA\HandlesEvent]
	public function privEvent(MyPrivateChannelMsgEvent $eventObj): void {
		if (!$this->leaderecho
			|| $this->leader !== $eventObj->sender
			|| $eventObj->message[0] === $this->settingManager->get('symbol')) {
			return;
		}
		// The message comes from the game, so it is imported like other external messages
		$message = $this->markup->inlineBbml($eventObj->message) ?? B::text(strip_tags($eventObj->message));
		$this->chatBot->sendPrivate($this->markup->renderTemplate($this->leaderEchoFormat, TemplateFormat::AoXml, ['message' => $message]));
	}

	/** Removes leader when the leader leaves the channel */
	#[NCA\HandlesEvent]
	public function leavePrivEvent(LeaveMyPrivEvent $eventObj): void {
		if ($this->leader !== $eventObj->sender) {
			return;
		}
		$this->leader = null;
		$this->chatBot->sendPrivate(B::text('Raid Leader cleared.'));
	}

	public function getLeader(): ?string {
		return $this->leader;
	}

	public function checkLeaderAccess(string $sender): bool {
		if (!isset($this->leader) || !strlen($this->leader)) {
			return true;
		} elseif ($this->leader === $sender) {
			return true;
		}
		return $this->accessManager->checkAccess($sender, AccessLevel::Mod);
	}

	/** Returns echo's status message based on 'leaderecho' setting. */
	private function getEchoStatusText(): InlineContent {
		return $this->leaderecho ? B::on('Enabled') : B::off('Disabled');
	}

	/** Returns current leader and echo's current status. */
	private function getLeaderStatusText(): InlineContent {
		$cmd = $this->leaderecho ? 'off' : 'on';
		return B::text(
			"{$this->leader} is now Raid Leader. Leader echo is currently ",
			$this->getEchoStatusText(),
			'. You can change it with ',
			B::symbol(),
			"leaderecho {$cmd}",
		);
	}
}
