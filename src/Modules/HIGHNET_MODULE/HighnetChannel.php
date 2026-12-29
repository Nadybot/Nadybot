<?php declare(strict_types=1);

namespace Nadybot\Modules\HIGHNET_MODULE;

use AO\Markup\Content;
use Nadybot\Core\{Attributes as NCA, Blob, Markup, Types\MessageEmitter, Types\MessageReceiver};
use Nadybot\Core\Routing\RoutableEvent;

class HighnetChannel implements MessageEmitter, MessageReceiver {
	#[NCA\Inject]
	private HighnetController $highnetController;

	#[NCA\Inject]
	private Markup $markup;

	public function __construct(
		private string $channel
	) {
	}

	public function getChannelName(): string {
		return "highnet({$this->channel})";
	}

	public function receive(RoutableEvent $event, string $destination): bool {
		$data = $event->getData();
		if (!($data instanceof Content)) {
			return false;
		}
		$data = Blob::create($this->markup->bbml($data)[0])->getText();
		return $this->highnetController->handleIncoming($event, $destination, $data);
	}
}
