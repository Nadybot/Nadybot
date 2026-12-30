<?php declare(strict_types=1);

namespace Nadybot\Modules\DISCORD_GATEWAY_MODULE;

use Nadybot\Core\{
	Attributes as NCA,
	ModuleInstance,
	Types\AccessLevel,
};

use Nadybot\Core\Modules\{
	CONFIG\SettingOption,
};

/**
 * @author Nadyite (RK5)
 */
#[NCA\Instance]
class DiscordRelayController extends ModuleInstance {
	/** Minimum ranks allowed to use @here and @everyone */
	#[NCA\Setting\Rank]
	public AccessLevel $discordRelayMentionRank = AccessLevel::Mod;

	#[NCA\Inject]
	private DiscordGatewayController $discordGatewayController;

	/**
	 * Gives a list of all channels we have access to
	 *
	 * @return list<SettingOption>
	 */
	public function getChannelOptionList(): array {
		$guilds = $this->discordGatewayController->getGuilds();
		if (!count($guilds)) {
			return [];
		}

		/** @var list<SettingOption> */
		$result = [];
		foreach ($guilds as $guildId => $guild) {
			foreach ($guild->channels as $channel) {
				if ($channel->type !== $channel::GUILD_CATEGORY) {
					continue;
				}
				foreach ($guild->channels as $subchannel) {
					if (($subchannel->parent_id??null) !== $channel->id) {
						continue;
					}
					if ($subchannel->type !== $subchannel::GUILD_TEXT) {
						continue;
					}
					$result []= new SettingOption(
						value: $subchannel->id,
						name: "{$guild->name} > {$channel->name} > #{$subchannel->name}",
					);
				}
			}
		}
		return $result;
	}
}
