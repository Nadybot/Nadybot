<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\DISCORD;

use function Amp\async;
use AO\Markup\Content;

use Nadybot\Core\{
	Attributes as NCA,
	Channels\DiscordRouting,
	ModuleInstance,
	Types\AccessLevel,
};
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Modules\DISCORD_GATEWAY_MODULE\DiscordGatewayController;

/**
 * @author Nadyita (RK5)
 */
#[NCA\Instance]
class DiscordController extends ModuleInstance {
	/**
	 * Emojis for AO icons: the name of the guild's own emoji, and a standard one
	 *
	 * @var array<string,array{?string,string}>
	 */
	private const array ICON_EMOJIS = [
		'GFX_GUI_ICON_PROFESSION_1' => ['soldier', '🔫'],
		'GFX_GUI_ICON_PROFESSION_2' => ['martialartist', '🥋'],
		'GFX_GUI_ICON_PROFESSION_3' => ['engineer', '⚙️'],
		'GFX_GUI_ICON_PROFESSION_4' => ['fixer', '🔓'],
		'GFX_GUI_ICON_PROFESSION_5' => ['agent', '🕵️'],
		'GFX_GUI_ICON_PROFESSION_6' => ['adventurer', '🧭'],
		'GFX_GUI_ICON_PROFESSION_7' => ['trader', '💵'],
		'GFX_GUI_ICON_PROFESSION_8' => ['bureaucrat', '📎'],
		'GFX_GUI_ICON_PROFESSION_9' => ['enforcer', '🗣️'],
		'GFX_GUI_ICON_PROFESSION_10' => ['doctor', '🩹'],
		'GFX_GUI_ICON_PROFESSION_11' => ['nanotechnician', '💥'],
		'GFX_GUI_ICON_PROFESSION_12' => ['metaphysicist', '⚱️'],
		'GFX_GUI_ICON_PROFESSION_14' => ['keeper', '🛡️'],
		'GFX_GUI_ICON_PROFESSION_15' => ['shade', '🗡️'],
		'GFX_GUI_WINDOW_QUESTIONMARK' => [null, '❓'],
	];

	/**
	 * Emojis for styles: the name of the guild's own emoji, and a standard one
	 *
	 * @var array<string,array{string,string}>
	 */
	private const array STYLE_EMOJIS = [
		'neutral' => ['neutral', '▪️'],
		'clan' => ['clan', '🔸'],
		'omni' => ['omni', '🔹'],
		'on' => ['on', '🟢 '],
		'off' => ['off', '🔴 '],
	];

	/** The Discord bot token to send messages with */
	#[NCA\DefineSetting(
		type: 'discord_bot_token',
		options: ['off'],
		accessLevel: AccessLevel::Superadmin,
		confidential: true,
	)]
	public string $discordBotToken = 'off';

	/** Discord channel to send notifications to */
	#[NCA\DefineSetting(type: 'discord_channel', accessLevel: AccessLevel::Admin)]
	public string $discordNotifyChannel = 'off';

	/** Use custom Emojis */
	#[NCA\Setting\Boolean]
	public bool $discordCustomEmojis = true;

	/** Which website to use to show links to items */
	#[NCA\Setting\Template(
		format: TemplateFormat::Text,
		exampleValues: [
			'id' => 12_345,
			'ql' => 200,
		],
		options: [
			'auno' => 'https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}',
			'aogalaxy' => 'https://www.aogalaxy.com/_items/item.php?aoid={id}{?ql:&ql={ql}}',
			'tinkeritems' => 'https://ao.tinkeringidiot.com/ao/items/{id}{?ql:?ql={ql}}',
		]
	)]
	public string $itemWebsite = 'https://auno.org/ao/db.php?id={id}{?ql:&ql={ql}}';

	#[NCA\Inject]
	private DiscordAPIClient $discordAPIClient;

	#[NCA\Inject]
	private DiscordGatewayController $discordGatewayController;

	#[NCA\Inject]
	private DiscordRouting $discordRouting;

	/**
	 * Send a message to the configured Discord notification channel, if there is one
	 *
	 * @param string|Content|list<string|Content> $text               The message, or several
	 * @param bool                                $allowGroupMentions Set to `true` to let role
	 *                                                                mentions, @everyone and
	 *
	 *                                                                @here notify people
	 */
	public function sendDiscord(string|array|Content $text, bool $allowGroupMentions=false): void {
		if ($this->discordBotToken === '' || $this->discordBotToken === 'off') {
			return;
		}
		if ($this->discordNotifyChannel === 'off') {
			return;
		}
		// Discord only knows these 3 types, and "everyone" includes @here
		$parse = [DiscordAllowedMentionType::Users->value];
		if ($allowGroupMentions) {
			$parse []= DiscordAllowedMentionType::Roles->value;
			$parse []= DiscordAllowedMentionType::Everyone->value;
		}
		$guild = $this->discordGatewayController->getChannelGuild($this->discordNotifyChannel);
		foreach (is_array($text) ? $text : [$text] as $page) {
			foreach ($this->discordRouting->render($page, $guild) as $message) {
				$message['allowed_mentions'] = ['parse' => $parse];
				// @todo Bad design, possibly distorting order, because unshifting
				async(
					$this->discordAPIClient->sendToChannel(...),
					$this->discordNotifyChannel,
					DiscordAPIClient::encode($message),
				)->ignore();
			}
		}
	}

	/**
	 * The emoji for an AO icon, like GFX_GUI_ICON_PROFESSION_1
	 *
	 * This is the guild's own emoji if it has one, otherwise a standard emoji.
	 *
	 * @return null|string The emoji as Discord expects it, or `null` for icons without one
	 */
	public function iconEmoji(?Guild $guild, string $icon): ?string {
		$emoji = self::ICON_EMOJIS[$icon] ?? null;
		if (!isset($emoji)) {
			return null;
		}
		return (isset($emoji[0]) ? $this->customEmoji($guild, $emoji[0]) : null) ?? $emoji[1];
	}

	/**
	 * The emoji to put in front of text in a style, like "clan" or "on"
	 *
	 * This is the guild's own emoji if it has one, otherwise a standard emoji.
	 *
	 * @return null|string The emoji as Discord expects it, or `null` for styles without one
	 */
	public function styleEmoji(?Guild $guild, string $style): ?string {
		$emoji = self::STYLE_EMOJIS[$style] ?? null;
		if (!isset($emoji)) {
			return null;
		}
		return $this->customEmoji($guild, $emoji[0]) ?? $emoji[1];
	}

	/** The guild's own emoji called $name, or `null` if it has none */
	private function customEmoji(?Guild $guild, string $name): ?string {
		if (!isset($guild) || !$this->discordCustomEmojis) {
			return null;
		}
		foreach ($guild->emojis as $emoji) {
			if ($emoji->name === $name) {
				if ($emoji->animated) {
					return "<a:{$name}:{$emoji->id}>";
				}
				return "<:{$name}:{$emoji->id}>";
			}
		}
		return null;
	}
}
