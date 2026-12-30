<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{Attributes as NCA, CmdContext, Collection, DB, ModuleInstance, QueryBuilder};
use Nadybot\Core\Types\{AccessLevel, ImplantSlot, Profession, Skill};

/**
 * @author Tyrence (RK2)
 * Commands this class contains:
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Premade'),
	NCA\DefineCommand(
		command: 'premade',
		accessLevel: AccessLevel::Guest,
		description: 'Searches for implants out of the premade implants booths',
	),
]
class PremadeImplantController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/premade_implant.csv');
	}

	/** Search for implants by profession, slot, or modifier in the pre-made implant booth */
	#[NCA\HandlesCommand('premade')]
	#[NCA\Help\Example('premade agent')]
	#[NCA\Help\Example('premade cl')]
	#[NCA\Help\Example('premade rwrist')]
	public function premadeCommand(CmdContext $context, string $search): void {
		$searchTerms = strtolower($search);
		$results = null;

		$profession = Profession::tryFromName($searchTerms);
		if (isset($profession)) {
			$searchTerms = $profession->value;
			$results = $this->searchByProfession($profession);
		} elseif (null !== ($slot = ImplantSlot::tryFromName($searchTerms))) {
			$results = $this->searchBySlot($slot);
		} else {
			$results = $this->searchByModifier($searchTerms);
		}

		if (count($results)) {
			$window = B::window("Implant Search Results for '{$searchTerms}'")->add(...$this->formatResults($results));
			$context->reply($window->asDocument());
		} else {
			$context->reply(B::error('No results found.'));
		}
	}

	/** @return Collection<int,PremadeSearchResult> */
	public function searchByProfession(Profession $profession): Collection {
		return $this
			->getBaseQuery()
			->where('p.profession_id', $profession->toNumber())
			->asObj(PremadeSearchResult::class);
	}

	/** @return Collection<int,PremadeSearchResult> */
	public function searchBySlot(ImplantSlot $slot): Collection {
		return $this->getBaseQuery()->where('p.implant_type_id', $slot->typeId())->asObj(PremadeSearchResult::class);
	}

	/** @return Collection<int,PremadeSearchResult> */
	public function searchByModifier(string $modifier): Collection {
		$skills = Skill::tryFromName($modifier, false);
		if (!isset($skills)) {
			/** @var Collection<int,PremadeSearchResult> */
			$empty = new Collection();
			return $empty;
		} elseif (!is_array($skills)) {
			$skills = [$skills];
		}

		$skillIds = array_map(static fn (Skill $s): int => $s->value, $skills);
		$query = $this
			->getBaseQuery()
			->whereIn('cs.skill_id', $skillIds)
			->orWhereIn('cb.skill_id', $skillIds)
			->orWhereIn('cf.skill_id', $skillIds);

		return $query->asObj(PremadeSearchResult::class);
	}

	/**
	 * One section per slot with the implants' profession and clusters
	 *
	 * @param iterable<PremadeSearchResult> $implants
	 *
	 * @return list<\AO\Markup\Content>
	 */
	public function formatResults(iterable $implants): array {
		$blocks = [];

		/** @var array<string,list<PremadeSearchResult>> */
		$slotMap = [];
		foreach ($implants as $implant) {
			$slotMap[$implant->slot->longName()] ??= [];
			$slotMap[$implant->slot->longName()][] = $implant;
		}
		foreach ($slotMap as $slot => $slotImplants) {
			$section = B::section($slot);
			foreach ($slotImplants as $implant) {
				$section->add(
					B::p(
						B::strong($implant->profession->value),
						" ({$implant->ability->name})",
						B::br(),
						"S: {$implant->shiny}",
						B::br(),
						"B: {$implant->bright}",
						B::br(),
						"F: {$implant->faded}",
					)
				);
			}
			$blocks[] = $section;
		}

		return $blocks;
	}

	protected function getBaseQuery(): QueryBuilder {
		$query = $this->db
			->table(PremadeImplant::getTable(), 'p')
			->join(Cluster::getTable(as: 'cs'), 'p.shiny_cluster_id', 'cs.cluster_id')
			->join(Cluster::getTable(as: 'cb'), 'p.bright_cluster_id', 'cb.cluster_id')
			->join(Cluster::getTable(as: 'cf'), 'p.faded_cluster_id', 'cf.cluster_id')
			->orderBy('slot')
			->select(['p.implant_type_id AS slot', 'p.profession_id', 'p.ability_id']);
		$query->selectRaw(
			'CASE WHEN '
				. $query->grammar->wrap('cs.cluster_id')
				. ' = 0 '
				. 'THEN ? '
				. 'ELSE '
				. $query->grammar->wrap('cs.long_name')
				. ' '
				. 'END AS '
				. $query->grammar->wrap('shiny'),
		)->addBinding('N/A', 'select');
		$query->selectRaw(
			'CASE WHEN '
				. $query->grammar->wrap('cb.cluster_id')
				. ' = 0 '
				. 'THEN ? '
				. 'ELSE '
				. $query->grammar->wrap('cb.long_name')
				. ' '
				. 'END AS '
				. $query->grammar->wrap('bright'),
		)->addBinding('N/A', 'select');
		$query->selectRaw(
			'CASE WHEN '
				. $query->grammar->wrap('cf.cluster_id')
				. ' = 0 '
				. 'THEN ? '
				. 'ELSE '
				. $query->grammar->wrap('cf.long_name')
				. ' '
				. 'END AS '
				. $query->grammar->wrap('faded'),
		)->addBinding('N/A', 'select');
		return $query;
	}
}
