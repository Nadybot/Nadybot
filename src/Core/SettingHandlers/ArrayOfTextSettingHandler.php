<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{Attributes as NCA, Text};

/** Class to represent a setting with a text value for NadyBot */
#[NCA\SettingHandler('text[]')]
class ArrayOfTextSettingHandler extends SettingHandler {
	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::aoxml(
			"For this setting you can enter any amount of text values you want, separated by a pipe (|)\n".
			"To change this setting:\n\n{syntax}\n\n".
			"To set an empty value:\n\n{clear} [{link}]",
			syntax: $this->saveSyntax('text'),
			clear: B::format('<strong>/tell <myname/> settings save {name} ---</strong>', name: $this->row->name),
			link: B::cmd("settings save {$this->row->name} ---", 'clear'),
		);
	}

	/** {@inheritDoc} */
	public function save(string $newValue): string {
		if ($newValue === '---') {
			$newValue = '';
		}
		return $newValue;
	}

	/** Get a displayable representation of the setting */
	public function displayValue(string $sender): InlineContent {
		if (strlen($this->row->value??'') === 0) {
			return self::emptyValue();
		}
		return B::join(
			array_map(B::strong(...), explode('|', $this->row->value ?? '')),
			separator: ', ',
			last: ' and ',
		);
	}
}
