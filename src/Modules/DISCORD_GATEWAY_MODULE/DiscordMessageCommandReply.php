<?php declare(strict_types=1);

namespace Nadybot\Modules\DISCORD_GATEWAY_MODULE;

use AO\Markup\{Content};
use Nadybot\Core\{
	Attributes as NCA,
	Channels\DiscordChannel as ChannelsDiscordChannel,
	Channels\DiscordRouting,
	Config\BotConfig,
	Markup,
	MessageHub,
	Modules\DISCORD\DiscordAPIClient,
	Modules\DISCORD\DiscordChannel,
	Modules\DISCORD\DiscordMessageIn,
	Nadybot,
	Routing\Character,
	Routing\Source,
	Types\CommandReply,
	Types\MessageEmitter,
};
use Nadybot\Core\Modules\DISCORD\{Guild};
use Revolt\EventLoop;

class DiscordMessageCommandReply implements CommandReply, MessageEmitter {
	#[NCA\Inject]
	private DiscordRouting $discordRouting;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private DiscordAPIClient $discordAPIClient;

	#[NCA\Inject]
	private DiscordGatewayController $discordGatewayController;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BotConfig $config;

	public function __construct(
		private string $channelId,
		private bool $isDirectMsg=false,
		private ?DiscordMessageIn $message=null
	) {
	}

	public function getChannelName(): string {
		if ($this->isDirectMsg) {
			return Source::DISCORD_MSG . "({$this->channelId})";
		}
		$emitters = $this->messageHub->getEmitters();
		foreach ($emitters as $emitter) {
			if ($emitter instanceof ChannelsDiscordChannel
				&& $emitter->getChannelID() === $this->channelId
			) {
				return $emitter->getChannelName();
			}
		}
		return Source::DISCORD_PRIV . "({$this->channelId})";
	}

	/** {@inheritDoc} */
	public function reply(string|array|Content $msg): void {
		$msg = is_array($msg) ? $msg : [$msg];
		if (!$this->isDirectMsg) {
			$channel = $this->discordGatewayController->lookupChannel($this->channelId);
			if (isset($channel)) {
				foreach ($msg as $msgPack) {
					$this->routeToHub($channel, $msgPack);
				}
			}
		}

		/** @var null|Guild */
		$guild = $this->discordGatewayController->getChannelGuild($this->channelId)
			?? array_values($this->discordGatewayController->getGuilds())[0]
			?? null;
		foreach ($msg as $msgPack) {
			foreach ($this->discordRouting->render($msgPack, $guild) as $message) {
				if (isset($this->message)) {
					$message['message_reference'] = [
						'message_id' => $this->message->id,
						'channel_id' => $this->channelId,
					];
				}
				EventLoop::queue(
					$this->discordAPIClient->queueToChannel(...),
					$this->channelId,
					DiscordAPIClient::encode($message)
				);
			}
		}
	}

	protected function routeToHub(DiscordChannel $channel, string|Content $message): void {
		$rMessage = $this->markup->routableMessage($message);
		$rMessage->setCharacter(
			new Character($this->config->main->character, $this->chatBot->char?->id)
		);
		$guilds = $this->discordGatewayController->getGuilds();
		$guild = isset($channel->guild_id) ? ($guilds[$channel->guild_id] ?? null) : null;
		$rMessage->prependPath(new Source(
			Source::DISCORD_PRIV,
			$channel->name ?? $channel->id,
			null,
			isset($guild) ? (int)$guild->id : null
		));
		$this->messageHub->handle($rMessage);
	}
}
