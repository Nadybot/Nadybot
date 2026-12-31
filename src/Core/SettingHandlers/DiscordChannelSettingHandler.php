<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use Amp\Http\Client\{HttpClientBuilder, Request};
use Amp\Http\Client\Interceptor\AddRequestHeader;
use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{Attributes as NCA, Safe, SettingManager};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordGatewayController;
use Nadylib\Type;

use Safe\Exceptions\JsonException;

/**
 * Class to represent a setting with a discord channel value for NadyBot
 */
#[NCA\SettingHandler('discord_channel')]
class DiscordChannelSettingHandler extends SettingHandler {
	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private DiscordGatewayController $discordGatewayController;

	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you need to enter a Discord channel ID (number up to 20 digits).\n".
			'You can get the ID of a channel by turning on Developer mode in Discord, '.
			"right-clicking on a channel and choosing \"Copy ID\".\n".
			"To turn on Developer Mode in Discord:\n".
			'<ul><li>press <kbd>ctrl + ,</kbd> (opens User Settings)</li>'.
			'<li>choose "Appearance"</li>'.
			"<li>scroll down to \"Developer Mode\" and activate it</li></ul>\n".
			"To change this setting:\n\n{syntax}",
			syntax: $this->saveSyntax('channel id'),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws UserException when the channel cannot be used
	 */
	public function save(string $newValue): string {
		if ($newValue === 'off') {
			return $newValue;
		}
		if (!Safe::pregMatches("/^\d{1,20}$/", $newValue)) {
			throw new UserException(B::format('<kbd>{value}</kbd> is not a valid Channel ID.', value: $newValue));
		}
		$discordBotToken = $this->settingManager->getString('discord_bot_token');
		if (!isset($discordBotToken) || $discordBotToken === '' || $discordBotToken === 'off') {
			throw new UserException('You cannot set any Discord channels before configuring your Discord Bot Token.');
		}
		$channel = $this->discordGatewayController->getChannel($newValue);
		if ($channel !== null) {
			if ($channel->type !== $channel::GUILD_TEXT) {
				throw new UserException('Can only send messages to text channels.');
			}
			return $newValue;
		}
		$client = $this->builder
			->intercept(new AddRequestHeader('Authorization', 'Bot ' . $discordBotToken))
			->build();

		$response = $client->request(new Request("https://discord.com/api/channels/{$newValue}"));
		if ($response->getStatus() === 200) {
			return $newValue;
		}
		$body = $response->getBody()->buffer();
		try {
			$reply = Safe::jsonDecode($body, Type\shape(['message' => Type\string()], true));
		} catch (JsonException | Type\Exception\AssertException $e) {
			throw new UserException(B::format('Cannot use <kbd>{value}</kbd> as value.', value: $newValue), 0, $e);
		}
		throw new UserException(B::format(
			'<kbd>{value}</kbd>: {message}.',
			value: $newValue,
			message: $reply['message'],
		));
	}

	/** {@inheritDoc} */
	public function displayValue(string $sender): InlineContent {
		$newValue = $this->row->value;
		if (!isset($newValue)) {
			return self::emptyValue();
		}
		if ($newValue === 'off') {
			return B::strong($newValue);
		}
		$channel = $this->discordGatewayController->getChannel($newValue);
		if ($channel !== null) {
			$guild = $this->discordGatewayController->getGuilds()[$channel->guild_id]??null;
			if (isset($guild)) {
				return B::format(
					'<strong>{guild}</strong> {icon} #<strong>{channel}</strong>',
					guild: $guild->name,
					icon: B::img('tdb:GFX_GUI_WINDOW_MAXIMIZE'),
					channel: $channel->name,
				);
			}
			return B::format('#<strong>{channel}</strong>', channel: $channel->name);
		}
		return B::strong($newValue);
	}
}
