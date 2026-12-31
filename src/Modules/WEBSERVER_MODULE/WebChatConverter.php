<?php declare(strict_types=1);

namespace Nadybot\Modules\WEBSERVER_MODULE;

use Nadybot\Core\{
	Attributes as NCA,
	MessageHub,
	ModuleInstance,
	Routing\Source,
};
use Nadybot\Core\Types\HopColorType;

#[NCA\Instance]
class WebChatConverter extends ModuleInstance {
	#[NCA\Inject]
	private MessageHub $messageHub;

	/**
	 * Add the color and display information to the path
	 *
	 * @param ?list<Source> $path
	 *
	 * @return ?list<WebSource>
	 */
	public function convertPath(?array $path=null): ?array {
		if (!isset($path)) {
			return null;
		}
		$result = [];
		$lastHop = null;
		foreach ($path as $hop) {
			$newHop = new WebSource(type: $hop->type, name: $hop->name, label: $hop->label, color: '');
			$newHop = $newHop->updateWith($hop);
			$newHop->renderAs = $newHop->render($lastHop);
			$lastHop = $hop;
			$color = $this->messageHub->getHopColor($path, Source::WEB, $newHop, HopColorType::TagColor);
			if (isset($color)) {
				$newHop->color = $color->tag_color ?? '';
			} else {
				$newHop->color = '';
			}
			$result []= $newHop;
		}
		return $result;
	}
}
