<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use Amp\Http\Client\{HttpClientBuilder, Request};
use Amp\Http\Client\Interceptor\AddRequestHeader;
use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{AccessManager, Attributes as NCA};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\Modules\DISCORD\DiscordAPIClient;
use Nadybot\Core\Types\AccessLevel;

/**
 * Class to represent a discord bot token setting
 */
#[NCA\SettingHandler('discord_bot_token')]
class DiscordBotTokenSettingHandler extends SettingHandler {
	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private AccessManager $accessManager;

	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you need to enter a Discord token (59 characters).\n".
			"You can get the ID for your bot on the Discord developer portal.\n".
			"Check {wiki} for a detailed description how to obtain it.\n\n".
			"To change this setting:\n\n{syntax}",
			wiki: B::url('https://github.com/Nadybot/Nadybot/wiki/Discord', 'our wiki'),
			syntax: $this->saveSyntax('token'),
		);
	}

	/** @throws UserException when the Discord token is invalid */
	public function save(string $newValue): string {
		if ($newValue === 'off') {
			return $newValue;
		}
		$client = $this->builder
			->intercept(new AddRequestHeader('Authorization', 'Bot ' . $newValue))
			->build();

		$response = $client->request(new Request(DiscordAPIClient::DISCORD_API . '/users/@me'));
		if ($response->getStatus() !== 200) {
			throw new UserException(B::format('<kbd>{value}</kbd> is not a valid Discord Bot Token.', value: $newValue));
		}
		return $newValue;
	}

	/**
	 * {@inheritDoc}
	 *
	 * Redact the token value for people without write access to it
	 */
	public function displayValue(string $sender): InlineContent {
		$newValue = $this->row->value;
		if ($newValue === 'off') {
			return B::strong($newValue);
		}
		if (!$this->accessManager->checkAccess($sender, $this->row->access_level??AccessLevel::All)) {
			return B::strong('*********');
		}
		return B::strong($newValue);
	}
}
