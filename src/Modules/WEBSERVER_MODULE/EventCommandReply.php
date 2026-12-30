<?php declare(strict_types=1);

namespace Nadybot\Modules\WEBSERVER_MODULE;

use AO\Markup\Content;
use Nadybot\Core\{
	Attributes as NCA,
	EventManager,
	Markup,
	Types\CommandReply,
};

class EventCommandReply implements CommandReply {
	protected string $uuid;
	#[NCA\Inject]
	private EventManager $eventManager;

	#[NCA\Inject]
	private Markup $markup;

	public function __construct(string $uuid) {
		$this->uuid = $uuid;
	}

	/** {@inheritDoc} */
	public function reply(string|array|Content $msg): void {
		$event = new CommandReplyEvent(
			msgs: array_map($this->markup->webAoXml(...), is_array($msg) ? $msg : [$msg]),
			uuid: $this->uuid,
		);
		$this->eventManager->dispatch($event);
	}
}
