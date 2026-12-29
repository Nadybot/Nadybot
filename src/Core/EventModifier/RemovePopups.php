<?php declare(strict_types=1);

namespace Nadybot\Core\EventModifier;

use Nadybot\Core\{
	Attributes as NCA,
	Markup,
	Markup\PopupRemover,
	Routing\FilteredMessage,
	Routing\RoutableEvent,
	Types\EventModifier,
};

/**
 * This modifier will remove all popups and only
 * leave the link name.
 */
#[NCA\EventModifier(name: 'remove-popups')]
class RemovePopups implements EventModifier {
	#[NCA\Inject]
	private Markup $markup;

	/** @param bool $removeLinks Also try to remove the text of the link to the popup */
	public function __construct(
		#[NCA\Param(name: 'remove-links')] protected bool $removeLinks=false
	) {
	}

	/** {@inheritDoc} */
	public function modify(?RoutableEvent $event=null): ?RoutableEvent {
		if (!isset($event)) {
			return $event;
		}
		$message = FilteredMessage::of($event, $this->markup);
		if (!isset($message)) {
			return $event;
		}
		return $message->withDocument(
			(new PopupRemover($this->removeLinks))->transform($message->document(), $this->markup->context())
		);
	}
}
