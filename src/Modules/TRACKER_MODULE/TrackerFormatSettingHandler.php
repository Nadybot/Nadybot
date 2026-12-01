<?php declare(strict_types=1);

namespace Nadybot\Modules\TRACKER_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\DBSchema\Player;
use Nadybot\Core\SettingHandlers\SettingHandler;
use Nadybot\Core\Types\{Faction, Profession};

/**
 * Class to represent a setting with a tracker format value for NadyBot
 */
#[NCA\SettingHandler('tracker_format')]
class TrackerFormatSettingHandler extends SettingHandler {
	#[NCA\Inject]
	private TrackerController $trackerController;

	/** Get a displayable representation of the setting */
	public function displayValue(string $sender): InlineContent {
		return $this->example($this->row->value ?? '');
	}

	/** Describe the valid values for this setting */
	public function getDescription(): Content {
		$keywords = [
			'faction' => 'The faction in lower case: clan, neutral, omni',
			'Faction' => 'The faction, first char uppercase: Clan, Neutral, Omni',
			'FACTION' => 'The faction in upper case: CLAN, NEUTRAL, OMNI',
			'name' => 'The name of the character',
			'profession' => 'The profession of the character',
			'prof' => 'The short profession of the character',
			'level' => B::format('The level and alien level in color: <strong>220</strong>/<green>30</green>'),
			'org' => 'Name of the organization, or <no org> if none',
			'org_rank' => 'The rank in the organization, or <no rank> if none',
			'breed' => 'The breed of the character',
			'gender' => "The character's gender in lowercase",
			'Gender' => "The character's gender, first letter uppercase",
			'tl' => "The character's title level",
			'dimension' => "The character's play dimension",
		];
		$list = B::ul();
		foreach ($keywords as $keyword => $description) {
			$list->addItem(B::format('<strong>{keyword}</strong>: {description}', keyword: "{{$keyword}}", description: $description));
		}
		return B::document(
			B::p('For this setting you can set any text using some pre-defined keywords '.
				'that will be replaced with the actual data from the player:'),
			$list,
			B::aoxml(
				"You can change it manually with the command\n\n{syntax}\n\n".
				'Or you can choose from one of the predefined options',
				syntax: $this->saveSyntax('new format'),
			),
		);
	}

	/** Get all options for this setting or null if no options are available */
	public function getOptions(): ?Content {
		if (!strlen($this->row->options??'')) {
			return null;
		}
		$labels = [];
		foreach (explode(';', $this->row->options??'') as $format) {
			$labels[$format] = $this->example($format);
		}
		return B::section('Predefined Options')->add($this->choice($labels));
	}

	/** A log message of the format $format for an example character */
	private function example(string $format): InlineContent {
		return $this->inlineBbml($this->trackerController->getLogMessage($this->getDummyPlayer(), 'Nady', $format));
	}

	private function getDummyPlayer(): Player {
		$player = new Player(
			charid: 1_082_663_656,
			ai_level: 30,
			level: 220,
			name: 'Nady',
			guild: 'Team Rainbow',
			guild_id: 1_329_153,
			gender: 'Female',
			faction: Faction::Clan,
			profession: Profession::Bureaucrat,
			breed: 'Nanomage',
		);
		return $player;
	}
}
