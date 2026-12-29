<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use Nadybot\Core\{
	Attributes as NCA,
	Blob,
	EventManager,
	Markup,
	MessageHub,
	Routing\RoutableEvent,
	Routing\Source,
	Types\MessageReceiver,
};

use Nadybot\Modules\WEBSERVER_MODULE\{AOWebChatEvent, WebChatConverter};

/** This is the routing endpoint for messages sent to the web chat */
class WebChannel implements MessageReceiver {
	use RoutedMessage;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private WebChatConverter $webChatConverter;

	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private MessageHub $messageHub;

	public function getChannelName(): string {
		return Source::WEB;
	}

	public function receive(RoutableEvent $event, string $destination): bool {
		if ($event->getEvent() !== $event::TYPE_MESSAGE) {
			return false;
		}
		$path = $this->webChatConverter->convertPath($event->getPath());
		$color = $this->messageHub->getTextColor($event, $this->getChannelName());
		$eventChar = $event->getCharacter();
		if (!isset($eventChar)) {
			return false;
		}
		$routed = $this->routedMessage($event);
		if (!isset($routed)) {
			return false;
		}
		// The XML of the web chat is made from BBML
		$bbml = Blob::create($this->markup->bbml($routed[0])[0])->getText();
		$webEvent = new AOWebChatEvent(
			channel: 'web',
			path: $path,
			color: ltrim($color ?? '', '#'),
			sender: $eventChar->name,
			message: $this->webChatConverter->convertMessage($bbml),
		);

		$this->eventManager->dispatch($webEvent);

		return true;
	}
}
