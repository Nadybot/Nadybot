<?php declare(strict_types=1);

namespace Nadybot\Core\EventModifier;

use function Safe\json_encode;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	MessageHub,
	Routing\RoutableEvent,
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
		$message = B::window('Debug message')
			->add(B::pre(json_encode($event, \JSON_PRETTY_PRINT)))
			->asDocument();
		$receiver->receive($this->markup->routableMessage($message), $this->sendTo);
		return $event;
	}
}
