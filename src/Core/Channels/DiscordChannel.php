<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use function Amp\async;

use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	Modules\DISCORD\DiscordAPIClient,
	Modules\DISCORD\DiscordAllowedMentionType,
	Modules\DISCORD\DiscordAllowedMentions,
	Routing\RoutableEvent,
	Routing\Source,
	SettingManager,
	Types\AccessLevel,
	Types\MessageReceiver,
};
use Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordGatewayController;

/** This is the routing endpoint for a discord channel */
class DiscordChannel implements MessageReceiver {
	#[NCA\Inject]
	private DiscordAPIClient $discordAPIClient;

	#[NCA\Inject]
	private DiscordGatewayController $discordGatewayController;

	#[NCA\Inject]
	private DiscordRouting $discordRouting;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	public function __construct(
		protected string $channel,
		protected string $id
	) {
	}

	public function getChannelID(): string {
		return $this->id;
	}

	public function getChannelName(): string {
		return Source::DISCORD_PRIV . "({$this->channel})";
	}

	public function receive(RoutableEvent $event, string $destination): bool {
		$messages = $this->discordRouting->messages(
			event: $event,
			where: $this->getChannelName(),
			guild: $this->discordGatewayController->getChannelGuild($this->id),
			mentions: $this->allowedMentions($event),
		);
		if (!count($messages)) {
			return false;
		}
		foreach ($messages as $message) {
			async($this->discordAPIClient->queueToChannel(...), $this->id, $message)->ignore();
		}
		return true;
	}

	/** Which mentions Discord may notify about, or `null` for Discord's default */
	private function allowedMentions(RoutableEvent $event): ?DiscordAllowedMentions {
		if (!isset($event->char)) {
			return new DiscordAllowedMentions(
				parse: [DiscordAllowedMentionType::Everyone],
			);
		}
		$minRankForMentions = AccessLevel::tryFrom(
			$this->settingManager->getString('discord_relay_mention_rank') ?? 'xx'
		) ?? AccessLevel::Superadmin;
		$sendersRank = $this->accessManager->getAccessLevelForCharacter($event->char->name);
		if (!$sendersRank->atLeast($minRankForMentions)) {
			return null;
		}
		return new DiscordAllowedMentions(
			parse: [
				DiscordAllowedMentionType::Users,
				DiscordAllowedMentionType::Everyone,
			],
		);
	}
}
