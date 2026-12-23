<?php declare(strict_types=1);

namespace Nadybot\Core\Attributes;

use Attribute;

/**
 * This is a preference: a value each character or player stores for themselves
 *
 * On a setting property, the setting is the bot's default of the preference, and
 * its allowed values are the ones of the setting. On the class, it registers a
 * preference without a default.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
class Preference {
	/**
	 * @param string $name         The name of the preference, in kebab-case
	 * @param bool   $perCharacter true if every character has their own value,
	 *                             false if the value belongs to the player: it is
	 *                             stored for the main and shared by all their alts;
	 *                             changing it for an existing preference needs a
	 *                             migration that moves the stored values
	 */
	public function __construct(
		public string $name,
		public bool $perCharacter,
	) {
	}
}
