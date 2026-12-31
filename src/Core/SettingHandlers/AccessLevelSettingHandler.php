<?php declare(strict_types=1);

namespace Nadybot\Core\SettingHandlers;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Core\Modules\CONFIG\ConfigController;
use Nadybot\Core\Types\AccessLevel;

/**
 * Class to represent a setting with an access level value for NadyBot
 */
#[NCA\SettingHandler('rank')]
class AccessLevelSettingHandler extends SettingHandler {
	#[NCA\Inject]
	private ConfigController $configController;

	/** {@inheritDoc} */
	public function getDescription(): Content {
		$labels = [];
		foreach ($this->configController->getValidAccessLevels() as $rank) {
			if ($rank->enabled) {
				$labels[$rank->value] = $rank->name;
			}
		}
		return B::document(
			B::p('For this setting you need to choose one of the available access levels:'),
			$this->choice($labels),
		);
	}

	/** @throws UserException when the rank is invalid */
	public function save(string $newValue): string {
		$accessLevel = AccessLevel::tryFromName($newValue);
		if (!isset($accessLevel)) {
			throw new UserException(B::format('<kbd>{value}</kbd> is not a valid access level.', value: $newValue));
		}
		return $accessLevel->value;
	}

	/** {@inheritDoc} */
	public function displayValue(string $sender): InlineContent {
		$value = $this->row->value ?? 'all';
		$accessLevel = AccessLevel::fromName($value);
		return B::strong($accessLevel->displayNameUC());
	}
}
