<?php declare(strict_types=1);

namespace Nadybot\Core\DBSchema;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	Attributes\JSON,
	DBTable,
	Registry,
	Safe,
	Types\Faction,
	Types\Profession,
};
use Nadybot\Core\Attributes\DB\{PK, Shared, Table};
use Nadybot\Core\Config\BotConfig;

/**
 * This represents the data the bot stores about a player in the cache and database
 */
#[Table(name: 'players', shared: Shared::Yes)]
class Player extends DBTable {
	/**
	 * In which dimension (RK server) is this character?
	 * * 4: test live
	 * * 5: Runi-Ka
	 * * 6: RK19
	 */
	#[PK] public int $dimension;

	/**
	 * @param int         $charid        The character ID as used by Anarchy Online
	 * @param string      $name          The character's name as it appears in the game
	 * @param ?int        $dimension     In which dimension (RK server) is this character? 4 for test, 5 for RK5, 6 for RK19
	 * @param string      $firstname     The character's first name (the name before $name)
	 * @param string      $lastname      The character's last name (the name after $name)
	 * @param ?int        $level         What level (1-220) is the character or null if unknown
	 * @param string      $breed         Any of Nano, Solitus, Atrox or Opifex. Also empty string if unknown
	 * @param string      $gender        Male, Female, Neuter or an empty string if unknown
	 * @param Faction     $faction       Omni, Clan, or Neutral
	 * @param ?Profession $profession    The profession of this character, or `null` if unknown
	 * @param string      $prof_title    The title-level title for the profession of this player For example "The man", "Don" or empty if unknown.
	 * @param string      $ai_rank       The name of the ai_level as a rank or empty string if unknown
	 * @param ?int        $ai_level      AI level of this player or null if unknown
	 * @param ?int        $guild_id      The id of the org this player is in or null if none or unknown
	 * @param ?string     $guild         The name of the org this player is in or null if none/unknown
	 * @param ?string     $guild_rank    The name of the rank the player has in their org (Veteran, Apprentice) or null if not in an org or unknown
	 * @param ?int        $guild_rank_id The numeric rank of the player in their org or null if not in an org/unknown
	 * @param ?int        $head_id       Which head is the player using
	 * @param ?int        $pvp_rating    Numeric PvP-rating of the player (1-7) or null if unknown
	 * @param ?string     $pvp_title     Name of the player's PvP title derived from their $pvp_rating or null if unknown
	 * @param string      $source        Source of the information
	 * @param ?int        $last_update   Unix timestamp of the last update of these data
	 */
	public function __construct(
		public int $charid,
		#[PK] public string $name,
		?int $dimension=null,
		#[JSON\Name('first_name')] public string $firstname='',
		#[JSON\Name('last_name')] public string $lastname='',
		public ?int $level=null,
		public string $breed='',
		public string $gender='',
		public Faction $faction=Faction::Unknown,
		public ?Profession $profession=Profession::Unknown,
		public string $prof_title='',
		public string $ai_rank='',
		public ?int $ai_level=null,
		#[JSON\Name('org_id')] public ?int $guild_id=null,
		#[JSON\Name('org')] public ?string $guild='',
		#[JSON\Name('org_rank')] public ?string $guild_rank='',
		#[JSON\Name('org_rank_id')] public ?int $guild_rank_id=null,
		public ?int $head_id=null,
		public ?int $pvp_rating=null,
		public ?string $pvp_title=null,
		#[JSON\Ignore] public string $source='',
		public ?int $last_update=null,
	) {
		$this->dimension = $dimension ?? Registry::getInstance(BotConfig::class)->main->dimension;
	}

	/** Get the pronoun (he/she/they) */
	public function getPronoun(): string {
		if (strtolower($this->gender) === 'female') {
			return 'she';
		}
		if (strtolower($this->gender) === 'male') {
			return 'he';
		}
		return 'they';
	}

	/** Get the is/are for he/she/they */
	public function getIsAre(): string {
		if (strtolower($this->gender) === 'female') {
			return 'is';
		}
		if (strtolower($this->gender) === 'male') {
			return 'is';
		}
		return 'are';
	}

	/**
	 * Render a text with pronoun/attribute substitution
	 *
	 * Parses text like "%They% %are% currently level %level%/%ai_level%."
	 * The first letter is always lower-cased, unless you give it with the first letter
	 * in uppercase. So "%Faction%" is "Clan" and "%faction%" is "clan"
	 *
	 * @param string $text The text to parse
	 *
	 * @return string The rendered text
	 */
	public function text(string $text): string {
		$pronouns = [
			'male' => [
				'they' => 'he',
				'them' => 'him',
				'their' => 'his',
				'theirs' => 'his',
				'themselves' => 'himself',
				'have' => 'has',
				'are' => 'is',
			],
			'female' => [
				'they' => 'she',
				'them' => 'her',
				'their' => 'her',
				'theirs' => 'hers',
				'themselves' => 'herself',
				'have' => 'has',
				'are' => 'is',
			],
		];
		$gender = strtolower($this->gender);
		$text = Safe::pregReplaceCallback(
			'/%([a-z:_A-Z]+)%/',
			function (array $matches) use ($pronouns, $gender): string {
				$pronoun = $matches[1];
				$choices = explode(':', $pronoun);
				if (count($choices) === 2) {
					return $choices[($gender === 'neuter') ? 0 : 1];
				}
				$lc = strtolower($pronoun);
				if (!isset($pronouns[$gender][$lc])) {
					$result = match ($lc) {
						'charid' => (string)$this->charid,
						'name' => $this->name,
						'dimension' => (string)$this->dimension,
						'firstname' => $this->firstname,
						'lastname' => $this->lastname,
						'level' => (string)$this->level,
						'breed' => $this->breed,
						'gender' => $this->gender,
						'faction' => $this->faction->value,
						'profession' => $this->profession?->value,
						'prof_title' => $this->prof_title,
						'ai_rank' => $this->ai_rank,
						'ai_level' => isset($this->ai_level) ? (string)$this->ai_level : null,
						'guild_id' => isset($this->guild_id) ? (string)$this->guild_id : null,
						'guild' => $this->guild,
						'guild_rank' => $this->guild_rank,
						'guild_rank_id' => isset($this->guild_rank_id) ? (string)$this->guild_rank_id : null,
						'head_id' => isset($this->head_id) ? (string)$this->head_id : null,
						'pvp_rating' => isset($this->pvp_rating) ? (string)$this->pvp_rating : null,
						'pvp_title' => $this->pvp_title,
						'source' => $this->source,
						'last_update' => isset($this->last_update) ? (string)$this->last_update : null,
						default => $pronoun,
					};
					$result = lcfirst($result ?? '');
				} else {
					$result = $pronouns[$gender][$lc];
				}
				if (ord(substr($pronoun, 0, 1)) < 97) {
					return ucfirst($result);
				}
				return $result;
			},
			$text
		);
		return $text;
	}

	/**
	 * The placeholders of templates that describe this character
	 *
	 * The ones starting with "c-" are markup, the others are text.
	 *
	 * @param string $prefix A prefix for the names, e.g. "att-" for {att-name} and {c-att-name}
	 *
	 * @return array<string,null|string|int|InlineContent>
	 */
	public function getTokens(string $prefix=''): array {
		$tokens = [
			"{$prefix}name" => $this->name,
			"c-{$prefix}name" => B::strong($this->name),
			"{$prefix}first-name" => $this->firstname,
			"{$prefix}last-name" => $this->lastname,
			"{$prefix}level" => $this->level,
			"c-{$prefix}level" => isset($this->level) ? B::strong($this->level) : null,
			"{$prefix}ai-level" => $this->ai_level,
			"c-{$prefix}ai-level" => isset($this->ai_level) ? B::green($this->ai_level) : null,
			"{$prefix}prof" => $this->profession?->value,
			"c-{$prefix}prof" => isset($this->profession) ? B::strong($this->profession->value) : null,
			"{$prefix}profession" => $this->profession?->value,
			"c-{$prefix}profession" => isset($this->profession) ? B::strong($this->profession->value) : null,
			"{$prefix}org" => $this->guild,
			"c-{$prefix}org" => isset($this->guild) ? B::style($this->faction->lower(), $this->guild) : null,
			"{$prefix}org-rank" => $this->guild_rank,
			"{$prefix}breed" => $this->breed,
			"c-{$prefix}breed" => B::strong($this->breed),
			"{$prefix}faction" => $this->faction->value,
			"c-{$prefix}faction" => B::style($this->faction->lower(), $this->faction->value),
			"{$prefix}gender" => $this->gender,
			"{$prefix}whois" => $this->getInfo(),
			"{$prefix}short-prof" => null,
			"c-{$prefix}short-prof" => null,
		];

		if (isset($this->profession)) {
			$abbr = $tokens["{$prefix}short-prof"] = $this->profession->short();
			$tokens["c-{$prefix}short-prof"] = B::strong($abbr);
		}
		return $tokens;
	}

	/** A one-liner with information about this character */
	public function getInfo(bool $showFirstAndLastName=true): InlineContent {
		$guild = (isset($this->guild) && strlen($this->guild))
			? B::format(', {rank} of {org}', rank: $this->guild_rank, org: B::style($this->faction->lower(), $this->guild))
			: ', Not in a guild';
		return B::format(
			'{first}<strong>"{name}"</strong> {last}(<strong>{level}</strong>/<green>{ai}</green>, '.
			'{gender} {breed} <strong>{profession}</strong>, {faction}{guild})',
			first: ($showFirstAndLastName && strlen($this->firstname)) ? "{$this->firstname} " : null,
			name: $this->name,
			last: ($showFirstAndLastName && strlen($this->lastname)) ? "{$this->lastname} " : null,
			level: $this->level,
			ai: $this->ai_level,
			gender: $this->gender,
			breed: $this->breed,
			profession: $this->profession?->value,
			faction: B::style($this->faction->lower(), $this->faction->value),
			guild: $guild,
		);
	}
}
