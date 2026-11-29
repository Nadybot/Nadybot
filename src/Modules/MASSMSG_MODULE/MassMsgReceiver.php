<?php declare(strict_types=1);

namespace Nadybot\Modules\MASSMSG_MODULE;

use AO\Markup\{Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	Nadybot,
	Registry,
	Routing\Events\Base,
	Routing\RoutableEvent,
	Routing\Source,
	Types\MessageReceiver,
};
use Revolt\EventLoop;

/**
 * This class accepts incoming messages and sends them out as mass messages
 */
class MassMsgReceiver implements MessageReceiver {
	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private MassMsgController $massMsgCtrl;

	public function getChannelName(): string {
		return Source::SYSTEM . '(mass-message)';
	}

	public function receive(RoutableEvent $event, string $destination): bool {
		if ($event->getEvent() !== $event::TYPE_MESSAGE) {
			$baseEvent = $event->data??null;
			if (!isset($baseEvent) || !($baseEvent instanceof Base) || !isset($baseEvent->message)) {
				return false;
			}
			$msg = $baseEvent->message;
		} else {
			$data = $event->getData();
			if ($data instanceof Content || $data instanceof Document) {
				$data = Registry::getInstance(Markup::class)->bbml($data)[0];
			}
			if (!is_string($data)) {
				return false;
			}
			$msg = $data;
		}
		$ctrl = $this->massMsgCtrl;
		if (($ctrl->massMsgRateLimitCheck()) !== null) {
			return false;
		}
		$message = "{$ctrl->massmsgColor}{$msg}<end>".
			' :: ' . $ctrl->getMassMsgOptInOutBlob();

		EventLoop::queue(
			$ctrl->massCallback(...),
			[
				MassMsgController::PREF_MSGS => function (string $name) use ($message): void {
					$this->chatBot->sendMassTell($message, $name);
				},
			]
		);
		return true;
	}
}
