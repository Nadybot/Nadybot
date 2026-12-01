<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\ALTS;

use AO\Markup\{Build as B, Document, InlineContent};
use AO\Markup\Builder\TableBuilder;
use AO\Markup\Node\Align;
use AO\Utils;
use Nadybot\Core\{
	Attributes as NCA,
	BuddylistManager,
	DB,
	DBSchema\Player,
	Markup,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	SettingManager,
};
use Nadybot\Core\DBSchema\Alt;
use Nadybot\Core\Types\TemplateFormat;

/**
 * This is a utility class that gets instantiated, when requesting information
 * about a character's alts or main.
 */
class AltInfo {
	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private NickController $nickController;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	/**
	 * @param string                            $main       The nickname of this character
	 * @param array<string,AltValidationStatus> $alts       The list of alts for this character
	 *                                                      Format is [
	 *                                                      name => validated (true) or false
	 *                                                      ]
	 * @param ?string                           $nick       The main char of this character
	 * @param bool                              $nickFilled Internal state tracker whether
	 *                                                      `$nick` being `null` means
	 *                                                      unknown (`false`) or none (`true`)
	 */
	public function __construct(
		public string $main,
		public array $alts=[],
		private ?string $nick=null,
		private bool $nickFilled=false,
	) {
	}

	/** Check if `$sender` is a validated alt or main */
	public function isValidated(string $sender): bool {
		$sender = Utils::normalizeCharacter($sender);
		if ($sender === $this->main) {
			return true;
		}

		if (!isset($this->alts[$sender])) {
			return false;
		}
		return $this->alts[$sender]->validated_by_alt && $this->alts[$sender]->validated_by_main;
	}

	/**
	 * Get a list of all validated alts, and the main of `$sender`.
	 * If `$sender` is not a validated alt of this player, then
	 * only `$sender` is returned.
	 *
	 * @return list<string>
	 */
	public function getAllValidated(string $sender): array {
		if (!$this->isValidated($sender)) {
			return [$sender];
		}
		$arr = [$this->main];
		foreach ($this->alts as $alt => $validated) {
			if ($validated->validated_by_alt && $validated->validated_by_main) {
				$arr []= $alt;
			}
		}
		return $arr;
	}

	/**
	 * Get a list of all validated alts of this character.
	 *
	 * @return list<string>
	 */
	public function getAllValidatedAlts(): array {
		$alts = [];
		foreach ($this->alts as $alt => $status) {
			if ($this->isValidated($alt)) {
				$alts []= $alt;
			}
		}
		return $alts;
	}

	/**
	 * Get a list of all alts requiring validation from this player's main
	 *
	 * @param bool $onlyMine Only include alts added via this bot
	 *
	 * @return list<string>
	 */
	public function getAllMainUnvalidatedAlts(bool $onlyMine=true): array {
		$alts = [];
		foreach ($this->alts as $alt => $status) {
			if ($onlyMine && $status->added_via !== $this->chatBot->char?->name) {
				continue;
			}
			if (!$status->validated_by_main) {
				$alts []= $alt;
			}
		}
		return $alts;
	}

	/**
	 * The alts of this player as a window, and the link to it as the message
	 *
	 * @param bool $compact Only the first 15 alts and no orgs, so the window
	 *                      fits on one page, e.g. in a logon message
	 */
	public function getAltsWindow(bool $compact=false): Document {
		return B::document($this->getAltsLink($compact));
	}

	/**
	 * The link that opens the window with the alts of this player, e.g. for a template
	 *
	 * @param bool $compact Only the first 15 alts and no orgs
	 */
	public function getAltsLink(bool $compact=false): InlineContent {
		if (count($this->alts) === 0) {
			return B::text('No registered alts.');
		}

		$player = $this->playerManager->byName($this->main);
		if (!isset($player)) {
			return B::text('Main character not found.');
		}
		return $this->getAltsLinkForPlayer($player, $compact);
	}

	/**
	 * Get a list of the names of all alts who are online
	 *
	 * @return list<string>
	 */
	public function getOnlineAlts(): array {
		$onlineList = [];

		if ($this->buddylistManager->isOnline($this->main)) {
			$onlineList []= $this->main;
		}

		foreach ($this->alts as $name => $validated) {
			if ($this->buddylistManager->isOnline($name)) {
				$onlineList []= $name;
			}
		}

		return $onlineList;
	}

	/**
	 * Get a list of the names of all our alts
	 *
	 * @return list<string>
	 */
	public function getAllAlts(): array {
		$onlineList = [$this->main, ...array_map('strval', array_keys($this->alts))];

		return $onlineList;
	}

	/** Check if this player has any alts waiting for validation */
	public function hasUnvalidatedAlts(): bool {
		foreach ($this->getAllAlts() as $alt) {
			if (!$this->isValidated($alt)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the validated main for `$sender`. If `$sender` is a non-validated alt,
	 * they will be considered their main.
	 */
	public function getValidatedMain(string $sender): string {
		if ($this->isValidated($sender)) {
			return $this->main;
		}
		return $sender;
	}

	/**
	 * The name, as a `/tell` link if `$name` is online
	 *
	 * @param string $name   The name of the character
	 * @param ?bool  $online Whether `$name` is currently online
	 */
	public function formatCharName(string $name, ?bool $online): InlineContent {
		if ($online) {
			return B::client("/tell {$name}", $name);
		}
		return B::text($name);
	}

	/**
	 * The online status: `Online`, or nothing if offline
	 *
	 * @param ?bool $online Is the character online
	 */
	public function formatOnlineStatus(?bool $online): ?InlineContent {
		return $online ? B::on('Online') : null;
	}

	/** Get the nick name of the player, or `null` if none set */
	public function getNick(): ?string {
		if ($this->nickFilled === false) {
			$this->nick = $this->nickController->getNickname($this->main);
			$this->nickFilled = true;
		}
		return $this->nick;
	}

	/** The nick name of the player in the format of the nick_format setting, or `null` if none set */
	public function getDisplayNick(): ?InlineContent {
		$nick = $this->getNick();
		if (!isset($nick)) {
			return null;
		}
		return $this->markup->renderTemplate(
			$this->nickController->nickFormat,
			TemplateFormat::AoXml,
			['nick' => $nick, 'main' => $this->main],
		);
	}

	/**
	 * The window with the list of all the alts
	 *
	 * @param Player $player  The main character
	 * @param bool   $compact Only the first 15 alts and no orgs
	 */
	protected function getAltsLinkForPlayer(Player $player, bool $compact): InlineContent {
		$profDisplay = $this->settingManager->getInt('alts_profession_display')??1;
		$showOrg = !$compact && $this->settingManager->getBool('alts_show_org') === true;

		$table = B::table();
		$this->addRow($table, $this->main, $player, $profDisplay, $showOrg, true);

		$alts = $this->db->table(Alt::getTable(), 'a')
			->where('a.main', $this->main)
			->asObj(AltPlayer::class)
			->filter(static fn (AltPlayer $alt): bool => $alt->alt !== $alt->main);
		$altNames = array_values(array_unique($alts->pluckStrings('alt')->toArray()));
		$playerDataByAlt = $this->playerManager
			->searchByNames($this->db->getDim(), ...$altNames)
			->keyByString('name');
		$alts->each(static function (AltPlayer $alt) use ($playerDataByAlt): void {
			$alt->player = $playerDataByAlt->get($alt->alt);
		});
		if ($this->settingManager->get('alts_sort') === 'level') {
			$alts = $alts->sortBy('alt')
				->sortByDesc('player.ai_level')
				->sortByDesc('player.level');
		} elseif ($this->settingManager->get('alts_sort') === 'name') {
			$alts = $alts->sortBy('alt');
		}
		$count = $alts->count() + 1;
		if ($compact) {
			$alts = $alts->slice(0, 15);
		}
		foreach ($alts as $row) {
			/** @var AltPlayer $row */
			$validated = ($row->validated_by_alt ?? false) && ($row->validated_by_main ?? false);
			$this->addRow($table, $row->alt, $row->player, $profDisplay, $showOrg, $validated);
		}

		$nick = $this->getDisplayNick();
		$owner = $nick ?? $this->main;
		$title = isset($nick) ? $this->markup->plain($nick) : $this->main;
		$window = B::window("Alts of {$title} ({$count})")->add($table);
		if ($compact && $count > $alts->count() + 1) {
			$window->add(B::format('(+{more} more)', more: $count - $alts->count() - 1));
		}
		return $window->link(B::format('Alts of {owner} ({count})', owner: $owner, count: $count));
	}

	/** Add the row of the character $name to the alts table */
	private function addRow(TableBuilder $table, string $name, ?Player $player, int $profDisplay, bool $showOrg, bool $validated): void {
		$online = $this->buddylistManager->isOnline($name);
		$profession = $player?->profession;

		$icon = null;
		if ($profDisplay & 1) {
			$icon = isset($profession)
				? B::img('tdb:GFX_GUI_ICON_PROFESSION_' . $profession->toNumber())
				: B::img('tdb:GFX_GUI_WINDOW_QUESTIONMARK');
		}

		$extraInfo = [];
		if ($profDisplay & 2 && isset($profession)) {
			$extraInfo []= $profession->short();
		}
		if ($profDisplay & 4 && isset($profession)) {
			$extraInfo []= $profession->value;
		}
		if ($showOrg && isset($player)) {
			$org = ($player->guild ?? '') !== '' ? $player->guild : $player->faction->value;
			$extraInfo []= B::style($player->faction->lower(), $org);
		}

		$info = B::join([
			$this->formatCharName($name, $online),
			count($extraInfo) ? B::join($extraInfo) : null,
			$this->formatOnlineStatus($online),
			$validated ? null : B::red('not validated'),
		], separator: ' - ');

		$table->addRow(...array_values(array_filter([
			B::td(B::strong($player->level ?? 0), align: Align::Right),
			B::td(B::green($player->ai_level ?? 0), align: Align::Right),
			($profDisplay & 1) ? B::td($icon) : null,
			B::td($info),
		])));
	}
}
