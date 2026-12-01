<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Exception;
use Nadybot\Core\{Attributes as NCA};

/** This setting represents a Unix time stamp integer value */
#[NCA\SettingHandler('timestamp')]
class TimestampSettingHandler extends SettingHandler {
	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you can set any positive integer.\n".
			"To change this setting:\n\n{syntax}",
			syntax: $this->saveSyntax('number'),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws Exception when not a number
	 */
	public function save(string $newValue): string {
		if (ctype_digit($newValue)) {
			return $newValue;
		}
		throw new Exception('You must enter a positive integer for this setting.');
	}

	/** {@inheritDoc} */
	public function displayValue(string $sender): InlineContent {
		$unixTime = (int)($this->getData()->value??'0');
		if ($unixTime === 0) {
			return self::emptyValue();
		}
		return B::strong(B::datetime($unixTime));
	}
}
