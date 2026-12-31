<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use AO\Markup\{Build as B, Content};
use Nadybot\Core\{Attributes as NCA, CmdContext, Collection, DB, ModuleInstance, Safe, Text};
use Nadybot\Core\Modules\PLAYER_LOOKUP\PlayerManager;
use Nadybot\Core\Types\{AccessLevel, ImplantSlot, Profession, Skill};
use Nadybot\Modules\ITEMS_MODULE\{ExtBuff, ItemWithBuffs, ItemsController};

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'bestsymbiants',
		accessLevel: AccessLevel::Guest,
		description: 'Shows the best symbiants for the slots',
	),
	NCA\DefineCommand(
		command: 'symbcompare',
		accessLevel: AccessLevel::Guest,
		description: 'Compare symbiants with each other',
	),
	NCA\DefineCommand(
		command: 'symbbuffs',
		accessLevel: AccessLevel::Guest,
		description: 'Find symbiants buffing a given skill',
	),
]
class SymbiantController extends ModuleInstance {
	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	/** Show the 3 best symbiants for a profession at a given level */
	#[NCA\HandlesCommand('bestsymbiants')]
	#[NCA\Help\Example('bestsymbiants 120 enf')]
	public function findBestSymbiantsLvlProf(CmdContext $context, int $level, Profession $prof): void {
		$context->reply($this->findBestSymbiants($context, $prof, $level));
	}

	/** Show the 3 best symbiants for a profession at a given level */
	#[NCA\HandlesCommand('bestsymbiants')]
	#[NCA\Help\Example('bestsymbiants 15 trader')]
	public function findBestSymbiantsProfLvl(CmdContext $context, Profession $prof, int $level): void {
		$context->reply($this->findBestSymbiants($context, $prof, $level));
	}

	/** Show the best symbiants your character can currently equip */
	#[NCA\HandlesCommand('bestsymbiants')]
	public function findBestSymbiantsAuto(CmdContext $context): void {
		$context->reply($this->findBestSymbiants($context, null, null));
	}

	/** Compare symbiants by their id to see how they differ in the bonus they give */
	#[NCA\HandlesCommand('symbcompare')]
	public function compareSymbiants(CmdContext $context, int ...$ids): void {
		$items = $this->itemsController->getByIDs(...$ids);
		$symbs = $this->itemsController->addBuffs(...$items->toArray());

		if ($symbs->count() < 2) {
			$context->reply(B::error('You have to give at least 2 symbiants for a comparison.'));
			return;
		}

		// Count which skill is buffed by how many
		/** @var array<string,int> */
		$buffCounter = $symbs->reduce(
			/**
			 * @param array<string,int> $carry
			 *
			 * @return array<string,int>
			 */
			static function (array $carry, ItemWithBuffs $item): array {
				foreach ($item->buffs as $buff) {
					/** @var array<string,int> $carry */
					$carry[$buff->skill->name] ??= 0;
					$carry[$buff->skill->name]++;
				}
				return $carry;
			},
			[],
		);
		ksort($buffCounter);
		asort($buffCounter);

		// Map each symbiant to its comparison section
		$window = B::window('Item comparison');
		foreach ($symbs as $item) {
			$list = B::ul();
			foreach ($buffCounter as $skillName => $count) {
				$buffs = new Collection($item->buffs);

				/** @var ?ExtBuff */
				$buff = $buffs->filter(static function (ExtBuff $buff) use ($skillName): bool {
					return $buff->skill->name === $skillName;
				})->first();
				if (!isset($buff)) {
					continue;
				}
				$line = B::text($buff->skill->fullName(), sprintf(': %+d%s', $buff->amount, $buff->skill->unit()));
				$list->addItem(
					$count < $symbs->count()
						? B::color('#90FF90', $line)
						// not buffed by all symbiants
						: $line,
				);
			}
			$window->add(B::section($item->name)->add($list));
		}
		$context->reply($window->asDocument());
	}

	/** Find symbiants buffing a given skill */
	#[NCA\HandlesCommand('symbbuffs')]
	public function findSymbiants(CmdContext $context, string $skillName): void {
		$skills = Skill::getMatching($skillName);
		if (count($skills) === 0) {
			$context->reply(B::formatError('No skill matching <kbd>{search}</kbd> found.', search: $skillName));
			return;
		}

		$window = B::window("Symbiants buffing '{$skillName}'");
		foreach ($skills as $skill) {
			$symbs = $this->findSymbiantsBuffing($skill);
			if (count($symbs) === 0) {
				continue;
			}
			$window->add(B::section($skill->inGame())->add(...$this->renderSymbiantBuffs(...$symbs)));
		}
		$context->reply($window->asDocument());
	}

	/**
	 * The list of blocks for the best-symbiants window
	 *
	 * @param iterable<string,SymbiantConfig> $configs
	 *
	 * @return list<\AO\Markup\Content>
	 */
	protected function configsToBlocks(iterable $configs): array {
		$blocks = [];
		foreach (ImplantSlot::cases() as $slot) {
			$aoids = [];
			foreach ($configs as $config) {
				$symbs = $config->get($slot);
				if (!count($symbs)) {
					continue;
				}
				$aoids[] = $symbs[0]->id;
			}
			$section = B::section(B::text(
				$slot->longName(),
				' ',
				B::cmd('symbcompare ' . implode(' ', $aoids), 'compare'),
			));
			$list = B::ul();
			foreach ($configs as $unit => $config) {
				$symbs = $config->get($slot);
				if (!count($symbs)) {
					continue;
				}

				/** @var list<Symbiant> */
				$symbs = array_slice($symbs, 0, 3);

				/** @var list<string> */
				$links = array_map(static function (Symbiant $symb): string {
					$name = "QL{$symb->ql}";
					if ($symb->unit === 'Special') {
						$name = $symb->name;
					} elseif (count($matches = Safe::pregMatch("/\b(Alpha|Beta)$/", $symb->name)) === 2) {
						$name = $matches[1];
					}
					return $name;
				}, $symbs);

				/** @var list<Symbiant> $symbs */
				$itemLinks = array_map(
					static fn (Symbiant $symb, string $name): mixed => $symb->itemLink(label: $name),
					$symbs,
					$links,
				);
				$list->addItem(B::text("{$unit}: ", B::join($itemLinks, ' > ')));
			}
			$section->add($list);
			$blocks[] = B::pagebreak();
			$blocks[] = $section;
		}
		return $blocks;
	}

	/**
	 * The blocks for one section about the symbiants buffing a slot
	 *
	 * @return list<\AO\Markup\Content>
	 */
	private function renderSymbiantBuffs(Symbiant ...$symbiants): array {
		$result = [];
		$symbs = new Collection($symbiants);

		$bySlot = $symbs->groupByString(static fn (Symbiant $s): string => $s->slot->longName());
		foreach ($bySlot as $slotName => $slotSymbs) {
			$list = B::ul();

			$byUnit = $slotSymbs->groupByString('unit');

			/** @var Collection<int,Symbiant> $unitSymbs */
			foreach ($byUnit as $unitName => $unitSymbs) {
				if ($unitName === '') {
					foreach ($unitSymbs as $symb) {
						$list->addItem($symb->name);
					}
					continue;
				}
				$where = [];

				$inRegular =
					$unitSymbs->first(static function (Symbiant $symb): bool {
						return
							$symb->ql < 300
							|| !str_contains($symb->name, 'Beta') && !str_contains($symb->name, 'Alpha');
					}) !== null;
				if ($inRegular) {
					$where[] = 'regular';
				}
				$inBeta =
					$unitSymbs->first(static function (Symbiant $symb): bool {
						return $symb->ql === 300 && str_contains($symb->name, 'Beta');
					}) !== null;
				if ($inBeta) {
					$where[] = 'beta';
				}
				$inAlpha =
					$unitSymbs->first(static function (Symbiant $symb): bool {
						return $symb->ql === 300 && str_contains($symb->name, 'Alpha');
					}) !== null;
				if ($inAlpha) {
					$where[] = 'alpha';
				}
				$list->addItem(B::text("{$unitName} (", Text::enumerate(...$where), ')'));
				unset($where);
			}
			$result []= B::section(title: $slotName, content: $list);
		}
		return $result;
	}

	/**
	 * Find all symbiants buffing a given skill
	 *
	 * @return list<Symbiant>
	 */
	private function findSymbiantsBuffing(Skill $skill): array {
		return $this->db
			->table(Symbiant::getTable(), 'sym')
			->join(SymbiantClusterMatrix::getTable(as: 'scm'), 'scm.symbiant_id', '=', 'sym.id')
			->join(Cluster::getTable() . ' AS c', 'c.cluster_id', '=', 'scm.cluster_id')
			->select(['sym.*'])
			->where('c.skill_id', $skill->value)
			->asObjArr(Symbiant::class);
	}

	private function findBestSymbiants(CmdContext $context, ?Profession $profession, ?int $level): Content {
		if (!isset($level) || !isset($profession)) {
			$whois = $this->playerManager->byName($context->char->name);
			if (!isset($whois) || !isset($whois->profession) || !isset($whois->level)) {
				return B::error('Could not retrieve whois info for you.');
			}
			return $this->getAndRenderBestSymbiants($whois->profession, $whois->level);
		}
		return $this->getAndRenderBestSymbiants($profession, $level);
	}

	private function getAndRenderBestSymbiants(Profession $prof, int $level): Content {
		$query = $this->db
			->table(Symbiant::getTable(), 's')
			->join(SymbiantProfessionMatrix::getTable('spm'), 'spm.symbiant_id', 's.id')
			->where('spm.profession_id', $prof->toNumber())
			->where('s.level_req', '<=', $level)
			->where('s.name', 'NOT LIKE', 'Prototype%')
			->select(['s.*']);
		$query->orderByRaw($query->grammar->wrap('s.name') . ' like ? desc', ['%Alpha']);
		$query->orderByRaw($query->grammar->wrap('s.name') . ' like ? desc', ['%Beta']);
		$query->orderByDesc('s.ql');

		$symbiants = $query->asObj(Symbiant::class);

		/** @var array<string,SymbiantConfig> */
		$configs = [];
		foreach ($symbiants as $symbiant) {
			if (!strlen($symbiant->unit)) {
				$symbiant->unit = 'Special';
			}
			$configs[$symbiant->unit] ??= new SymbiantConfig();
			$configs[$symbiant->unit]->set($symbiant);
		}
		return B::window(
			"Best 3 symbiants in each slot for a level {$level} {$prof->value}",
		)->add(...$this->configsToBlocks($configs))->asDocument();
	}
}
