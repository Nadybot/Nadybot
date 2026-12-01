<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{Attributes as NCA};
use Nadybot\Core\DBSchema\Setting;

/** Class to represent a setting with a bool value for NadyBot */
#[NCA\SettingHandler('bool')]
class BoolSettingHandler extends OptionsSettingHandler {
	/** Construct a new handler out of a given database row */
	public function __construct(Setting $row) {
		$row->options = 'true;false';
		$row->intoptions = '1;0';
		parent::__construct($row);
	}

	public function getModifyLink(): InlineContent {
		if ($this->row->value === '1') {
			return B::cmd("settings save {$this->row->name} 0", 'disable');
		}
		return B::cmd("settings save {$this->row->name} 1", 'enable');
	}

	/** {@inheritDoc} */
	public function getDescription(): Content {
		return B::p('This option can only be turned on and off.');
	}
}
