<?php declare(strict_types=1);

namespace Nadybot\Core\EventModifier;

use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	Nadybot,
	Routing\FilteredMessage,
	Routing\RoutableEvent,
	SettingManager,
	Types\EventModifier,
};

/**
 * This modifier will only route messages that are
 * not a command or a reply to a command.
 */
#[NCA\EventModifier(name: 'if-not-command')]
class IfNotCommand implements EventModifier {
	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private SettingManager $settingManager;

	/** {@inheritDoc} */
	public function modify(?RoutableEvent $event=null): ?RoutableEvent {
		// We only require prefixes for messages, the rest is passed through
		if (!isset($event) || $event->getEvent() !== $event::TYPE_MESSAGE) {
			return $event;
		}
		if (isset($event->char) && ($event->char->id === $this->chatBot->char?->id)) {
			return null;
		}
		$message = FilteredMessage::of($event, $this->markup);
		if (!isset($message)) {
			return null;
		}
		$text = $this->markup->plain($message->document());
		$symbol = $this->settingManager->getString('symbol') ?? '!';
		if (str_starts_with($text, $symbol) && strlen($text) > strlen($symbol)) {
			return null;
		}
		return $event;
	}
}
