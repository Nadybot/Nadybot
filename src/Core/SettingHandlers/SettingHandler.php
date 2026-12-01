<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\ChoiceBuilder;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	DBSchema\Setting,
	Markup,
	Types\AccessLevel,
	Types\SettingMode
};

/**
 * This is the abstract base class for all setting handlers.
 * It provides everything needed to validate saved values,
 * display current value(s), display possible values, etc.
 */
abstract class SettingHandler {
	#[NCA\Inject]
	protected Markup $markup;

	#[NCA\Inject]
	private AccessManager $accessManager;

	/** Construct a new handler out of a given database row */
	public function __construct(
		protected Setting $row
	) {
	}

	/** Check if this setting can be changed by the user */
	public function isEditable(): bool {
		return $this->row->mode === SettingMode::Edit;
	}

	/** Can the user of the given command context see the clear text value of this setting? */
	public function canViewValue(CmdContext $context): bool {
		if ($this->row->confidential !== true) {
			return true;
		}
		if (!$context->isDM()) {
			return false;
		}
		$alToChange = $this->row->access_level ?? AccessLevel::Superadmin;
		return $this->accessManager->checkAccess($context->char->name, $alToChange);
	}

	/** Get the low level data setting object */
	public function getData(): Setting {
		return $this->row;
	}

	/** Get a link to change this setting's value */
	public function getModifyLink(): InlineContent {
		return B::cmd("settings change {$this->row->name}", 'modify');
	}

	/** Get a displayable representation of the setting */
	public function displayValue(string $sender): InlineContent {
		if (!isset($this->row->value)) {
			return self::emptyValue();
		}
		if (!isset($this->row->intoptions) || $this->row->intoptions === '') {
			return B::strong($this->row->value);
		}
		$label = $this->optionsByValue()[$this->row->value] ?? null;
		return isset($label) ? B::strong($label) : self::emptyValue();
	}

	/** Get all options for this setting or null if no options are available */
	public function getOptions(): ?Content {
		if (!strlen($this->row->options??'')) {
			return null;
		}
		return B::section('Predefined Options')->add($this->choice($this->optionsByValue()));
	}

	/** Change this setting to $newValue */
	public function save(string $newValue): string {
		return $newValue;
	}

	/** Get a description of the setting */
	abstract public function getDescription(): Content;

	/**
	 * BBML that is stored in a setting (colours, templates), as inline content
	 *
	 * Line breaks become spaces, so the value fits on one line.
	 */
	protected function inlineBbml(string $bbml): InlineContent {
		$bbml = str_replace("\n", ' ', $bbml);
		return $this->markup->inlineBbml($bbml) ?? B::text(strip_tags($bbml));
	}

	/**
	 * A choice that saves the chosen value, with the current value selected
	 *
	 * @param iterable<string|int,null|string|InlineContent> $labels The labels by value
	 */
	protected function choice(iterable $labels): ChoiceBuilder {
		$choice = B::choice("settings save {$this->row->name}");
		foreach ($labels as $value => $label) {
			$choice->addOption($value, $label, selected: (string)$value === $this->row->value);
		}
		return $choice;
	}

	/** How an empty value is shown */
	protected static function emptyValue(string $text='<empty>'): InlineContent {
		return B::grey($text);
	}

	/**
	 * How to change the setting with a command, e.g. "/tell Bot settings save name <text>"
	 *
	 * @param string $what What to enter, like "text" or "number"
	 */
	protected function saveSyntax(string $what): InlineContent {
		return B::format(
			'<strong>/tell <myname/> settings save {name} <i>{what}</i></strong>',
			name: $this->row->name,
			what: $what,
		);
	}

	/**
	 * The options of this setting, their labels by their values
	 *
	 * @return array<string,string>
	 */
	protected function optionsByValue(): array {
		$options = explode(';', $this->row->options ?? '');
		if (!strlen($this->row->intoptions ?? '')) {
			return array_combine($options, $options);
		}
		return array_combine(explode(';', $this->row->intoptions ?? ''), $options);
	}
}
