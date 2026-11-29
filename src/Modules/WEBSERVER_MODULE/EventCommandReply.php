<?php declare(strict_types=1);

namespace Nadybot\Modules\WEBSERVER_MODULE;

use AO\Markup\{Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	Blob,
	EventManager,
	Markup,
	Registry,
	Types\CommandReply,
};

class EventCommandReply implements CommandReply {
	protected string $uuid;
	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private WebChatConverter $webChatConverter;

	public function __construct(string $uuid) {
		$this->uuid = $uuid;
	}

	/** {@inheritDoc} */
	public function reply(string|array|Content|Document $msg): void {
		$markup = Registry::getInstance(Markup::class);
		$msg = array_map(
			static fn (string|Content|Document $text): string => is_string($text)
				? Blob::create($text)->getText()
				: $markup->bbml($text)[0],
			is_array($msg) ? $msg : [$msg]
		);
		$event = new CommandReplyEvent(
			msgs: $this->webChatConverter->convertMessages($msg),
			uuid: $this->uuid,
		);
		$this->eventManager->dispatch($event);
	}
}
