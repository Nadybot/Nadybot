<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use AO\Markup\Content;
use Nadybot\Core\{Attributes as NCA, Markup, MessageHub, Safe};
use Nadybot\Core\Markup\{PlaceholderLinkResolver, WithoutPopups};
use Nadybot\Core\Modules\DISCORD\{
	DiscordAPIClient,
	DiscordAllowedMentionType,
	DiscordAllowedMentions,
	DiscordController,
	DiscordEmojis,
	Guild,
};
use Nadybot\Core\Routing\Events\{Base, Online};
use Nadybot\Core\Routing\RoutableEvent;

/**
 * Render routed events and replies as Discord messages
 *
 * This is not in the DISCORD module, because modules only register
 * module instances, not plain instances like this one.
 */
#[NCA\Instance]
class DiscordRouting {
	use RoutedMessage;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private MessageHub $messageHub;

	#[NCA\Inject]
	private DiscordController $discordController;

	/**
	 * The routed event as Discord messages, ready to be sent
	 *
	 * The path is put in front of the message, with the sender's name in bold
	 * instead of a link. Icons and faction styles become the guild's emojis.
	 * Online and offline events lose their popups.
	 *
	 * @param RoutableEvent           $event    The routed event
	 * @param string                  $where    The name of the channel it is sent to
	 * @param ?Guild                  $guild    The guild whose emojis to use
	 * @param ?DiscordAllowedMentions $mentions Which mentions Discord may notify about,
	 *                                          or `null` for Discord's default
	 *
	 * @return list<string> The JSON-encoded messages, or an empty list if the
	 *                      event has no message
	 */
	public function messages(RoutableEvent $event, string $where, ?Guild $guild, ?DiscordAllowedMentions $mentions): array {
		$routed = $this->routedMessage($event);
		if (!isset($routed)) {
			return [];
		}
		[$message, $renderPath] = $routed;
		if ($event->data instanceof Base && $event->data->type === Online::TYPE) {
			$message = (new WithoutPopups())->transform($message, $this->markup->context());
		}
		if ($renderPath) {
			$message = $this->markup->prependBbml($message, $this->renderPath($event, $where));
		}
		$result = [];
		foreach ($this->render($message, $guild) as $json) {
			if (isset($mentions)) {
				$json['allowed_mentions'] = self::mentionsToJson($mentions);
			}
			$result []= DiscordAPIClient::encode($json);
		}
		return $result;
	}

	/**
	 * A message as Discord messages, not yet encoded
	 *
	 * Strings are imported as Nadybot's BBML. Icons and faction styles become
	 * the guild's emojis, and items link to the item website of the settings.
	 *
	 * @param string|Content $message The message to render
	 * @param ?Guild         $guild   The guild whose emojis to use
	 *
	 * @return list<array<string,mixed>> JSON objects with `content`, `embeds` and `components`
	 */
	public function render(string|Content $message, ?Guild $guild): array {
		$links = new PlaceholderLinkResolver($this->discordController->itemWebsite);
		$document = (new DiscordEmojis($this->discordController, $guild))
			->transform($this->markup->document($message), $this->markup->context($links));
		return $this->markup->discord($document, $links);
	}

	/** The path of the event as BBML, with the sender's name highlighted instead of linked */
	private function renderPath(RoutableEvent $event, string $where): string {
		$path = $this->messageHub->renderPath($event, $where);
		if (!isset($event->char)) {
			return $path;
		}
		$linkPattern = "/<a\\s[^>]*href=['\"]?user.*?>(.+)<\\/a>/s";
		if (Safe::pregMatches($linkPattern, $path)) {
			return Safe::pregReplace($linkPattern, '<highlight>$1<end>', $path);
		}
		return Safe::pregReplace('/(\\s)([^:\\s]+): $/s', '$1<highlight>$2<end>: ', $path);
	}

	/** @return array<string,mixed> */
	private static function mentionsToJson(DiscordAllowedMentions $mentions): array {
		$json = [
			'parse' => array_map(
				static fn (DiscordAllowedMentionType $type): string => $type->value,
				$mentions->parse
			),
		];
		if (count($mentions->roles)) {
			$json['roles'] = $mentions->roles;
		}
		if (count($mentions->users)) {
			$json['users'] = $mentions->users;
		}
		if ($mentions->replied_user) {
			$json['replied_user'] = true;
		}
		return $json;
	}
}
