<?php declare(strict_types=1);

namespace Nadybot\Modules\MASSMSG_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	Channels\RoutedMessage,
	Nadybot,
	Routing\RoutableEvent,
	Routing\Source,
	Types\MessageReceiver,
};
use Revolt\EventLoop;

/**
 * This class accepts incoming messages and sends them out as mass messages
 */
class MassMsgReceiver implements MessageReceiver {
	use RoutedMessage;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private MassMsgController $massMsgCtrl;

	public function getChannelName(): string {
		return Source::SYSTEM . '(mass-message)';
	}

	public function receive(RoutableEvent $event, string $destination): bool {
		$routed = $this->routedMessage($event);
		if (!isset($routed)) {
			return false;
		}
		$ctrl = $this->massMsgCtrl;
		if (($ctrl->massMsgRateLimitCheck()) !== null) {
			return false;
		}
		$tell = B::append(
			B::tint($routed[0], $ctrl->massMessageColor()),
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
