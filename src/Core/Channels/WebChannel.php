<?php declare(strict_types=1);

namespace Nadybot\Core\Channels;

use AO\Markup\{Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	Blob,
	EventManager,
	Markup,
	MessageHub,
	Registry,
	Routing\RoutableEvent,
	Routing\Source,
	Safe,
	Types\MessageReceiver,
};

use Nadybot\Modules\WEBSERVER_MODULE\{AOWebChatEvent, WebChatConverter};

/** This is the routing endpoint for messages sent to the web chat */
class WebChannel implements MessageReceiver {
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
		if (count($matches = Safe::pregMatch('/#([A-Fa-f0-9]{6})/', $color)) === 2) {
			$color = $matches[1];
		}
		$eventChar = $event->getCharacter();
		if (!isset($eventChar)) {
			return false;
		}
		$eventData = $event->getData();
		if ($eventData instanceof Content || $eventData instanceof Document) {
			$eventData = Registry::getInstance(Markup::class)->bbml($eventData)[0];
		}
		if (!is_string($eventData)) {
			return false;
		}
		$eventData = Blob::create($eventData)->getText();
		$webEvent = new AOWebChatEvent(
			channel: 'web',
			path: $path,
			color: $color,
			sender: $eventChar->name,
			message: $this->webChatConverter->convertMessage($eventData),
		);

		$this->eventManager->dispatch($webEvent);

		return true;
	}
}
