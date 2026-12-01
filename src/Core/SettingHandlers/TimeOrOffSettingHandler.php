<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Exception;
use Nadybot\Core\{Attributes as NCA, Util};

/**
 * Class to represent a time-or-off setting for Nadybot.
 * This is basically any date time string, or the literal value `'off'`
 */
#[NCA\SettingHandler('time_or_off')]
class TimeOrOffSettingHandler extends SettingHandler {
	/** {@inheritDoc} */
	public function displayValue(string $sender): InlineContent {
		if ($this->row->value === '0' || $this->row->value === '0s') {
			return B::strong('off');
		}
		return B::strong(Util::unixtimeToReadable((int)$this->row->value));
	}

	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			'For this setting you must enter a time value or "off". '.
			"See {budatime} for info on the format of the 'time' parameter.\n\n".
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
		if ($newValue === '0' || strtolower($newValue) === 'off') {
			return '0';
		}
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
