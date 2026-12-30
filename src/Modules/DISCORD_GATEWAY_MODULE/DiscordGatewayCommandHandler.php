<?php declare(strict_types=1);

namespace Nadybot\Modules\DISCORD_GATEWAY_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	CommandManager,
	DB,
	ModuleInstance,
	Modules\BAN\BanController,
	Modules\DISCORD\DiscordAPIClient,
	Nadybot,
	ParamClass\PCharacter,
	Registry,
	Routing\Source,
	Safe,
	Types\AccessLevel,
	Types\AccessLevelProvider,
};
use Nadybot\Core\CommandText;

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'extauth',
		accessLevel: AccessLevel::All,
		description: 'Link an AO account with a Discord user',
	)
]
class DiscordGatewayCommandHandler extends ModuleInstance implements AccessLevelProvider {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private BanController $banController;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private DiscordAPIClient $discordAPIClient;

	#[NCA\Inject]
	private DiscordGatewayController $discordGatewayController;

	#[NCA\Setup]
	public function setup(): void {
		$this->accessManager->registerProvider($this);
		$this->commandManager->registerSource(Source::DISCORD_MSG . '(*)');
		$this->commandManager->registerSource(Source::DISCORD_PRIV . '(*)');
	}

	public function getSingleAccessLevel(string $sender): ?AccessLevel {
		if (!ctype_digit($sender)) {
			return null;
		}
		$guilds = $this->discordGatewayController->getGuilds();
		foreach ($guilds as $guild) {
			foreach ($guild->members as $member) {
				if (!isset($member->user)) {
					continue;
				}
				if ($member->user->id === $sender) {
					return AccessLevel::Guest;
				}
			}
		}
		return null;
	}

	public function getNameForDiscordId(string $discordId): ?string {
		return $this->db->table(DiscordMapping::getTable())
			->where('discord_id', $discordId)
			->whereNotNull('confirmed')
			->firstObj(DiscordMapping::class)
			?->name;
	}

	/** Accept to be linked with a Discord account */
	#[NCA\Untestable]
	#[NCA\HandlesCommand('extauth')]
	public function extAuthAccept(CmdContext $context, #[Str('accept')] string $action, string $uid): void {
		if (!$context->isDM()) {
			return;
		}
		$uid = strtoupper($uid);

		$data = $this->db->table(DiscordMapping::getTable())
			->where('name', $uid)
			->whereNotNull('confirmed')
			->firstObj(DiscordMapping::class);
		if ($data !== null) {
			$context->reply(B::formatError('You have already linked your account with <strong>{id}</strong>.', id: $data->discord_id));
			return;
		}

		$data = $this->db->table(DiscordMapping::getTable())
			->where('name', $context->char->name)
			->where('token', $uid)
			->firstObj(DiscordMapping::class);
		if ($data === null) {
			$context->reply(B::formatError('There is currently no request to link with this token.'));
			return;
		}
		$this->db->table(DiscordMapping::getTable())
			->where('name', $context->char->name)
			->where('token', $uid)
			->update([
				'confirmed' => time(),
				'token' => null,
			]);
		$guilds = $this->discordGatewayController->getGuilds();
		$guild = $guilds[array_keys($guilds)[0]] ?? null;
		if (isset($guild)) {
			$this->discordGatewayController->handleAccountLinking($guild->id, $data->discord_id, $context->char->name);
		}
		$context->reply(B::formatSuccess('You have linked your accounts successfully.'));
	}

	/** Reject to be linked with a Discord account */
	#[NCA\Untestable]
	#[NCA\HandlesCommand('extauth')]
	public function extAuthRejectCommand(CmdContext $context, #[Str('reject')] string $action, string $uid): void {
		if (!$context->isDM()) {
			return;
		}
		$uid = strtoupper($uid);
		$this->db->table(DiscordMapping::getTable())
			->where('token', $uid)
			->where('name', $context->char->name)
			->delete();
		$context->reply(B::formatSuccess('The request has been rejected.'));
	}

	/**
	 * Request to be linked with an AO character &lt;char&gt;
	 *
	 * Follow the instructions you received on your AO character
	 */
	#[NCA\HandlesCommand('extauth')]
	#[NCA\Help\Epilogue(
		'<h2>Be careful:</h2>'.
		"Linking your Discord user with an AO character effectively\n".
		'gives the Discord user the same rights!'
	)]
	public function extAuthCommand(
		CmdContext $context,
		#[Str('request')] string $action,
		PCharacter $char
	): void {
		$discordUserId = $context->char->name;
		if (($authedAs = $this->getNameForDiscordId($discordUserId)) !== null) {
			$context->reply(B::formatError('You are already linked to <strong>{name}</strong>.', name: $authedAs));
			return;
		}
		$name = $char();

		$uid = $this->chatBot->getUid($name);
		if (!isset($uid)) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> does not exist.', name: $name));
			return;
		}

		$data = $this->db->table(DiscordMapping::getTable())
			->where('name', $name)
			->whereNotNull('confirmed')
			->firstObj(DiscordMapping::class);
		if ($data !== null) {
			$context->reply(B::formatError('<kbd>{name}</kbd> is already linked with a different Discord user.', name: $name));
			return;
		}

		$data = $this->db->table(DiscordMapping::getTable())
			->where('name', $name)
			->where('discord_id', $discordUserId)
			->firstObj(DiscordMapping::class);
		// Never tried to link before
		if ($data === null) {
			$uid = strtoupper(bin2hex(random_bytes(16)));
			$this->db->insert(new DiscordMapping(
				name: $name,
				discord_id: $discordUserId,
				token: $uid,
				created: time(),
			));
		} else {
			$uid = $data->token ?? '';
		}

		$user = $this->discordAPIClient->getUser($discordUserId);
		$context->char->name = $user->getName();
		$this->chatBot->sendMassTell(DiscordRenderer::linkRequest($context->char->name, $uid), $name);

		$context->reply(B::formatSuccess(
			'I sent a tell to {name} on Anarchy Online. '.
			'Follow the instructions there to finish linking these 2 accounts.',
			name: $name,
		));
	}

	/** Handle an incoming discord private message */
	/** Handle commands from Discord private messages */
	#[NCA\HandlesEvent(mask: 'discordmsg')]
	public function processDiscordDirectMessage(DiscordMessageEvent $event): void {
		$discordUserId = $event->discord_message->author->id ?? $event->sender;
		$context = new CmdContext(
			charName: $discordUserId,
			source: Source::DISCORD_MSG . "({$discordUserId})",
			message: CommandText::fromPlain($event->message),
		);
		$this->processDiscordMessage($event, $context);
	}

	/** Handle an incoming discord channel message */
	/** Handle commands from Discord channel messages */
	#[NCA\HandlesEvent(mask: 'discordpriv')]
	public function processDiscordChannelMessage(DiscordMessageEvent $event): void {
		$discordUserId = $event->discord_message->author->id ?? $event->sender;
		$context = new CmdContext(
			charName: $discordUserId,
			source: Source::DISCORD_PRIV . "({$event->discord_message->channel_id})",
			message: CommandText::fromPlain($event->message),
		);
		$this->processDiscordMessage($event, $context);
	}

	protected function processDiscordMessage(DiscordMessageEvent $event, CmdContext $context): void {
		$discordUserId = $event->discord_message->author->id ?? $event->sender;
		$sendto = new DiscordMessageCommandReply(
			$event->channel,
			false,
			$event->discord_message,
		);
		$context->sendto = $sendto;
		Registry::injectDependencies($sendto);
		$userId = null;
		if (!Safe::pregMatches("/^.?extauth\s+request/si", $event->message)) {
			$userId = $this->getNameForDiscordId($discordUserId);
		}
		$execCmd = function () use ($context, $sendto): void {
			if ($this->commandManager->checkAndHandleCmd($context)) {
				return;
			}
			$context->source = $sendto->getChannelName();
			$this->commandManager->checkAndHandleCmd($context);
		};
		if (!isset($userId)) {
			$execCmd();
			return;
		}
		$context->char->name = $userId;
		$uid = $this->chatBot->getUid($userId);
		if (isset($uid) && $this->banController->isOnBanlist($uid)) {
			return;
		}
		$context->char->id = $uid;
		$execCmd();
	}
}
