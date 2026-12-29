<?php declare(strict_types=1);

namespace Nadybot\Core\EventModifier;

use function Safe\json_encode;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	MessageHub,
	Routing\Events\Base,
	Routing\FilteredMessage,
	Routing\RoutableEvent,
	Types\EventModifier,
};
use stdClass;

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
			->add(B::pre(json_encode($this->readable($event), \JSON_PRETTY_PRINT|\JSON_UNESCAPED_SLASHES|\JSON_UNESCAPED_UNICODE)))
			->asDocument();
		$receiver->receive($this->markup->routableMessage($message), $this->sendTo);
		return $event;
	}

	/** The event with its message as the AoXml that filters like if-matches() see */
	private function readable(RoutableEvent $event): RoutableEvent {
		$message = FilteredMessage::of($event, $this->markup);
		if (!isset($message)) {
			return $event;
		}
		$event = clone $event;
		if ($event->data instanceof Base) {
			$data = new stdClass();
			foreach (get_object_vars($event->data) as $name => $value) {
				$data->{$name} = $value;
			}
			$data->message = $message->text;
			$event->data = $data;
			return $event;
		}
		return $event->setData($message->text);
	}
}
