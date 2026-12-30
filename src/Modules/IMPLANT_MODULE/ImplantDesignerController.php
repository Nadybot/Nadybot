<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use AO\Markup\{Build as B, Document, InlineContent};
use AO\Markup\Builder\ElementBuilder;
use Nadybot\Core\{Attributes as NCA, CmdContext, DB, ModuleInstance, Util};
use Nadybot\Core\Attributes\Parameter\{ClusterGradeStr, ImplantSlotStr, Str};
use Nadybot\Core\Types\{Ability, AccessLevel, ImplantSlot, Skill};
use ValueError;

/**
 * @author Tyrence (RK2)
 * Commands this class contains:
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Designer'),
	NCA\DefineCommand(
		command: 'implantdesigner',
		accessLevel: AccessLevel::Guest,
		description: 'Implant Designer',
		alias: 'impdesign',
	),
	NCA\DefineCommand(
		command: 'implantshoppinglist',
		accessLevel: AccessLevel::Guest,
		description: 'Implant Designer Shopping List',
		alias: ['impshop', 'implantshoplist', 'impshoplist'],
	),
]
class ImplantDesignerController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ImplantController $implantController;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/Cluster.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/ClusterImplantMap.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/EffectTypeMatrix.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/EffectValue.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/ImplantMatrix.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/Symbiant.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/SymbiantAbilityMatrix.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/SymbiantClusterMatrix.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/SymbiantProfessionMatrix.csv');
	}

	/** Show a shopping list for your current implant design */
	#[NCA\HandlesCommand('implantshoppinglist')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantShoplistCommand(CmdContext $context): void {
		$design = $this->getDesign($context->char->name);
		$list = new ShoppingList();

		/** @var array<int,string> */
		$lookup = $this->db
			->table(Cluster::getTable())
			->asObj(Cluster::class)
			->reduce(
				/**
				 * @param array<int,string> $lookup
				 *
				 * @return array<int,string>
				 */
				static function (array $lookup, Cluster $cluster): array {
					if (isset($cluster->skill)) {
						$lookup[$cluster->skill->value] = $cluster->official_name;
					}
					return $lookup;
				},
				[],
			);
		foreach (ImplantSlot::cases() as $slot) {
			$slotObj = $design->getSlot($slot);

			if (!isset($slotObj)) {
				continue;
			}
			// Symbiants are not part of the shopping list
			if ($slotObj->symb !== null) {
				continue;
			}
			$ql = $slotObj->ql ?? 300;
			$addImp = false;
			$refined = '';
			if ($ql > 200) {
				$refined = 'Refined ';
			}
			foreach (ClusterGrade::cases() as $grade) {
				$skill = $slotObj->get($grade);
				if (!isset($skill)) {
					continue;
				}
				$name = $lookup[$skill->value];
				if (str_ends_with($name, 'Jobe')) {
					$name = str_replace(' Jobe', " {$refined}Jobe Cluster", $name);
				} else {
					$name .= " {$refined}Cluster";
				}
				$clusterQL = $this->implantController->getClusterMinQl($ql, $grade);
				if ($ql > 200 && $clusterQL < 201) {
					$clusterQL = 201;
				}
				$name .= " (QL {$clusterQL}+)";
				$list->addCluster($grade, $name);
				$addImp = true;
			}
			if ($addImp) {
				if ($ql > 200) {
					$list->implants[] = "{$slot->longName()} Implant Refined Empty (QL {$ql})";
				} else {
					$list->implants[] = "Basic {$slot->longName()} Implant (QL {$ql})";
				}
			}
		}
		$blob = $this->renderShoppingList($list);
		if ($blob === null) {
			$context->reply('Nothing to buy.');
			return;
		}
		$context->reply(B::window('Implant Shopping List')->add(...$blob)->asDocument());
	}

	/** Look at your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	#[NCA\Help\Epilogue('<i>Slot can be any of head, eye, ear, rarm, chest, larm, rwrist, waist, '
	. 'lwrist, rhand, legs, lhand, and feet.</i>')]
	public function implantdesignerCommand(CmdContext $context): void {
		$context->reply($this->designerWindow($context->char->name));
	}

	/** Remove all clusters from your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerClearCommand(CmdContext $context, #[Str('clear')] string $action): void {
		$this->saveDesign($context->char->name, new ImplantConfig());
		$context->reply(B::formatSuccess('Implant Designer has been cleared.'));

		// send results
		$context->reply($this->designerWindow($context->char->name));
	}

	/** See a specific slot in your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerSlotCommand(CmdContext $context, ImplantSlot $slot): void {
		$slotName = $slot->designSlotName();

		$window = B::window("Implant Designer ({$slot->longName()})")->add(
			B::p(
				'[',
				B::cmd('implantdesigner', 'See Build'),
				'] [',
				B::cmd("implantdesigner {$slotName} clear", 'Clear this slot'),
				'] [',
				B::cmd("implantdesigner {$slotName} require", 'Require Ability'),
				']',
			),
		);
		$qls = B::p();
		foreach ([25, 50, 75, 100, 125, 150, 175, 200, 225, 250, 275, 300] as $ql) {
			$qls->add('[', B::cmd("implantdesigner {$slotName} {$ql}", (string)$ql), '] ');
		}
		$window->add(B::section('Implants')->add($qls));
		$window->add(B::section('Symbiants')->add(B::p(...$this->getSymbiantTypeLinks($slot))));

		$design = $this->getDesign($context->char->name);

		$slotObj = $design->getSlot($slot);

		if (isset($slotObj->symb)) {
			$symb = $slotObj->symb;
			$reqs = B::dl()->addField('Treatment', $symb->treatment)->addField('Level', $symb->level);
			foreach ($symb->reqs as $req) {
				$reqs->addField($req->skill->fullName(), $req->amount);
			}
			$mods = B::dl();
			foreach ($symb->mods as $mod) {
				$mods->addField(
					$mod->skill->fullName(),
					B::dd(B::format('{amount}{unit}', amount: $mod->amount, unit: $mod->skill->unit())),
				);
			}
			$window->add(
				B::p($symb->name),
				B::section('Requirements')->add($reqs),
				B::section('Modifications')->add($mods),
			);
		} else {
			$specs = B::dl()->addField('QL', $slotObj->ql ?? 300);
			$implant = $this->getImplantInfo($slotObj->ql ?? 300, $slotObj);
			if ($implant !== null) {
				$specs->addField('Treatment', $implant->treatment);
				$specs->addField($implant->skill->fullName(), $implant->ability);
			}
			$window->add(B::section('Specs')->add($specs));

			foreach (ClusterGrade::cases() as $grade) {
				$window->add(...$this->showClusterBlocks($design, $slot, $grade, $slotObj->ql ?? 300));
			}
		}

		$context->reply($window->asDocument());
	}

	/** Add a cluster to a slot in your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerSlotAddClusterCommand(CmdContext $context, ImplantSlot $slot, #[ClusterGradeStr]
		#[Str('symbiant', 'symb')] string $grade, string $cluster): void {
		$grade = strtolower($grade);
		$design = $this->getDesign($context->char->name);
		$slotObj = $design->setSlotIfUnset($slot, new SlotConfig());

		if (in_array($grade, ['symb', 'symbiant'], true)) {
			$symbRow = $this->db
				->table(Symbiant::getTable())
				->where('slot_id', $slot->typeId())
				->where('name', $cluster)
				->firstObj(Symbiant::class);

			if ($symbRow === null) {
				$msg = B::formatError('Could not find symbiant <kbd>{cluster}</kbd>.', cluster: $cluster);
			} else {
				// convert slot to symb
				$slotObj->shiny = null;
				$slotObj->bright = null;
				$slotObj->faded = null;
				$slotObj->ql = null;

				$symb = new SymbiantSlot(
					name: $symbRow->name,
					treatment: $symbRow->treatment_req,
					level: $symbRow->level_req,
					reqs: $this->db
						->table(SymbiantAbilityMatrix::getTable(), 's')
						->where('s.symbiant_id', $symbRow->id)
						->select(['s.ability_id AS skill', 's.amount'])
						->asObjArr(SkillAmount::class),
					mods: $this->db
						->table(SymbiantClusterMatrix::getTable(), 's')
						->join(Cluster::getTable(as: 'c'), 's.cluster_id', 'c.cluster_id')
						->where('s.symbiant_id', $symbRow->id)
						->select(['c.skill_id AS skill', 's.amount'])
						->asObjArr(SkillAmount::class),
				);

				$slotObj->symb = $symb;
				$msg = B::formatSuccess(
					'{slot} (symb) has been set to <strong>{symb}</strong>.',
					slot: $slot->longName(),
					symb: $symb->name,
				);
			}
		} else {
			$grade = ClusterGrade::from($grade);
			if (strtolower($cluster) === 'clear') {
				if (!$slotObj->has($grade)) {
					$msg = B::formatError(
						'There is no cluster in {slot} ({grade}).',
						slot: B::kbd($slot->longName()),
						grade: $grade->value,
					);
				} else {
					$slotObj->set($grade, null);
					$msg = B::formatSuccess(
						'{slot} ({grade}) has been cleared.',
						slot: B::kbd($slot->longName()),
						grade: $grade->value,
					);
				}
			} else {
				try {
					$skill = Skill::fromName($cluster, false);
					if (is_array($skill)) {
						$skill = $skill[0];
					}
				} catch (ValueError) {
					$context->reply(B::formatError('Unknown skill <kbd>{cluster}</kbd>.', cluster: $cluster));
					return;
				}
				$clusterObj = $this->db
					->table(Cluster::getTable())
					->where('skill_id', $skill->value)
					->firstObj(Cluster::class);
				if (!isset($clusterObj)) {
					$context->reply(B::formatError('There is no cluster for <kbd>{cluster}</kbd>.', cluster: $cluster));
					return;
				}
				$valid = $this->db
					->table(ClusterImplantMap::getTable())
					->where('cluster_id', $clusterObj->cluster_id)
					->where('cluster_type_id', $grade->id())
					->where('implant_type_id', $slot->typeId())
					->exists();
				if (!$valid) {
					$context->reply(B::formatError(
						'There is no {grade} <strong>{cluster}</strong> cluster for the <kbd>{slot}</kbd>.',
						grade: $grade->value,
						cluster: $clusterObj->long_name,
						slot: B::kbd($slot->longName()),
					));
					return;
				}
				$slotObj->set($grade, $skill);
				$msg = B::formatSuccess(
					'{slot} ({grade}) has been set to <strong>{cluster}</strong>.',
					slot: $slot->longName(),
					grade: $grade->value,
					cluster: $clusterObj->long_name,
				);
			}
		}

		$this->saveDesign($context->char->name, $design);

		$context->reply($msg);

		// send results
		$context->reply($this->designerWindow($context->char->name));
	}

	/** Set the QL for a slot in your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerSlotQLCommand(CmdContext $context, #[ImplantSlotStr]
		#[Str('all')] string $slot, int $ql): void {
		if ($ql < 1 || $ql > 300) {
			$context->reply(B::error('Invalid ql given. Allowed ranges are 1 to 300'));
			return;
		}
		$design = $this->getDesign($context->char->name);

		if ($slot === 'all') {
			$slots = ImplantSlot::cases();
			$msg = B::formatSuccess('<strong>All slots</strong> have been set to QL <strong>{ql}</strong>.', ql: $ql);
		} else {
			$slots = [ImplantSlot::fromName($slot)];
			$msg = B::formatSuccess(
				'{slot} has been set to QL <strong>{ql}</strong>.',
				slot: B::kbd($slots[0]->longName()),
				ql: $ql,
			);
		}
		foreach ($slots as $impSlot) {
			$slotObj = $design->setSlotIfUnset($impSlot, new SlotConfig());
			$slotObj->symb = null;
			$slotObj->ql = $ql;
		}
		$this->saveDesign($context->char->name, $design);

		$context->reply($msg);

		// send results
		$context->reply($this->designerWindow($context->char->name));
	}

	/** Clear all clusters from a slot in your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerSlotClearCommand(
		CmdContext $context,
		ImplantSlot $slot,
		#[Str('clear')] string $action,
	): void {
		$design = $this->getDesign($context->char->name);
		$design->setSlot($slot, null);
		$this->saveDesign($context->char->name, $design);

		$context->reply(B::formatSuccess('{slot} has been cleared.', slot: B::kbd($slot->longName())));

		// send results
		$context->reply($this->designerWindow($context->char->name));
	}

	/** Show how to make a slot require a certain attribute in your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerSlotRequireCommand(
		CmdContext $context,
		ImplantSlot $slot,
		#[Str('require')] string $action,
	): void {
		$design = $this->getDesign($context->char->name);
		$slotName = $slot->designSlotName();

		$slotObj = $design->getSlot($slot);
		if (!isset($slotObj)) {
			$msg = B::formatError('You must have at least one cluster filled to require an ability.');
		} elseif (isset($slotObj->symb)) {
			$msg = B::formatError('You cannot require an ability for a symbiant.');
		} elseif ($slotObj->isEmpty()) {
			$msg = B::formatError('You must have at least one cluster filled to require an ability.');
		} elseif (isset($slotObj->shiny, $slotObj->bright, $slotObj->faded)) {
			$msg = B::formatError('You must have at least one empty cluster to require an ability.');
		} else {
			$window = B::window("Implant Designer Require Ability ({$slot->longName()})")->add(
				B::p(
					B::cmd('implantdesigner', 'See Build'),
					' ',
					B::cmd("implantdesigner {$slotName} clear", 'Clear this slot'),
				),
				B::p(B::cmd("implantdesigner {$slotName}", $slot->longName()), $this->getImplantSummary($slotObj)),
				B::p('Which ability do you want to require for ', $slot->longName(), '?'),
			);
			$abilities = B::ul();
			foreach (Ability::cases() as $ability) {
				$abilities->addItem(B::cmd("implantdesigner {$slotName} require {$ability->name}", $ability->name));
			}
			$window->add($abilities);
			$msg = $window->asDocument();
		}

		$context->reply($msg);
	}

	/** Show how to make a slot require a certain attribute in your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerSlotRequireAbilityCommand(
		CmdContext $context,
		ImplantSlot $slot,
		#[Str('require')] string $action,
		Ability $ability,
	): void {
		$design = $this->getDesign($context->char->name);
		$slotName = $slot->designSlotName();

		$slotObj = $design->getSlot($slot);
		if (!isset($slotObj)) {
			$msg = B::formatError('You must have at least one cluster filled to require an ability.');
		} elseif (isset($slotObj->symb)) {
			$msg = B::formatError('You cannot require an ability for a symbiant.');
		} elseif ($slotObj->isEmpty()) {
			$msg = B::formatError('You must have at least one cluster filled to require an ability.');
		} elseif (isset($slotObj->shiny, $slotObj->bright, $slotObj->faded)) {
			$msg = B::formatError('You must have at least one empty cluster to require an ability.');
		} else {
			$query = $this->db
				->table(ImplantMatrix::getTable(), 'i')
				->join(Cluster::getTable(as: 'c1'), 'i.shining_id', 'c1.cluster_id')
				->join(Cluster::getTable(as: 'c2'), 'i.bright_id', 'c2.cluster_id')
				->join(Cluster::getTable(as: 'c3'), 'i.faded_id', 'c3.cluster_id')
				->where('i.ability_id', $ability->getID())
				->select(['i.ability_ql1', 'i.ability_ql200', 'i.ability_ql201'])
				->addSelect(['i.ability_ql300', 'i.treat_ql1', 'i.treat_ql200'])
				->addSelect(['i.treat_ql201', 'i.treat_ql300'])
				->addSelect('c1.skill_id as shiny_effect')
				->addSelect('c2.skill_id as bright_effect')
				->addSelect('c3.skill_id as faded_effect')
				->orderBy('c1.long_name')
				->orderBy('c2.long_name')
				->orderBy('c3.long_name');

			if (isset($slotObj->shiny)) {
				$query->where('c1.skill_id', $slotObj->shiny->value);
			}
			if (isset($slotObj->bright)) {
				$query->where('c2.skill_id', $slotObj->bright->value);
			}
			if (isset($slotObj->faded)) {
				$query->where('c3.skill_id', $slotObj->faded->value);
			}

			$data = $query->asObj(ImplantLayout::class);
			$primary = null;

			/** @var ?\AO\Markup\Builder\ListBuilder $nest */
			$nest = null;
			$combinations = B::ul();
			foreach ($data as $row) {
				$grades = [];
				$skills = [];
				if (!isset($slotObj->shiny)) {
					$grades[] = ClusterGrade::Shiny;
					$skills[] = $row->shiny_effect;
				}
				if (!isset($slotObj->bright)) {
					$grades[] = ClusterGrade::Bright;
					$skills[] = $row->bright_effect;
				}
				if (!isset($slotObj->faded)) {
					$grades[] = ClusterGrade::Faded;
					$skills[] = $row->faded_effect;
				}
				if (count($grades) === 0) {
					continue;
				}

				$results = array_map(
					static function (ClusterGrade $grade, ?Skill $skill) use ($slotName): string|ElementBuilder {
						if (!isset($skill)) {
							return $grade->name . ': -Empty-';
						}
						return B::cmd(
							"implantdesigner {$slotName} {$grade->value} {$skill->fullName()}",
							$grade->name . ': ' . $skill->fullName(),
						);
					},
					$grades,
					$skills,
				);
				$primaryKey = $grades[0]->name . '|' . ($skills[0]?->fullName() ?? '-Empty-');
				if ($primaryKey !== $primary) {
					$primary = $primaryKey;
					$nest = B::ul();
					$combinations->addItem($results[0], $nest);
				}
				if (isset($results[1]) && $nest !== null) {
					$nest->addItem($results[1]);
				}
			}
			$window = B::window(
				"Implant Designer Require {$ability->name} ({$slot->longName()}) (" . count($data) . ')',
			)->add(
				B::p(
					B::cmd('implantdesigner', 'See Build'),
					' ',
					B::cmd("implantdesigner {$slotName} clear", 'Clear this slot'),
				),
				B::p(B::cmd("implantdesigner {$slotName}", $slot->longName()), $this->getImplantSummary($slotObj)),
				B::format(
					'Combinations for <strong>{slot}</strong> that will require {ability}:',
					slot: $slot->longName(),
					ability: $ability->name,
				),
			);
			$window->add($combinations);
			$msg = $window->asDocument();
		}

		$context->reply($msg);
	}

	/** Show the result of your current implant design */
	#[NCA\HandlesCommand('implantdesigner')]
	#[NCA\Help\Group('implantdesigner')]
	public function implantdesignerResultCommand(CmdContext $context, #[Str('result', 'results')] string $action): void {
		$context->reply(
			B::window(
				'Implant Designer Results',
			)->add(...$this->getImplantDesignerResults($context->char->name))->asDocument(),
		);
	}

	/** The blocks of the "Implant Designer Results" window
	 *
	 * @return list<\AO\Markup\Content>
	 */
	public function getImplantDesignerResults(string $name): array {
		$design = $this->getDesign($name);

		/** @var array<string,int> */
		$mods = [];
		$reqs = ['Treatment' => 0, 'Level' => 1]; // force treatment and level to be shown first

		/**
		 * @var ShoppingImplant[]
		 *
		 * @psalm-var list<ShoppingImplant>
		 */
		$implants = [];

		/**
		 * @var ShoppingCluster[]
		 *
		 * @psalm-var list<ShoppingCluster>
		 */
		$clusters = [];

		foreach (ImplantSlot::cases() as $slot) {
			$slotObj = $design->getSlot($slot);

			// skip empty slots
			if ($slotObj === null) {
				continue;
			}

			if (isset($slotObj->symb)) {
				$symb = $slotObj->symb;

				// add reqs
				if ($symb->treatment > $reqs['Treatment']) {
					$reqs['Treatment'] = $symb->treatment;
				}
				if ($symb->level > $reqs['Level']) {
					$reqs['Level'] = $symb->level;
				}
				foreach ($symb->reqs as $req) {
					if ($req->amount > $reqs[$req->skill->fullName()]) {
						$reqs[$req->skill->fullName()] = $req->amount;
					}
				}

				// add mods
				foreach ($symb->mods as $mod) {
					$mods[$mod->skill->fullName()] += $mod->amount;
				}
			} else {
				$ql = $slotObj->ql ?? 300;

				// add reqs
				$implant = $this->getImplantInfo($ql, $slotObj);
				if (isset($implant) && $implant->treatment > $reqs['Treatment']) {
					$reqs['Treatment'] = $implant->treatment;
				}
				if (isset($implant) && $implant->ability > $reqs[$implant->skill->fullName()]) {
					$reqs[$implant->skill->fullName()] = $implant->ability;
				}

				// add implant
				$implants[] = new ShoppingImplant(ql: $ql, slot: $slot);

				// add mods
				if (isset($implant)) {
					foreach (ClusterGrade::cases() as $grade) {
						$slotSkill = $slotObj->get($grade);
						if (!isset($slotSkill)) {
							continue;
						}
						$effectId = $implant->getEffectTypeId($grade);
						$mods[$slotSkill->fullName()] += $this->getClusterModAmount($ql, $grade, $effectId);

						// add cluster
						$clusters[] = new ShoppingCluster(
							ql: $this->implantController->getClusterMinQl($ql, $grade),
							slot: $slot,
							grade: $grade,
							skill: $slotSkill,
						);
					}
				}
			}
		}

		// sort mods by name alphabetically
		ksort($mods);

		// sort clusters by name alphabetically, and then by grade, shiny first
		usort($clusters, static function (ShoppingCluster $cluster1, ShoppingCluster $cluster2): int {
			$val = strcmp($cluster1->skill->fullName(), $cluster2->skill->fullName());
			if ($val !== 0) {
				return $val;
			}
			return $cluster1->grade->cmp($cluster2->grade);
		});

		$reqsList = B::dl();
		foreach ($reqs as $requirement => $amount) {
			$reqsList->addField($requirement, $amount);
		}
		$modsList = B::dl();
		foreach ($mods as $skill => $amount) {
			$modsList->addField($skill, $amount);
		}
		$implantList = B::ul();
		foreach ($implants as $implant) {
			$implantList->addItem(B::text(B::strong($implant->slot->longName()), " ({$implant->ql})"));
		}
		$clusterList = B::ul();
		foreach ($clusters as $slotSkill) {
			$clusterList->addItem(B::text(
				B::strong($slotSkill->skill->fullName()),
				", {$slotSkill->grade->value} ({$slotSkill->ql}+)",
			));
		}

		return [
			B::p('[', B::cmd('implantdesigner', 'See Build'), ']'),
			B::section('Requirements to Equip')->add($reqsList),
			B::section('Skills Gained')->add($modsList),
			B::section('Basic Implants Needed')->add($implantList),
			B::section('Clusters Needed')->add($clusterList),
		];
	}

	public function getImplantInfo(int $ql, ?SlotConfig $slot): ?ImplantInfo {
		if (!isset($slot)) {
			return null;
		}
		$row = $this->db
			->table(ImplantMatrix::getTable(), 'i')
			->join(Cluster::getTable(as: 'cs'), 'i.shining_id', 'cs.cluster_id')
			->join(Cluster::getTable(as: 'cb'), 'i.bright_id', 'cb.cluster_id')
			->join(Cluster::getTable(as: 'cf'), 'i.faded_id', 'cf.cluster_id')
			->where('cs.skill_id', $slot->shiny?->value)
			->where('cb.skill_id', $slot->bright?->value)
			->where('cf.skill_id', $slot->faded?->value)
			->select(['i.ability_ql1', 'i.ability_ql200'])
			->addSelect(['i.ability_ql201', 'i.ability_ql300', 'i.treat_ql1'])
			->addSelect(['i.treat_ql200', 'i.treat_ql201', 'i.treat_ql300'])
			->addSelect('cs.effect_type_id as shiny_effect_type_id')
			->addSelect('cb.effect_type_id as bright_effect_type_id')
			->addSelect('cf.effect_type_id as faded_effect_type_id')
			->addSelect('i.ability_id AS skill')
			->firstObj(ImplantInfo::class);

		if ($row === null) {
			return null;
		}
		return $row->atQL($ql);
	}

	/**
	 * @return list<Skill>
	 *
	 * @psalm-suppress InvalidReturnStatement
	 * @psalm-suppress InvalidReturnType
	 */
	public function getClustersForSlot(ImplantSlot $implantType, ClusterGrade $clusterType): array {
		return $this->db
			->table(Cluster::getTable(), 'c')
			->join(ClusterImplantMap::getTable(as: 'cim'), 'c.cluster_id', 'cim.cluster_id')
			->where('cim.implant_type_id', $implantType->typeId())
			->where('cim.cluster_type_id', $clusterType->id())
			->select('c.skill_id')
			->pluckInts('skill_id')
			->map(Skill::from(...))
			->toList();
	}

	public function getDesign(string $sender, string $name='@'): ImplantConfig {
		$design = $this->db
			->table(ImplantDesign::getTable())
			->where('owner', $sender)
			->where('name', $name)
			->firstObj(ImplantDesign::class);
		return $design->design ?? new ImplantConfig();
	}

	public function saveDesign(string $sender, ImplantConfig $design, string $name='@'): void {
		$this->db->upsert(new ImplantDesign(name: $name, owner: $sender, design: $design));
	}

	/**
	 * The blocks of the shopping list window, or null when there is nothing to buy
	 *
	 * @return null|list<\AO\Markup\Content>
	 */
	private function renderShoppingList(ShoppingList $list): ?array {
		/** @var list<\AO\Markup\Content> */
		$blocks = [];
		$sections = [
			'Empty Implants' => $list->implants,
			'Shiny Clusters' => $list->shinyClusters,
			'Bright Clusters' => $list->brightClusters,
			'Faded Clusters' => $list->fadedClusters,
		];
		foreach ($sections as $title => $items) {
			if (count($items) === 0) {
				continue;
			}
			sort($items);
			$items = B::ul()->add(...array_map(static fn (string $item): mixed => B::li($item), $items));
			$blocks[] = B::section($title)->add($items);
		}
		return $blocks === [] ? null : $blocks;
	}

	/**
	 * The blocks of the "Implant Designer" window
	 *
	 * @return list<\AO\Markup\Content>
	 */
	private function getImplantDesignerBuild(string $sender): array {
		$design = $this->getDesign($sender);

		$content = [
			B::p(
				'[',
				B::cmd('implantdesigner results', 'Results'),
				'] [',
				B::cmd('implantdesigner clear', 'Clear All'),
				'] [',
				B::cmd('implantshoppinglist', 'Shopping List'),
				']',
			),
			B::ul(),
		];
		$slots = $content[1];
		foreach (ImplantSlot::cases() as $slot) {
			$slotConfig = $design->getSlot($slot);
			if (null !== $slotConfig) {
				$slots->addItem(B::text(
					B::cmd("implantdesigner {$slot->designSlotName()}", $slot->longName()),
					$this->getImplantSummary($slotConfig),
					B::br(),
				));
			} else {
				$slots->addItem(B::text(
					B::cmd("implantdesigner {$slot->designSlotName()}", $slot->longName()),
					' -Empty-',
					B::br(),
				));
			}
		}

		return $content;
	}

	/** The window that shows the current implant design */
	private function designerWindow(string $sender): Document {
		return B::window('Implant Designer')->add(...$this->getImplantDesignerBuild($sender))->asDocument();
	}

	private function getSymbiantSlotSummary(SymbiantSlot $symb): InlineContent {
		$first = B::text(' ', $symb->name, " - Treatment: {$symb->treatment}", ' Level: ', (string)$symb->level);
		foreach ($symb->reqs as $req) {
			$first->add(' ', $req->skill->fullName(), ": {$req->amount}");
		}
		$lines = [$first];
		foreach ($symb->mods as $mod) {
			$lines[] = B::text(
				B::strong($mod->skill->fullName()),
				sprintf(' (%d%s)', $mod->amount, $mod->skill->unit()),
			);
		}
		return $this->linesToInline($lines);
	}

	private function getImplantSummary(SlotConfig $slotObj): InlineContent {
		if ($slotObj->symb !== null) {
			return $this->getSymbiantSlotSummary($slotObj->symb);
		}
		$ql = $slotObj->ql ?? 300;
		$implant = $this->getImplantInfo($ql, $slotObj);
		$first = B::text(' QL', $ql);
		if ($implant !== null) {
			$first->add(" - Treatment: {$implant->treatment} {$implant->skill->fullName()}: {$implant->ability}");
		}
		if ($slotObj->isEmpty() || !isset($implant)) {
			return $first;
		}

		$lines = [$first];
		foreach (ClusterGrade::cases() as $grade) {
			$skill = $slotObj->get($grade);
			if (!isset($skill)) {
				$lines[] = B::text(B::strong('-Empty-'));
				continue;
			}
			$unit = $skill->unit();
			$effectId = $implant->getEffectTypeId($grade);
			$bonus = $this->getClusterModAmount($ql, $grade, $effectId);
			$lines[] = B::text(B::strong($skill->fullName()), sprintf(' (%+d%s)', $bonus, $unit));
		}
		return $this->linesToInline($lines);
	}

	/**
	 * Join lines into one inline content, separating them with a line break
	 *
	 * @param list<\AO\Markup\InlineContent> $lines
	 */
	private function linesToInline(array $lines): InlineContent {
		$pieces = [];
		foreach ($lines as $i => $line) {
			if ($i > 0) {
				$pieces[] = B::br();
			}
			$pieces[] = $line;
		}
		return B::text(...$pieces);
	}

	private function getClusterModAmount(int $ql, ClusterGrade $grade, int $effectId): int {
		$etm = $this->db
			->table(EffectTypeMatrix::getTable())
			->where('id', $effectId)
			->asObj(EffectTypeMatrix::class)
			->firstOrFail();

		if ($ql < 201) {
			$minVal = $etm->min_val_low;
			$maxVal = $etm->max_val_low;
			$minQl = 1;
			$maxQl = 200;
		} else {
			$minVal = $etm->min_val_high;
			$maxVal = $etm->max_val_high;
			$minQl = 201;
			$maxQl = 300;
		}

		$modAmount = Util::interpolate($minQl, $maxQl, $minVal, $maxVal, $ql);
		if ($grade === ClusterGrade::Bright) {
			$modAmount = round($modAmount * 0.6, 0);
		} elseif ($grade === ClusterGrade::Faded) {
			$modAmount = round($modAmount * 0.4, 0);
		}

		return (int)$modAmount;
	}

	/**
	 * The inline pieces of the Symbiants line of a slot window, one link per type
	 *
	 * @return list<\AO\Markup\InlineContent|string>
	 */
	private function getSymbiantTypeLinks(ImplantSlot $slot): array {
		$pieces = [];
		$types = $this->db
			->table(Pocketboss::getTable())
			->where('slot', $slot->longName())
			->select('type')
			->distinct()
			->orderBy('type')
			->pluckStrings('type');
		foreach ($types as $i => $type) {
			if ($i > 0) {
				$pieces[] = ' ';
			}
			$pieces[] = '[';
			$pieces[] = B::cmd("symb {$slot->designSlotName()} " . strtolower($type), $type);
			$pieces[] = ']';
		}
		return $pieces;
	}

	/**
	 * The grade section with the cluster choices for a slot
	 *
	 * @return list<\AO\Markup\Content>
	 */
	private function showClusterBlocks(ImplantConfig $design, ImplantSlot $slot, ClusterGrade $grade, int $ql): array {
		$oldCluster = $design->getSlot($slot)?->get($grade);
		$items = B::ul();
		$skills = $this->getClustersForSlot($slot, $grade);
		foreach ($skills as $skill) {
			$effectTypeID = $this->db
				->table(Cluster::getTable())
				->where('skill_id', $skill->value)
				->pluckInts('effect_type_id')
				->first();
			if (isset($effectTypeID)) {
				$bonus = sprintf(' (%+d%s)', $this->getClusterModAmount($ql, $grade, $effectTypeID), $skill->unit());
			} else {
				$bonus = '';
			}
			$current = isset($oldCluster) && $oldCluster === $skill;
			$items->addItem(B::text(
				$current ? B::strong($skill->fullName()) : $skill->fullName(),
				$bonus,
				$current ? null : B::text(
					' [',
					B::cmd("implantdesigner {$slot->designSlotName()} {$grade->value} {$skill->fullName()}", 'set'),
					']',
				),
			));
		}
		return [
			B::section(B::text(
				$grade->name,
				' [',
				B::cmd("implantdesigner {$slot->designSlotName()} {$grade->value} clear", 'clear'),
				']',
			))->add($items),
		];
	}
}
