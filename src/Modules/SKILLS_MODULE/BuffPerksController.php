<?php declare(strict_types=1);

namespace Nadybot\Modules\SKILLS_MODULE;

use function Amp\async;
use function Amp\ByteStream\splitLines;

use AO\Markup\{Build as B, Document};
use AO\Markup\Builder\{DtBuilder, SectionBuilder};
use AO\Markup\Node\ItemShow;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	Filesystem,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	Safe,
	SettingManager,
	Types\AccessLevel,
	Types\CommandReply,
	Types\Profession,
	Types\SettingMode,
	Types\Skill,
	Types\Status,
};
use Nadybot\Modules\ITEMS_MODULE\{
	ExtBuff,
	ItemsController,
	ItemsImportedEvent,
};
use Nadybot\Modules\NANO_MODULE\NanoController;
use Psr\Log\LoggerInterface;

use Throwable;

/**
 * @author Tyrence (RK2)
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Perks'),
	NCA\DefineCommand(
		command: 'perks',
		accessLevel: AccessLevel::Guest,
		description: 'Show buff perks',
	)
]
class BuffPerksController extends ModuleInstance {
	public const string ALIEN_INVASION = 'ai';
	public const string SHADOWLANDS = 'sl';

	/** DB version of perks */
	#[NCA\Setting\Timestamp(mode: SettingMode::NoEdit)]
	public int $perksDBVersion = 0;

	/** @var Collection<string,Perk> */
	public Collection $perks;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private NanoController $nanoController;

	#[NCA\Setup]
	public function setup(): void {
		async($this->initPerksDatabase(...))->catch(Nadybot::asyncErrorHandler(...));
	}

	/** Link the perk actions to their items again, they were missing if the item data came later */
	#[NCA\HandlesEvent(defaultStatus: Status::Enabled)]
	public function itemsImportedEvent(ItemsImportedEvent $event): void {
		$this->initPerksDatabase();
	}

	/** See which perks are available for your level and profession */
	#[NCA\HandlesCommand('perks')]
	public function buffPerksNoArgsCommand(CmdContext $context): void {
		$whois = $this->playerManager->byName($context->char->name);
		if (!isset($whois) || !isset($whois->profession) || !isset($whois->level)) {
			$context->reply(B::formatError('Could not retrieve whois info for you.'));
			return;
		}
		$this->showPerks($whois->profession, $whois->level, $whois->breed, null, $context);
	}

	/**
	 * See which perks are available for a given level and profession
	 *
	 * If you give a search string, it will search for perks buffing this skill/attribute
	 */
	#[NCA\HandlesCommand('perks')]
	public function buffPerksLevelFirstCommand(
		CmdContext $context,
		int $level,
		Profession $prof,
		?string $search
	): void {
		$this->showPerks($prof, $level, null, $search, $context);
	}

	/**
	 * See which perks are available for a given level and profession
	 *
	 * If you give a search string, it will search for perks buffing this skill/attribute
	 */
	#[NCA\HandlesCommand('perks')]
	public function buffPerksProfFirstCommand(
		CmdContext $context,
		Profession $prof,
		int $level,
		?string $search
	): void {
		$this->showPerks($prof, $level, null, $search, $context);
	}

	/** Show detailed information for all of a perk's levels */
	#[NCA\HandlesCommand('perks')]
	public function showPerkCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('show')] string $action,
		string $perkName
	): void {
		$perk = $this->perks->first(static function (Perk $perk) use ($perkName): bool {
			return strcasecmp($perk->name, $perkName) === 0;
		});
		if (!isset($perk)) {
			$context->reply(B::formatError(
				'Could not find any perk {perk}.',
				perk: B::kbd($perkName),
			));
			return;
		}
		$context->reply($this->renderPerk($perk));
	}

	/** Render a single perk into a window */
	public function renderPerk(Perk $perk): Document {
		$blocks = [];
		foreach ($perk->levels as $level) {
			if (!isset($level->aoid)) {
				continue;
			}
			$blocks []= $this->renderPerkLevel($perk, $level, $level->aoid ?? 0);
			$blocks []= B::pagebreak();
		}
		array_pop($blocks);
		return B::window("Details for the perk '{$perk->name}'")->add(...$blocks)->asDocument();
	}

	/** Render a single level of a perk as a section */
	public function renderPerkLevel(Perk $perk, PerkLevel $level, int $aoid): SectionBuilder {
		$perkItem = B::item($aoid, $aoid, $level->perk_level, 'details');
		$section = B::section(B::text($perk->name, ' ', $level->perk_level, ' [', $perkItem, ']'));
		if (count($level->professions) >= 14) {
			$profName = 'Professions';
			$profValue = 'All';
		} elseif (count($level->professions) === 1) {
			$profName = 'Profession';
			$profValue = $level->professions[0];
		} else {
			$profName = 'Professions';
			$profValue = B::join($level->professions, ', ');
		}
		$dl = B::dl()
			->add(
				B::dt($profName)->add(B::dd($profValue)),
				B::dt('Level')->add(B::dd($level->required_level)),
			);
		$buffs = $this->buffHashToCollection($level->buffs);
		foreach ($buffs as $buff) {
			$dl->add($this->renderBuffField($buff));
		}
		$resistances = $this->resistanceHashToCollection($level->resistances);
		foreach ($resistances as $res) {
			$dl->add(
				B::dt('Resist ' . $res->nanoline->name)->add(B::dd($res->amount . '%'))
			);
		}
		if (isset($level->action->aodb)) {
			$aodb = $level->action->aodb;
			$ql = $aodb->getLowQL();
			$name = $aodb->getNameAtQL($ql);
			$action = B::dd(B::item($aodb->lowid, $aodb->highid, $ql, $name));
			if ($level->action->scaling) {
				$action = B::dd(B::item($aodb->lowid, $aodb->highid, $ql, $name), note: '(scaling)');
			}
			$dl->add(
				B::dt('Add Action')->add(
					$action,
					B::dd(B::item($aodb->lowid, $aodb->highid, $ql, icon: $aodb->getIconID(), show: ItemShow::Icon)),
				)
			);
		}
		return $section->add($dl);
	}

	/** The title of the perk overview window */
	public function getPerkListTitle(int $level, Profession $profession, ?Skill $skill, int $count): string {
		$buffText = isset($skill) ? " buffing {$skill->fullName()}" : '';
		return "Perks for a level {$level} {$profession->value}{$buffText} ({$count})";
	}

	/** Render a group of PerkAggregates as a section */
	public function renderPerkAggGroup(string $name, PerkAggregate ...$perks): SectionBuilder {
		$blocks = [];
		foreach ($perks as $perk) {
			if ($blocks !== []) {
				$blocks []= B::pagebreak();
			}
			$blocks = array_merge($blocks, $this->renderPerkEntry($perk));
		}
		$section = B::section($name)->add(...$blocks);
		return $section;
	}

	/**
	 * Render one aggregated perk entry: its row, description and sub-lines
	 *
	 * @return list<\AO\Markup\Content>
	 */
	public function renderPerkEntry(PerkAggregate $perk): array {
		$nameLevel = B::text($perk->name, ' ', $perk->max_level);
		$colored = $perk->expansion === static::ALIEN_INVASION
			? B::aicolor($nameLevel)
			: B::slcolor($nameLevel);

		$subBlocks = [];
		$buffs = $this->buffHashToCollection($perk->buffs);
		$resistances = $this->resistanceHashToCollection($perk->resistances);
		$actions = array_values(array_filter(
			$perk->actions,
			static fn (PerkLevelAction $action): bool => isset($action->aodb),
		));
		if (isset($perk->description)) {
			$subBlocks []= B::p(B::i(B::join(
				explode("\n", $perk->description),
				B::br(),
			)));
		}
		if ($buffs->count() || $resistances->count() || count($actions)) {
			$dl = B::dl();
			foreach ($buffs as $buff) {
				$dl->add($this->renderBuffField($buff));
			}
			foreach ($resistances as $resistance) {
				$dl->add(
					B::dt('Resist ' . $resistance->nanoline->name)->add(
						B::dd($resistance->amount . '%')
					)
				);
			}
			foreach ($actions as $action) {
				$dl->add(
					$this->renderPerkAction($action)
				);
			}
			$subBlocks []= $dl;
		}

		if ($subBlocks === []) {
			return [
				B::p(
					$colored,
					' [',
					B::cmd("perks show {$perk->name}", 'details'),
					']',
				),
			];
		}
		return [
			B::p(
				$colored,
				' [',
				B::cmd("perks show {$perk->name}", 'details'),
				']',
			),
			B::indent(...$subBlocks),
		];
	}

	/**
	 * Filter a perk list $perks to only show breed-specific perks for $breed
	 *
	 * @param iterable<Perk> $perks
	 *
	 * @return list<Perk>
	 */
	protected function filterBreedPerks(iterable $perks, string $breed): array {
		$result = [];
		foreach ($perks as $perk) {
			if (
				Safe::pregMatches('/(Primary|Secondary) Genome/', $perk->name)
				&& !Safe::pregMatches("/^{$breed}/", $perk->name)
			) {
				continue;
			}
			$result []= $perk;
		}
		return $result;
	}

	/**
	 * Filter a perk list $perks to only show those buffing $skill
	 *
	 * @param Perk[] $perks
	 *
	 * @return list<Perk>
	 */
	protected function filterPerkBuff(array $perks, Skill $skill): array {
		// Filter out all perks that don't buff anything in $skill
		/** @var list<Perk> */
		$result = array_values(array_filter(
			$perks,
			static function (Perk $perk) use ($skill): bool {
				// Delete all buffs except for the searched skill
				foreach ($perk->levels as &$level) {
					// @mago-expect analysis:clone-inside-loop
					$level = clone $level;
					$level->resistances = [];
					$level->action = null;
					if (($level->buffs[$skill->value]??0) > 0) {
						$level->buffs = [$skill->value => $level->buffs[$skill->value]];
					} else {
						$level->buffs = [];
					}
				}
				// Completely delete all perk levels not buffing the searched skill
				$perk->levels = array_filter(
					$perk->levels,
					static function (PerkLevel $level): bool {
						return count($level->buffs) > 0;
					}
				);
				return count($perk->levels) > 0;
			}
		));
		return $result;
	}

	/**
	 * Show all perks for $profession at $level, optionally only searching for
	 * a specific buff to the skill $search
	 *
	 * @param Profession   $profession Name of the profession
	 * @param int          $level      Level of the character
	 * @param null|string  $search     Name of the skill to search for
	 * @param CommandReply $sendto     Where to send the output to
	 */
	protected function showPerks(Profession $profession, int $level, ?string $breed, ?string $search, CommandReply $sendto): void {
		$skill = null;
		if ($search !== null) {
			$skills = (new Collection(Skill::getMatching($search)))
				->sortUsing(static fn (Skill $s): string => $s->fullName());
			$count = count($skills);
			if ($count === 0) {
				$sendto->reply(B::formatError(
					'No skill {search} found.',
					search: B::kbd($search),
				));
				return;
			}
			if ($count > 1) {
				$sendto->reply(
					B::window("Matches for {$search} ({$count})")->add(
						B::section('Choose a skill')->add(
							B::ul()->add(...$this->getSkillChoices($level, $profession, ...$skills))
						)
					)->asDocument()
				);
				return;
			}
			$skill = $skills[0];
		}
		$perks = $this->perks->filter(static function (Perk $perk) use ($profession, $level): bool {
			return in_array($profession->value, $perk->levels[1]->professions, true)
				&& $perk->levels[1]->required_level <= $level;
		});
		$perks = $perks->map(static function (Perk $perk) use ($profession, $level): Perk {
			$p = clone $perk;
			$p->levels = (new Collection($p->levels))->filter(
				static function (PerkLevel $pl) use ($profession, $level): bool {
					return in_array($profession->value, $pl->professions, true)
						&& $pl->required_level <= $level;
				}
			)->toArray();
			return $p;
		})->toArray();
		if (isset($skill)) {
			$perks = $this->filterPerkBuff($perks, $skill);
		}
		if (isset($breed)) {
			$perks = $this->filterBreedPerks($perks, $breed);
		}

		$perks = array_map($this->aggregatePerk(...), $perks);
		if (!count($perks)) {
			$sendto->reply(B::formatError(
				'Could not find any perks for level {level} {profession}.',
				level: B::strong($level),
				profession: B::strong($profession->value),
			));
			return;
		}

		/** @var array<string,list<PerkAggregate>> */
		$perkGroups = [
			'Profession Perks' => [],
			'Group Perks' => [],
			'General Perks' => [],
		];
		foreach ($perks as $perk) {
			$count = count($perk->professions);
			if ($count === 1) {
				$perkGroups['Profession Perks'] []= $perk;
			} elseif ($count > 13) {
				$perkGroups['General Perks'] []= $perk;
			} else {
				$perkGroups['Group Perks'] []= $perk;
			}
		}
		$window = B::window($this->getPerkListTitle($level, $profession, $skill, count($perks)));
		foreach ($perkGroups as $name => $perks2) {
			usort(
				$perks2,
				static function (PerkAggregate $o1, PerkAggregate $o2): int {
					return strcmp($o1->name, $o2->name);
				}
			);
			if (count($perks2)) {
				$window->add($this->renderPerkAggGroup($name, ...$perks2));
			}
		}
		$sendto->reply($window->asDocument());
	}

	/**
	 * One `[command]` list entry per matching skill
	 *
	 * @return list<\AO\Markup\Builder\LiBuilder>
	 */
	protected function getSkillChoices(int $level, Profession $profession, Skill ...$skills): array {
		$choices = [];
		foreach ($skills as $skill2) {
			$choices []= B::li(B::cmd(
				"perks {$level} {$profession->value} {$skill2->fullName()}",
				$skill2->fullName(),
			));
		}
		return $choices;
	}

	/** The buff field of a skill: `Skill +NN` with the skill's unit, if it has one */
	protected function renderBuffField(ExtBuff $buff): DtBuilder {
		$amount = ($buff->amount >= 0 ? '+' : '') . $buff->amount;
		$unit = $buff->skill->unit();
		$value = $unit === '' ? B::dd($amount) : B::dd($amount, unit: $unit);
		return B::dt($buff->skill->fullName())->add($value);
	}

	/** The Add Action field of an aggregated perk */
	protected function renderPerkAction(PerkLevelAction $action): DtBuilder {
		$aodb = $action->aodb;
		$value = isset($aodb)
			? B::item($aodb->lowid, $aodb->highid, $aodb->getLowQL(), $aodb->getNameAtQL($aodb->getLowQL()))
			: null;
		$dd = $action->scaling ? B::dd($value, note: '(scaling)') : B::dd($value);
		return B::dt('Add Action at ' . $action->perk_level)->add($dd);
	}

	/**
	 * Expand a skill name into a list of skills,
	 * supporting aliases like AC, Reflect, etc.
	 *
	 * @return list<string>
	 */
	protected function expandSkill(string $skill): array {
		if ($skill === 'Add. Dmg.') {
			return [
				'Add. Cold Dam.',
				'Add. Chem Dam.',
				'Add. Energy Dam.',
				'Add. Fire Dam.',
				'Add. Melee Dam.',
				'Add. Poison Dam.',
				'Add. Rad. Dam.',
				'Add. Proj. Dam.',
			];
		} elseif ($skill === 'AC') {
			return [
				'Melee/ma AC',
				'Disease AC',
				'Fire AC',
				'Cold AC',
				'Imp/Proj AC',
				'Energy AC',
				'Chemical AC',
				'Radiation AC',
			];
		} elseif ($skill === 'Shield') {
			return [
				'ShieldProjectileAC',
				'ShieldMeleeAC',
				'ShieldEnergyAC',
				'ShieldChemicalAC',
				'ShieldRadiationAC',
				'ShieldColdAC',
				'ShieldNanoAC',
				'ShieldFireAC',
				'ShieldPoisonAC',
			];
		} elseif ($skill === 'Reflect') {
			return [
				'ReflectProjectileAC',
				'ReflectMeleeAC',
				'ReflectEnergyAC',
				'ReflectChemicalAC',
				'ReflectRadiationAC',
				'ReflectColdAC',
				'ReflectNanoAC',
				'ReflectFireAC',
				'ReflectPoisonAC',
			];
		}
		return [$skill];
	}

	/**
	 * Compress the detailed information of a perk into a summary
	 * of buffs, actions and resistances, losing level-granularity
	 */
	protected function aggregatePerk(Perk $perk): PerkAggregate {
		/** @var int */
		$minLevel = (new Collection($perk->levels))->keys()->min();
		$result = new PerkAggregate(
			expansion: $perk->expansion,
			name: $perk->name,
			description: $perk->description,
			professions: $perk->levels[$minLevel]->professions,
			max_level: (int)(new Collection($perk->levels))->keys()->max(),
		);

		/** @var array<int,int> */
		$buffs = [];

		/** @var array<int,int> */
		$resistances = [];
		foreach ($perk->levels as $level) {
			if (isset($level->action)) {
				$result->actions []= $level->action;
			}
			foreach ($level->buffs as $skillId => $amount) {
				if (!isset($buffs[$skillId])) {
					$buffs[$skillId] = $amount;
				} else {
					$buffs[$skillId] += $amount;
				}
			}
			foreach ($level->resistances as $strainId => $amount) {
				if (!isset($resistances[$strainId])) {
					$resistances[$strainId] = $amount;
				} else {
					$resistances[$strainId] += $amount;
				}
			}
		}
		$result->buffs = $buffs;
		$result->resistances = $resistances;
		return $result;
	}

	private function initPerksDatabase(): void {
		$startTs = microtime(true);
		$path = __DIR__ . \DIRECTORY_SEPARATOR . 'perks.csv';

		$mtime = $this->fs->getModificationTime($path);
		$dbVersion = $this->perksDBVersion;

		$perkInfo = $this->getPerkInfo();
		$this->perks = new Collection($perkInfo);
		$empty = !$this->db->table(Perk::getTable())->exists();
		if (($dbVersion >= $mtime) && !$empty) {
			return;
		}
		$dbTs = microtime(true);
		$this->logger->notice('(Re)building perk database...');

		$this->db->awaitBeginTransaction();
		try {
			$this->db->table(Perk::getTable())->truncate();
			$this->db->table(PerkLevel::getTable())->truncate();
			$this->db->table(PerkLevelProf::getTable())->truncate();
			$this->db->table(PerkLevelBuff::getTable())->truncate();
			$this->db->table(PerkLevelAction::getTable())->truncate();
			$this->db->table(PerkLevelResistance::getTable())->truncate();

			$profInserts = [];
			$resInserts = [];
			$buffInserts = [];
			foreach ($perkInfo as $perk) {
				$this->db->insert($perk);

				foreach ($perk->levels as $level) {
					$this->db->insert($level);

					foreach ($level->professions as $profession) {
						$profInserts []= [
							'perk_level_id' => $level->id->toString(),
							'profession' => $profession,
						];
					}

					foreach ($level->resistances as $strain => $amount) {
						$resInserts []= [
							'perk_level_id' => $level->id->toString(),
							'strain_id' => $strain,
							'amount' => $amount,
						];
					}

					if ($level->action) {
						$this->db->insert($level->action);
					}

					foreach ($level->buffs as $skillId => $amount) {
						$buffInserts []= [
							'perk_level_id' => $level->id->toString(),
							'skill_id' => $skillId,
							'amount' => $amount,
						];
					}
				}
			}
			$this->db->table(PerkLevelProf::getTable())->chunkInsert($profInserts);
			$this->db->table(PerkLevelResistance::getTable())->chunkInsert($resInserts);
			$this->db->table(PerkLevelBuff::getTable())->chunkInsert($buffInserts);
			$newVersion = max($mtime, $dbVersion);
			$this->settingManager->save('perks_db_version', (string)$newVersion);
		} catch (Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->db->commit();
		$dbDuration = round((microtime(true) - $dbTs) * 1_000, 1);
		$parseDuration = round(($dbTs - $startTs) * 1_000, 1);
		$this->logger->notice('Finished (re)building perk database in {parse_duration}ms + {db_duration}ms', [
			'parse_duration' => $parseDuration,
			'db_duration' => $dbDuration,
		]);
	}

	/**
	 * Parse the perk CSV file into a structured perk array so we can
	 * better insert the data into a database
	 *
	 * @return array<string,Perk>
	 */
	private function getPerkInfo(): array {
		$path = __DIR__ . '/perks.csv';

		$fileHandle = $this->fs->openFile($path, 'r');
		$reader = splitLines($fileHandle);

		/** @var array<string,Perk> */
		$perks = [];
		$skillCache = [];
		foreach ($reader as $line) {
			$line = trim($line);

			if ($line === '') {
				continue;
			}

			$parts = explode('|', $line);
			if (count($parts) < 7) {
				$this->logger->error('Illegal perk entry: {line}', ['line' => $line]);
				continue;
			}
			[$name, $perkLevel, $expansion, $aoid, $requiredLevel, $profs, $buffs] = $parts;
			$action = $parts[7] ?? null;
			$resistances = $parts[8] ?? null;
			$description = $parts[9] ?? null;
			if ($profs === '*') {
				$profs = 'Adv, Agent, Crat, Doc, Enf, Engi, Fix, Keep, MA, MP, NT, Shade, Sol, Tra';
			}
			$perk = $perks[$name]??null;
			if (!isset($perk)) {
				$perk = new Perk(
					name: $name,
					description: isset($description) ? implode("\n", explode('\\n', $description)) : null,
					expansion: $expansion,
				);
				$perks[$name] = $perk;
			}

			$level = new PerkLevel(
				perk_id: $perk->id,
				perk_level: (int)$perkLevel,
				required_level: (int)$requiredLevel,
				aoid: (int)$aoid,
			);

			$perk->levels[(int)$perkLevel] = $level;

			$professions = explode(',', $profs);
			foreach ($professions as $prof) {
				$profession = Profession::tryFromName(trim($prof));
				if (!isset($profession)) {
					$this->logger->info("Error parsing profession: '{prof}'", [
						'prof' => $prof,
					]);
				} else {
					$level->professions []= $profession->value;
				}
			}

			$buffs = explode(',', $buffs);
			foreach ($buffs as $buff) {
				$buff = trim($buff);
				$pos = strrpos($buff, ' ');
				if ($pos === false) {
					continue;
				}

				$skillName = trim(substr($buff, 0, $pos + 1));
				$amount = trim(substr($buff, $pos + 1));
				$skills = $this->expandSkill($skillName);
				foreach ($skills as $skill) {
					$skillSearch = $skillCache[$skill]
						?? Skill::getMatching($skill);
					$skillCache[$skill] = $skillSearch;
					if (count($skillSearch) !== 1) {
						$this->logger->info("Error parsing skill: '{skill}'", [
							'skill' => $skill,
						]);
					} else {
						$level->buffs[$skillSearch[0]->value] = (int)$amount;
					}
				}
			}

			if (strlen($resistances??'')) {
				$resistances = Safe::pregSplit("/\s*,\s*/", $resistances??'');
				foreach ($resistances as $resistance) {
					[$strainId, $amount] = Safe::pregSplit("/\s*:\s*/", $resistance);
					$level->resistances[(int)$strainId] = (int)$amount;
				}
			}
			if (strlen($action??'')) {
				$count = 0;
				$actionId = (int)Safe::pregReplace("/\*$/", '', $action??'', -1, $count);
				$level->action = new PerkLevelAction(
					action_id: $actionId,
					scaling: $count > 0,
					perk_level: $level->perk_level,
					perk_level_id: $level->id,
					aodb: $this->itemsController->getByIDs($actionId)->first(),
				);
			}
		}
		$fileHandle->close();
		return $perks;
	}

	/**
	 * @param array<int,int> $buffs
	 *
	 * @return Collection<int,ExtBuff>
	 */
	private function buffHashToCollection(array $buffs): Collection {
		/** @var Collection<int,ExtBuff> */
		$result = new Collection();
		foreach ($buffs as $skillId => $amount) {
			$skill = Skill::tryFrom($skillId);
			if (!isset($skill)) {
				continue;
			}
			$result []= new ExtBuff(
				skill: $skill,
				amount: $amount,
			);
		}
		return $result->sortUsing(static fn (ExtBuff $b1): string => $b1->skill->fullName());
	}

	/**
	 * @param array<int,int> $resistances
	 *
	 * @return Collection<int,ExtResistance>
	 */
	private function resistanceHashToCollection(array $resistances): Collection {
		/** @var Collection<int,ExtResistance> */
		$result = new Collection();
		foreach ($resistances as $strainId => $amount) {
			$nanoline = $this->nanoController->getNanoLineById($strainId);
			if (!isset($nanoline)) {
				continue;
			}
			$result []= new ExtResistance(
				nanoline: $nanoline,
				amount: $amount,
			);
		}
		return $result->uasort(static function (ExtResistance $b1, ExtResistance $b2): int {
			return strnatcmp($b1->nanoline->name, $b2->nanoline->name);
		});
	}
}
