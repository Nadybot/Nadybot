<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{Attributes as NCA, CmdContext, DB, ModuleInstance};
use Nadybot\Core\Types\{AccessLevel, Skill};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'cluster',
		accessLevel: AccessLevel::Guest,
		description: 'Find which clusters buff a specified skill',
	),
]
class ClusterController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	/** Get a list of skills/attributes you can get clusters for */
	#[NCA\HandlesCommand('cluster')]
	public function clusterListCommand(CmdContext $context): void {
		$data = $this->db->table(Cluster::getTable())->orderBy('long_name')->asObj(Cluster::class);
		$count = $data->count();

		$window = B::window("Cluster List ({$count})")->add(
			B::ul()->add(
				...$data
					->filter(static fn (Cluster $cluster): bool => $cluster->cluster_id !== 0)
					->map(static fn (Cluster $cluster): mixed => B::li(B::cmd(
						"cluster {$cluster->long_name}",
						$cluster->long_name,
					)))
					->values()
					->toList(),
			),
		);
		$context->reply($window->asDocument());
	}

	/** Find a cluster for a skill/attribute */
	#[NCA\HandlesCommand('cluster')]
	#[NCA\Help\Example('cluster comp lit')]
	#[NCA\Help\Example('cluster agility')]
	public function clusterCommand(CmdContext $context, string $search): void {
		$skills = Skill::getMatching($search);
		if (count($skills) === 0) {
			$context->reply(B::formatError('No skills found that match <kbd>{search}</kbd>.', search: $search));
			return;
		}
		$data = $this->db
			->table(Cluster::getTable())
			->whereIn('skill_id', array_column($skills, 'value'))
			->asObj(Cluster::class);
		$count = $data->count();

		if ($count === 0) {
			$context->reply(B::formatError('No skills found that match <kbd>{search}</kbd>.', search: $search));
			return;
		}
		$window = B::window("Cluster search results ({$count})")->add(B::p(
			'Click [add] to add a cluster to ',
			B::cmd('implantdesigner', 'implant designer'),
			'.',
		));
		foreach ($data as $cluster) {
			$results = $this->db
				->table(ClusterImplantMap::getTable(), 'cim')
				->where('cim.cluster_id', $cluster->cluster_id)
				->orderByDesc('cim.cluster_type_id')
				->select(['cim.implant_type_id as slot', 'cim.cluster_type_id AS grade'])
				->asObj(SlotClusterType::class);
			$window->add(
				B::pagebreak(),
				B::section(
					"{$cluster->long_name}:",
				)->add(B::dl()->horizontal()->add(...$results->map(static fn (
					SlotClusterType $row,
				): mixed => B::dt($row->grade->name)->add(B::dd(B::text(
					$row->slot->longName(),
					' [',
					B::cmd(
						"implantdesigner {$row->slot->designSlotName()} {$row->grade->name} {$cluster->long_name}",
						'add',
					),
					']',
				)))))),
			);
		}
		$context->reply($window->asDocument());
	}
}
