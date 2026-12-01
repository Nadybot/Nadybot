<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Node\Align;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 * @author Neksus (RK2)
 * @author Mdkdoc420 (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations('Migrations/Dyna'),
	NCA\DefineCommand(
		command: 'dyna',
		accessLevel: AccessLevel::Guest,
		description: 'Search for RK Dynabosses',
	),
	NCA\DefineCommand(
		command: 'oe',
		accessLevel: AccessLevel::Guest,
		description: 'Over-equipped calculation',
	),
]
class HelpbotController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private PlayfieldController $pfController;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/dynadb.csv');
	}

	/** Return a list of dyna camps within -25 and +25 of QL */
	#[NCA\HandlesCommand('dyna')]
	public function dynaLevelCommand(CmdContext $context, int $ql): void {
		$range1 = (int)floor($ql - $ql / 10);
		$range2 = (int)ceil($ql + $ql / 10);

		$data = $this->db->table(DynaDB::getTable(), 'd')
			->where('max_ql', '>=', $range1)
			->where('min_ql', '<=', $range2)
			->orderBy('min_ql')
			->asObj(DynaDB::class);
		if ($data->isEmpty()) {
			$context->reply(B::format(
				'No dynacamps found between level <strong>{from}</strong> and <strong>{to}</strong>.',
				from: $range1,
				to: $range2,
			));
			return;
		}

		$window = B::window('Dynacamps (' . $data->count() . ')')
			->add(B::format(
				'Results of Dynacamps level <strong>{from}</strong>-<strong>{to}</strong>',
				from: $range1,
				to: $range2,
			))
			->add(...$this->formatResults($data));
		$context->reply($window->asDocument());
	}

	/**
	 * Return a list of all dyna camps that either
	 * consist of mobs of type &lt;search&gt; or
	 * are in the playfield &lt;search&gt;
	 */
	#[NCA\HandlesCommand('dyna')]
	public function dynaNameCommand(CmdContext $context, string $search): void {
		$dbSearch = str_replace(' ', '%', $search);
		$playfields = $this->pfController->searchPlayfieldsByName("%{$dbSearch}%");
		$data = $this->db->table(DynaDB::getTable(), 'd')
			->whereIn('playfield_id', $playfields->pluckInts('id')->toList())
			->orWhereIlike('mob', "%{$dbSearch}%")
			->asObj(DynaDB::class);
		$count = count($data);

		if (!$count) {
			$context->reply(B::format(
				'No dyna names or locations matched <strong>{search}</strong>.',
				search: $search,
			));
			return;
		}
		$window = B::window("Dynacamps ({$count})")
			->add(B::format(
				'Results of Dynacamp Search for <strong>{search}</strong>',
				search: $search,
			))
			->add(...$this->formatResults($data));
		$context->reply($window->asDocument());
	}

	/** See the over-equip ranges for a skill requirement */
	#[NCA\HandlesCommand('oe')]
	#[NCA\Help\Epilogue(
		"For example: you have 112 Pistol and wanna check what the max Pistol requirement is you can wear without going oe:\n".
		'<indent><syntax>oe 112</syntax></indent>'.
		"Another Example: your favorite Weapon needs 1200 Pistol and you wanna know how much pistol you need to not OE do:\n".
		'<indent><syntax>oe 1200</syntax></indent>'
	)]
	public function oeCommand(CmdContext $context, int $skillRequirement): void {
		$oe100 = (int)floor($skillRequirement / 0.8);
		$lowOE100 = (int)floor($skillRequirement * 0.8);
		$oe75 = (int)floor($skillRequirement / 0.6);
		$lowOE75 = (int)floor($skillRequirement * 0.6);
		$oe50 = (int)floor($skillRequirement / 0.4);
		$lowOE50 = (int)floor($skillRequirement * 0.4);
		$oe25 = (int)floor($skillRequirement / 0.2);
		$lowOE25 = (int)floor($skillRequirement * 0.2);

		$window = B::window('Over-equipped Calculation')
			->add(
				B::format(
					'With a skill requirement of <strong>{skill}</strong>, you will be',
					skill: $skillRequirement,
				),
				B::dl()
					->addField('Out of OE', "{$lowOE100} or higher")
					->addField('75%', "{$lowOE75} - " . ($lowOE100 - 1))
					->addField('50%', ($lowOE50 + 1) . ' - ' . ($lowOE75 - 1))
					->addField('25%', ($lowOE25 + 1) . ' - ' . $lowOE50)
					->addField('0%', "{$lowOE25} or lower"),
				B::format(
					'With a personal skill of <strong>{skill}</strong>, you can use up to and be',
					skill: $skillRequirement,
				),
				B::dl()
					->addField('Out of OE', "{$oe100} or lower")
					->addField('75%', ($oe100 + 1) . ' - ' . $oe75)
					->addField('50%', ($oe75 + 1) . ' - ' . ($oe50 - 1))
					->addField('25%', $oe50 . ' - ' . ($oe25 - 1))
					->addField('0%', "{$oe25} or higher"),
				B::footer('WARNING: May be plus/minus 1 point!'),
			);
		$context->reply(B::document(
			B::strong((string)$lowOE100),
			' - ',
			$skillRequirement,
			' - ',
			B::strong((string)$oe100),
			' ',
			$window->link('More info'),
		));
	}

	/**
	 * Format the dynacamp results as sections with tables for a popup
	 *
	 * @param Collection<int,DynaDB> $data
	 *
	 * @return list<Content> One table per playfield, ready to be added to a window
	 */
	private function formatResults(Collection $data): array {
		/** @var Collection<string,Collection<int,DynaDB>> */
		$data = $data
			->groupByString(static fn (DynaDB $search): string => $search->playfield->long())
			->ksort();

		/** @var list<Content> */
		$results = [];
		foreach ($data as $pfName => $rows) {
			$table = B::table();// ->addHeaderRow('Ql range', 'Mob');
			foreach ($rows as $row) {
				$coordLink = B::client(
					"/waypoint {$row->x_coord} {$row->y_coord} {$row->playfield->value}",
					"{$row->x_coord}x{$row->y_coord}",
				);
				$table->addRow(
					B::td($row->min_ql . '-' . $row->max_ql, align: Align::Right),
					B::td(B::text(B::strong($row->mob), ' at ', $coordLink)),
				);
			}
			$results []= B::pagebreak();
			$results []= B::section($pfName)->add($table);
		}
		return $results;
	}
}
