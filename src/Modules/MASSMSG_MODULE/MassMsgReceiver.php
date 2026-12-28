<?php declare(strict_types=1);

namespace Nadybot\Modules\MASSMSG_MODULE;

use AO\Markup\{Build as B, Content};
use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	Nadybot,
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
	private Markup $markup;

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
			$data = $baseEvent->message;
		} else {
			$data = $event->getData();
		}
		if ($data instanceof Content) {
			$content = B::document($data);
		} elseif (is_string($data)) {
			$content = $this->markup->importBbml($data);
		} else {
			return false;
		}
		$ctrl = $this->massMsgCtrl;
		if (($ctrl->massMsgRateLimitCheck()) !== null) {
			return false;
		}
		$tell = B::append(
			B::tint($content, $ctrl->massMessageColor()),
			' :: ',
			$ctrl->getMassMsgOptInOutLink(),
		);

		EventLoop::queue(
			$ctrl->massCallback(...),
			[
				MassMsgController::PREF_MSGS => function (string $name) use ($tell): void {
					$this->chatBot->sendMassTell($tell, $name);
				},
			]
		);
		return true;
	}
}
