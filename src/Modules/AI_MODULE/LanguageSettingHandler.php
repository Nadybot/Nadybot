<?php declare(strict_types=1);

namespace Nadybot\Modules\AI_MODULE;

use AO\Markup\{Build as B, Content};
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\SettingHandlers\SettingHandler;
use Nadybot\Modules\AI_MODULE\Attributes\Language;

/**
 * Class to represent an ai model setting
 */
#[NCA\SettingHandler(Language::TYPE)]
class LanguageSettingHandler extends SettingHandler {
	#[NCA\Inject]
	private TranslateController $translateController;

	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you need to enter the name of a supported language.\n\n".
			"To change this setting:\n\n{syntax}",
			syntax: $this->saveSyntax('language'),
		);
	}

	public function getOptions(): Content {
		$labels = [];
		foreach ($this->translateController->getLanguages() as $short => $long) {
			$labels[$short] = "{$short} ({$long})";
		}
		return B::section('Predefined Options')->add($this->choice($labels));
	}
}
