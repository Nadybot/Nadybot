<?php

declare(strict_types=1);

namespace Nadybot\Modules\NANO_MODULE;

use AO\Markup\{
	Build as B,
	Builder\InlineBlockBuilder,
	Builder\SectionBuilder,
	Content,
	Document,
	InlineContent,
};
use Illuminate\Database\Query\Builder;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	Collection,
	CommandAlias,
	DB,
	Exceptions\UserException,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
	Types\Profession,
};
use Nadybot\Core\Modules\PLAYER_LOOKUP\PlayerManager;

/**
 * @author Nadyita (RK5)
 * @author Tyrence (RK2)
 * @author Healnjoo (RK2)
 * @author Mdkdoc420 (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'nano',
		accessLevel: AccessLevel::Guest,
		description: 'Searches for a nano and tells you were to get it',
	),
	NCA\DefineCommand(
		command: 'nanolines',
		accessLevel: AccessLevel::Guest,
		description: 'Shows nanos based on nanoline',
		alias: 'nl'
	),
	NCA\DefineCommand(
		command: 'nanolinesfroob',
		accessLevel: AccessLevel::Guest,
		description: 'Shows nanos for froobs based on nanoline ',
		alias: 'nlf'
	),
	NCA\DefineCommand(
		command: 'nanoloc',
		accessLevel: AccessLevel::Guest,
		description: 'Browse nanos by location',
	),
	NCA\DefineCommand(
		command: 'bestnanos',
		accessLevel: AccessLevel::Guest,
		description: 'Show the best nanos for your level and their requirements',
		alias: 'bn'
	),
	NCA\DefineCommand(
		command: 'bestnanosfroob',
		accessLevel: AccessLevel::Guest,
		description: 'Show the best froob-nanos for your level and their requirements',
		alias: 'bnf'
	),
]
class NanoController extends ModuleInstance {
	/** Number of Nanos shown on the list */
	#[NCA\Setting\Number(options: [30, 40, 50, 60])]
	public int $maxnano = 40;

	/** Add a link to check nano prices on GMI */
	#[NCA\Setting\Boolean]
	public bool $nanoAddGMI = true;

	/** Add the nano id to the output */
	#[NCA\Setting\Boolean]
	public bool $nanoAddID = true;

	/** @var array<int,Nanoline> */
	public array $nanolines = [];
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private CommandAlias $commandAlias;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/nanos.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/nano_lines.csv');

		$this->nanolines = $this->db->table(Nanoline::getTable())
			->asObj(Nanoline::class)
			->keyByInt('strain_id')
			->toArray();
		$this->commandAlias->register($this->moduleName, 'bestnanos long', 'bnl');
		$this->commandAlias->register($this->moduleName, 'bestnanosfroob long', 'bnfl');
	}

	/** Search for a nano by name */
	#[NCA\HandlesCommand('nano')]
	#[NCA\Help\Group('nano')]
	public function nanoCommand(CmdContext $context, string $search): void {
		$search = htmlspecialchars_decode($search);
		$query = $this->db->table(Nano::getTable())
			->orderBy('strain')
			->orderBy('sub_strain')
			->orderBy('sort_order')
			->limit($this->maxnano);
		$tmp = explode(' ', $search);
		$this->db->addWhereFromParams($query, $tmp, 'nano_name');

		$nanos = $query->asObj(Nano::class)->toList();
		if (count($nanos) === 0) {
			$context->reply(B::error('No nanos found.'));
			return;
		}
		$context->reply($this->renderSearchResults($nanos));
	}

	/**
	 * The nanos in a window, grouped by nanoline. A single one is shown in the message itself
	 *
	 * @param non-empty-list<Nano> $nanos Sorted by nanoline
	 */
	public function renderSearchResults(array $nanos): Document {
		/** @var array<string,non-empty-list<Nano>> */
		$nanolines = [];
		foreach ($nanos as $nano) {
			$nanolines["{$nano->strain}|{$nano->sub_strain}"] []= $nano;
		}
		$sections = [];
		foreach ($nanolines as $lineNanos) {
			$rows = array_map(
				fn (Nano $nano): InlineContent => B::text(
					$this->renderNano($nano, showID: $this->nanoAddID),
					" ({$nano->location}) - ",
					self::renderProfessions($nano),
				),
				$lineNanos,
			);
			array_push($sections, B::pagebreak(), B::section(self::nanolineTitle($lineNanos[0]), self::lines($rows)));
		}
		if (count($nanos) > 1) {
			return B::window('Nano Search Results (' . count($nanos) . ')')
				->add(...$sections)
				->add(self::footer())
				->asDocument();
		}
		$nano = $nanos[0];
		return B::document(B::p(
			"QL{$nano->ql}",
			$this->nanoAddID ? " ID {$nano->nano_id}" : null,
			' [',
			$nano->crystalLink() ?? 'Crystal',
			'] ',
			$nano->nanoLink(),
			" ({$nano->location}) - ",
			self::renderProfessions($nano),
			' [',
			B::window('details')->add(...$sections)->add(self::footer())->link('details'),
			']',
		));
	}

	/** Show all professions that have nanolines */
	#[NCA\HandlesCommand('nanolines')]
	#[NCA\Help\Group('nanolines')]
	public function nanolinesListProfsCommand(CmdContext $context): void {
		$this->listNanolineProfs($context, false);
	}

	/** Show all froob professions that have nanolines */
	#[NCA\HandlesCommand('nanolinesfroob')]
	#[NCA\Help\Group('nanolines')]
	public function nanolinesFroobListProfsCommand(CmdContext $context): void {
		$this->listNanolineProfs($context, true);
	}

	/**
	 * List all professions for which nanolines exist
	 *
	 * @param CmdContext $context   Where to send the reply to
	 * @param bool       $froobOnly Is set, only show professions a froob can play
	 */
	public function listNanolineProfs(CmdContext $context, bool $froobOnly): void {
		$query = $this->db->table(Nano::getTable())
			->where('professions', 'not like', '%:%')
			->orderBy('professions')
			->select('professions')->distinct();
		if ($froobOnly) {
			$query->whereNotIn('professions', ['Keeper', 'Shade']);
		}

		$profs = $query->pluckStrings('professions');

		$command = $froobOnly ? 'nanolinesfroob' : 'nanolines';
		$list = B::ul();
		foreach ($profs as $prof) {
			$list->addItem(B::cmd("{$command} {$prof}", $prof));
		}
		$context->reply(
			B::window('Nanolines')
				->add(B::section('Choose a profession', $list), self::footer())
				->asDocument()
		);
	}

	/** Show all nanos in a given nano line */
	#[NCA\HandlesCommand('nanolines')]
	#[NCA\Help\Group('nanolines')]
	public function nanolinesListCommand(CmdContext $context, string $nanoLine): void {
		$this->listNanolines($context, false, $nanoLine);
	}

	/** Show all froob-usable nanos in a given nano line */
	#[NCA\HandlesCommand('nanolinesfroob')]
	#[NCA\Help\Group('nanolines')]
	public function nanolinesFroobListCommand(CmdContext $context, string $nanoLine): void {
		$this->listNanolines($context, true, $nanoLine);
	}

	public function listNanolines(CmdContext $context, bool $froobOnly, string $arg): void {
		$arg = html_entity_decode($arg);

		/** @var non-empty-list<string> */
		$nanoArgs = explode(' > ', $arg);
		$profArg = array_shift($nanoArgs);
		$profession = Profession::tryFromName($profArg)?->value;
		if (in_array($profArg, ['general', 'General'], true)) {
			$profession = 'General';
		}
		if (!isset($profession)) {
			$this->nanolinesShow($arg, null, $froobOnly, $context);
		} elseif (count($nanoArgs)) {
			$this->nanolinesShow(implode(' > ', $nanoArgs), $profession, $froobOnly, $context);
		} else {
			$this->nanolinesList($profession, $froobOnly, $context);
		}
	}

	/** Show a list of nano locations */
	#[NCA\HandlesCommand('nanoloc')]
	#[NCA\Help\Group('nano')]
	public function nanolocListCommand(CmdContext $context): void {
		$query = $this->db->table(Nano::getTable())
			->groupBy('location')
			->orderBy('location')
			->select('location');
		$query->addSelect($query->raw($query->colFunc('COUNT', 'location', 'count')));

		$data = $query->asObj(LocationCount::class);
		$nanoCount = [];
		foreach ($data as $row) {
			$locations = Safe::pregSplit("/\s*\/\s*/", $row->location);
			foreach ($locations as $loc) {
				$nanoCount[$loc] = ($nanoCount[$loc]??0) + $row->count;
			}
		}
		ksort($nanoCount);

		/** @var array<string,int> $nanoCount */

		$list = B::ul();
		foreach ($nanoCount as $loc => $count) {
			$list->addItem(B::cmd("nanoloc {$loc}", $loc), " ({$count})");
		}
		$context->reply(
			B::window('Nano Locations')
				->add(B::section('All nano locations', $list), self::footer())
				->asDocument()
		);
	}

	/** Search for a nano by location */
	#[NCA\HandlesCommand('nanoloc')]
	#[NCA\Help\Group('nano')]
	public function nanolocViewCommand(CmdContext $context, string $location): void {
		$location = htmlspecialchars_decode($location);
		$nanos = $this->db->table(Nano::getTable())
			->whereIlike('location', $location)
			->orWhereIlike('location', "%/{$location}")
			->orWhereIlike('location', "{$location}/%")
			->orderBy('nano_name')
			->asObj(Nano::class);

		$count = $nanos->count();
		if ($count === 0) {
			$nanos = $this->db->table(Nano::getTable())
				->whereIlike('location', "%{$location}%")
				->orderBy('nano_name')
				->asObj(Nano::class);
			$count = $nanos->count();
		}
		if ($count === 0) {
			$context->reply(B::error('No nanos found.'));
			return;
		}

		$rows = $nanos->map(fn (Nano $nano): InlineContent => B::text(
			$this->renderNano($nano),
			' - ',
			self::renderProfessions($nano),
		))->toList();
		$context->reply(
			B::window("Nanos for Location '{$location}' ({$count})")
				->add(self::lines($rows))
				->asDocument()
		);
	}

	/** Show a list of the best nanos and the requirements to cast them */
	#[NCA\HandlesCommand('bestnanos')]
	#[NCA\HandlesCommand('bestnanosfroob')]
	#[NCA\Help\Group('nano')]
	public function bestNanosCommand(
		CmdContext $context,
		#[Str('long')] ?string $long
	): void {
		$whois = $this->playerManager->byName($context->char->name);
		if (!isset($whois) || !isset($whois->profession) || !isset($whois->level)) {
			$context->reply(B::error('Could not retrieve whois info for you.'));
			return;
		}

		$this->showBestNanosCommand(
			$context,
			$whois->profession,
			$whois->level,
			$context->getCommand() === 'bestnanosfroob',
			!isset($long)
		);
	}

	/** Show a list of the best nanos and the requirements to cast them */
	#[NCA\HandlesCommand('bestnanos')]
	#[NCA\HandlesCommand('bestnanosfroob')]
	#[NCA\Help\Group('nano')]
	public function bestNanos2Command(
		CmdContext $context,
		#[Str('long')] ?string $long,
		Profession $profession,
		int $level,
	): void {
		$this->showBestNanosCommand(
			$context,
			$profession,
			$level,
			$context->getCommand() === 'bestnanosfroob',
			!isset($long)
		);
	}

	/** Show a list of the best nanos and the requirements to cast them */
	#[NCA\HandlesCommand('bestnanos')]
	#[NCA\HandlesCommand('bestnanosfroob')]
	#[NCA\Help\Group('nano')]
	public function bestNanos3Command(
		CmdContext $context,
		#[Str('long')] ?string $long,
		int $level,
		Profession $profession,
	): void {
		$this->showBestNanosCommand(
			$context,
			$profession,
			$level,
			$context->getCommand() === 'bestnanosfroob',
			!isset($long)
		);
	}

	/** @return Collection<int,Nanoline> */
	public function getNanoLinesByIds(int ...$ids): Collection {
		return $this->db->table(Nanoline::getTable())
			->whereIn('strain_id', $ids)
			->asObj(Nanoline::class);
	}

	public function getNanoLineById(int $id): ?Nanoline {
		return $this->nanolines[$id] ?? null;
	}

	/**
	 * The nanoskills needed for the given nanos, and the nanos themselves
	 *
	 * @param Collection<int,Nano> $nanos
	 * @param bool                 $compact Show one line per nano instead of all details
	 *
	 * @return list<Content>
	 */
	public function renderBestNanos(Collection $nanos, bool $compact): array {
		$needed = $this->getNanoSkillsNeeded($nanos);
		$blocks = [
			B::section('Required Nanoskills', B::dl()
				->addField('MM', number_format((int)$needed->mm))
				->addField('BM', number_format((int)$needed->bm))
				->addField('PM', number_format((int)$needed->pm))
				->addField('SI', number_format((int)$needed->si))
				->addField('TS', number_format((int)$needed->ts))
				->addField('MC', number_format((int)$needed->mc))),
		];
		if ($compact) {
			$rows = $nanos->map(static fn (Nano $nano): InlineContent => B::text(
				B::join(array_map(B::strong(...), self::nanolinePath($nano)), ' > '),
				' > ',
				$nano->nanoLink(),
			))->toList();
			$blocks []= B::section('Best nanos in each line', self::lines($rows));
			return $blocks;
		}
		foreach ($nanos as $nano) {
			$blocks []= B::pagebreak();
			$blocks []= B::section(self::nanolineTitle($nano), self::lines([
				B::text($this->renderNano($nano), " ({$nano->location})"),
				B::text(implode(', ', self::requirements($nano))),
			]));
		}
		return $blocks;
	}

	/**
	 * All nanos of a nanoline, with a section for each sub-strain
	 *
	 * @param non-empty-list<Nano> $nanos Sorted by sub-strain
	 */
	public function renderNanoline(array $nanos): SectionBuilder {
		/** @var array<string,non-empty-list<InlineContent>> */
		$subStrains = [];
		foreach ($nanos as $nano) {
			$subStrains[$nano->sub_strain] []= B::text($this->renderNano($nano), " ({$nano->location})");
		}
		$section = B::section($nanos[0]->strain);
		foreach ($subStrains as $subStrain => $rows) {
			$section->add($subStrain === '' ? self::lines($rows) : B::section($subStrain, self::lines($rows)));
		}
		return $section;
	}

	/** @return Collection<int,Nano> */
	private function getBestNanos(Profession $profession, int $level, bool $froobOnly): Collection {
		if ($level < 1 || $level > 220) {
			throw new UserException('Level has to be between 1 and 220.');
		}

		$query = $this->db->table(Nano::getTable())
			->orderBy('school')
			->orderBy('strain')
			->orderBy('sub_strain')
			->orderBy('sort_order')
			->whereIlike('professions', "%{$profession->value}%")
			->where(static function (Builder $query) use ($level): void {
				$query->where('min_level', '<=', $level)
					->orWhereNull('min_level');
			});
		if ($froobOnly) {
			$query->where('froob_friendly', true);
		}

		/** @var array<string,Nano> */
		$initial = [];

		/** @var array<string,Nano> */
		$nanos = $query
			->asObj(Nano::class)
			->reduce(
				/** @param array<string,Nano> $nanos */
				static function (array $nanos, Nano $nano): array {
					$key = "{$nano->school}|{$nano->strain}|{$nano->sub_strain}";
					$nanos[$key] ??= $nano;
					return $nanos;
				},
				$initial
			);

		/** @var Collection<int,Nano> */
		$bestNanos = new Collection(array_values($nanos));
		return $bestNanos;
	}

	/** @param Collection<int,Nano> $nanos */
	private function getNanoSkillsNeeded(Collection $nanos): NanoSkillsNeeded {
		return $nanos->reduce(
			static function (NanoSkillsNeeded $max, Nano $nano): NanoSkillsNeeded {
				if ((int)$nano->mc > (int)$max->mc) {
					$max->mc = $nano->mc;
				}
				if ((int)$nano->ts > (int)$max->ts) {
					$max->ts = $nano->ts;
				}
				if ((int)$nano->mm > (int)$max->mm) {
					$max->mm = $nano->mm;
				}
				if ((int)$nano->bm > (int)$max->bm) {
					$max->bm = $nano->bm;
				}
				if ((int)$nano->pm > (int)$max->pm) {
					$max->pm = $nano->pm;
				}
				if ((int)$nano->si > (int)$max->si) {
					$max->si = $nano->si;
				}
				return $max;
			},
			new NanoSkillsNeeded(mc: 0, ts: 0, mm: 0, bm: 0, pm: 0, si: 0),
		);
	}

	private function showBestNanosCommand(
		CmdContext $context,
		Profession $profession,
		int $level,
		bool $froobOnly,
		bool $compact,
	): void {
		$nanos = $this->getBestNanos($profession, $level, $froobOnly);
		$froobPrefix = $froobOnly ? 'froob-' : '';
		$window = B::window(
			"Best available nanos for a level {$level} {$froobPrefix}{$profession->value} ({$nanos->count()})"
		);
		if ($compact) {
			$cmdName = $froobOnly ? 'bestnanosfroob' : 'bestnanos';
			$window->add(B::p(B::cmd("{$cmdName} long {$profession->short()} {$level}", 'Show verbose list')));
		}
		$context->reply(
			$window
				->add(...$this->renderBestNanos($nanos, $compact))
				->add(self::footer())
				->asDocument()
		);
	}

	/** Show all nanos of a nanoline grouped by sub-strain */
	private function nanolinesShow(string $nanoline, ?string $prof, bool $froobOnly, CmdContext $context): void {
		$query = $this->db->table(Nano::getTable())
			->whereIlike('strain', $nanoline)
			->orderBy('sub_strain')
			->orderBy('sort_order');
		if ($prof !== null) {
			$query->whereIlike('professions', "%{$prof}%");
		}
		if ($froobOnly) {
			if ($prof !== null && in_array($prof, ['Keeper', 'Shade'], true)) {
				$context->reply(self::notPlayableAsFroob($prof));
				return;
			}
			$query->where('froob_friendly', true);
		}

		$nanos = $query->asObj(Nano::class)->toList();
		if (count($nanos) === 0) {
			$context->reply(($prof === null)
				? B::formatError('No nanoline named <kbd>{nanoline}</kbd> found.', nanoline: $nanoline)
				: B::formatError(
					'No nanoline named <kbd>{nanoline}</kbd> found for <strong>{prof}</strong>.',
					nanoline: $nanoline,
					prof: $prof,
				));
			return;
		}

		$title = "All {$nanos[0]->strain} Nanos" . (isset($prof) ? " for {$prof}" : '');
		$context->reply(
			B::window($title)
				->add($this->renderNanoline($nanos), self::footer())
				->asDocument()
		);
	}

	/**
	 * List all nanolines for a profession, grouped by school
	 *
	 * @param string     $profession The full name of the profession
	 * @param bool       $froobOnly  If true, only show nanolines containing nanos a froob can use
	 * @param CmdContext $context    Object to send the reply to
	 */
	private function nanolinesList(string $profession, bool $froobOnly, CmdContext $context): void {
		$query = $this->db->table(Nano::getTable())
			->whereIlike('professions', "%{$profession}%")
			->orderBy('school')
			->orderBy('strain')
			->select(['school', 'strain'])->distinct();
		if ($froobOnly) {
			if (in_array($profession, ['Keeper', 'Shade'], true)) {
				$context->reply(self::notPlayableAsFroob($profession));
				return;
			}
			$query->where('froob_friendly', true);
		}

		$data = $query->asObj(SchoolAndStrain::class);

		$shortProf = $profession;
		if ($profession !== 'General') {
			$shortProf = Profession::from($profession)->short();
		}
		$command = $froobOnly ? 'nanolinesfroob' : 'nanolines';
		$window = B::window("{$profession} Nanolines");
		foreach ($data->groupByString('school') as $school => $nanolines) {
			$list = B::ul();
			foreach ($nanolines as $nanoline) {
				$list->addItem(B::cmd("{$command} {$shortProf} > {$nanoline->strain}", $nanoline->strain));
			}
			$window->add(B::pagebreak(), B::section($school, $list));
		}
		$context->reply($window->add(self::footer())->asDocument());
	}

	private static function notPlayableAsFroob(string $profession): Content {
		return B::formatError('<strong>{prof}</strong> is not playable as froob.', prof: $profession);
	}

	private static function footer(): InlineBlockBuilder {
		return B::footer('Nanos DB originally provided by Saavick & Lucier, now enhanced with AOIA+ data');
	}

	/** @param list<InlineContent> $lines */
	private static function lines(array $lines): InlineBlockBuilder {
		return B::p(B::join($lines, B::br()));
	}

	/**
	 * School, strain and sub-strain of a nano, as far as known
	 *
	 * @return non-empty-list<string>
	 */
	private static function nanolinePath(Nano $nano): array {
		if ($nano->strain === '') {
			return ['Unknown/General'];
		}
		$path = [$nano->school, $nano->strain];
		if ($nano->sub_strain !== '') {
			$path []= $nano->sub_strain;
		}
		return $path;
	}

	/** The nanoline of a nano as title of a section, with a link to all nanos in it */
	private static function nanolineTitle(Nano $nano): InlineContent {
		$title = B::text(implode(' > ', self::nanolinePath($nano)));
		if ($nano->strain === '') {
			return $title;
		}
		return B::text($title, ' - [', B::cmd("nanolines {$nano->strain}", 'see all nanos'), ']');
	}

	private static function renderProfessions(Nano $nano): InlineContent {
		return B::join(array_map(B::strong(...), $nano->professions), ', ');
	}

	/** A row of a nano list: QL, links to GMI, crystal and nano, aligned with the other rows */
	private function renderNano(Nano $nano, bool $showID=false): InlineContent {
		return B::text(
			'QL',
			B::number($nano->ql, width: 3),
			($this->nanoAddGMI && isset($nano->crystal_id))
				? B::text(' [', B::cmd("gmi {$nano->crystal_id}", 'GMI'), ']')
				: null,
			$showID ? B::text(' ID ', B::number($nano->nano_id, width: 6)) : null,
			' [',
			$nano->crystalLink() ?? 'Crystal',
			'] ',
			$nano->nanoLink(),
		);
	}

	/**
	 * What is needed to cast a nano
	 *
	 * @return non-empty-list<string>
	 */
	private static function requirements(Nano $nano): array {
		$reqs = [];
		foreach (NanoSkill::cases() as $skill) {
			$requirement = $nano->getRequirement($skill);
			if (isset($requirement)) {
				$reqs []= "{$skill->name}: {$requirement}";
			}
		}
		if (isset($nano->min_level)) {
			$reqs []= "Level: {$nano->min_level}";
		}
		if (isset($nano->spec)) {
			$reqs []= "Spec: {$nano->spec}";
		}
		if ($nano->nano_deck) {
			$reqs []= 'Nanodeck';
		}
		$reqs []= "Nanocost: {$nano->nano_cost}";
		return $reqs;
	}
}
