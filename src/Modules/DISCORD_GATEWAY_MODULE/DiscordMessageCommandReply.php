<?php declare(strict_types=1);

namespace Nadybot\Modules\DISCORD_GATEWAY_MODULE;

use AO\Markup\{Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	Blob,
	Channels\DiscordChannel as ChannelsDiscordChannel,
	Config\BotConfig,
	Markup,
	MessageHub,
	Modules\DISCORD\DiscordAPIClient,
	Modules\DISCORD\DiscordChannel,
	Modules\DISCORD\DiscordController,
	Modules\DISCORD\DiscordMessageIn,
	Nadybot,
	Registry,
	Routing\Character,
	Routing\RoutableMessage,
	Routing\Source,
	Types\CommandReply,
	Types\MessageEmitter,
};
use Nadybot\Core\Markup\PlaceholderLinkResolver;
use Nadybot\Core\Modules\DISCORD\{DiscordMessageOut, DiscordMessageReference, Guild};
use Revolt\EventLoop;

class DiscordMessageCommandReply implements CommandReply, MessageEmitter {
	#[NCA\Inject]
	private DiscordAPIClient $discordAPIClient;

	#[NCA\Inject]
	private DiscordController $discordController;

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
	public function reply(string|array|Content|Document $msg): void {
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
			if ($msgPack instanceof Content || $msgPack instanceof Document) {
				$this->sendDocumentToDiscord($msgPack);
				continue;
			}
			// @TODO: Move the logic of paging to formatMessage instead of hard-coding 3k
			$msgParts = (array)Blob::renderMulti(text: $msgPack, pageSize: 3_000, formatMessage: false);
			foreach ($msgParts as $msgPart) {
				$messageObj = $this->discordController->formatMessage(
					Blob::create($msgPart)->getText(),
					$guild
				);
				if (isset($this->message)) {
					$messageObj->message_reference = new DiscordMessageReference(
						message_id: $this->message->id,
						channel_id: $this->channelId,
					);
				}
				$this->sendParts($messageObj);
			}
		}
	}

	protected function routeToHub(DiscordChannel $channel, string|Content|Document $message): void {
		$rMessage = new RoutableMessage($message);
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

	/**
	 * Send a message that travels as markup as native Discord messages
	 *
	 * @param Content|Document $msgPack The message to export
	 */
	private function sendDocumentToDiscord(Content|Document $msgPack): void {
		$linkResolver = new PlaceholderLinkResolver(
			Registry::getInstance(DiscordController::class)->itemWebsite
		);
		foreach (Registry::getInstance(Markup::class)->discord($msgPack, $linkResolver) as $message) {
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

	/**
	 * Queue every part of a formatted Discord message to this channel
	 *
	 * @param DiscordMessageOut $messageObj The formatted message
	 */
	private function sendParts(DiscordMessageOut $messageObj): void {
		foreach ($messageObj->split() as $msgPart) {
			EventLoop::queue(
				$this->discordAPIClient->queueToChannel(...),
				$this->channelId,
				$msgPart->toJSON()
			);
		}
	}
}
