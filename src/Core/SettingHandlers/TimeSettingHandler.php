<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Exception;
use Nadybot\Core\{Attributes as NCA, Util};

/**
 * Class to represent a time setting for Nadybot
 */
#[NCA\SettingHandler('time')]
class TimeSettingHandler extends SettingHandler {
	/** {@inheritDoc} */
	public function displayValue(string $sender): InlineContent {
		return B::strong(Util::unixtimeToReadable((int)$this->row->value));
	}

	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you must enter a time value. See {budatime} for info on the format of the 'time' parameter.\n\n".
			"To change this setting:\n\n{syntax}",
			budatime: B::cmd('help budatime', 'budatime'),
			syntax: $this->saveSyntax('time'),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \Exception when the time is invalid
	 */
	public function save(string $newValue): string {
		if (ctype_digit($newValue)) {
			return $newValue;
		}
		$time = Util::parseTime($newValue);
		if ($time > 0) {
			return (string)$time;
		}
		throw new Exception('This is not a valid time for this setting.');
	}
}
