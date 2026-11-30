<?php declare(strict_types=1);

namespace Nadybot\Core\EventModifier;

use function Safe\json_encode;

use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	MessageHub,
	Routing\RoutableEvent,
	Text,
	Types\EventModifier,
};

/**
 * This allows you to forward events passing this modifier to any destination
 */
#[NCA\EventModifier(name: 'debug')]
class Debug implements EventModifier {
	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private MessageHub $msgHub;

	/**
	 * @param string $sendTo The routing destination where to send debug information to.
	 *                       Can be anything from "<symbol>route list dst", e.g. aopriv or aotell(Nady)
	 */
	public function __construct(
		#[NCA\Param(name: 'to')] protected string $sendTo,
	) {
	}

	/** {@inheritDoc} */
	public function modify(?RoutableEvent $event=null): ?RoutableEvent {
		if (!isset($event)) {
			return $event;
		}
		$receiver = $this->msgHub->getReceiver($this->sendTo);
		if (!isset($receiver)) {
			return $event;
		}
		$msg = Text::makeBlob(
			'Debug message',
			json_encode($event, \JSON_PRETTY_PRINT, 512)
		);
		$r = $this->markup->routableMessage($msg);
		$receiver->receive($r, $this->sendTo);
		return $event;
	}
}
