<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Exception;
use Nadybot\Core\Attributes as NCA;

/**
 * Class to represent a setting with a text value for NadyBot
 */
#[NCA\SettingHandler('text')]
class TextSettingHandler extends SettingHandler {
	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you can enter any text you want (max. 255 characters).\n".
			"To change this setting:\n\n{syntax}",
			syntax: $this->saveSyntax('text'),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \Exception when the string is too long
	 */
	public function save(string $newValue): string {
		if (strlen($newValue) > 255) {
			throw new Exception('Your text can not be longer than 255 characters.');
		}
		return $newValue;
	}

	/** {@inheritDoc} */
	public function displayValue(string $sender): InlineContent {
		if (($this->row->value ?? '') === '') {
			return self::emptyValue();
		}
		return parent::displayValue($sender);
	}
}
