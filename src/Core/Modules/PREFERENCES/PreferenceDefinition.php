<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\PREFERENCES;

/** A registered preference */
final readonly class PreferenceDefinition {
	/**
	 * @param string  $name         The name of the preference, in kebab-case
	 * @param bool    $perCharacter true if every character has their own value,
	 *                              false if it is stored for the main of the player
	 * @param ?string $setting      The setting that is the bot's default, if any
	 */
	public function __construct(
		public string $name,
		public bool $perCharacter,
		public ?string $setting=null,
	) {
	}

	/** Is $other the same definition? */
	public function equals(self $other): bool {
		return $this->name === $other->name
			&& $this->perCharacter === $other->perCharacter
			&& $this->setting === $other->setting;
	}
}
