<?php declare(strict_types=1);

namespace Nadybot\Modules\ALIEN_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\LiBuilder;
use AO\Markup\Node\Align;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Types\AccessLevel,
	Types\Profession,
};
use Nadybot\Modules\ITEMS_MODULE\ItemsController;

/**
 * @author Blackruby (RK2)
 * @author Mdkdoc420 (RK2)
 * @author Wolfbiter (RK1)
 * @author Gatester (RK2)
 * @author Marebone (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Misc'),
	NCA\DefineCommand(
		command: 'leprocs',
		accessLevel: AccessLevel::Guest,
		description: "Shows each profession's LE procs",
		alias: 'leproc'
	),
	NCA\DefineCommand(
		command: 'ofabarmor',
		accessLevel: AccessLevel::Guest,
		description: 'Shows ofab armors available to a given profession and their VP cost',
	),
	NCA\DefineCommand(
		command: 'ofabweapons',
		accessLevel: AccessLevel::Guest,
		description: 'Shows Ofab weapons, their marks, and VP cost',
	),
	NCA\DefineCommand(
		command: 'aigen',
		accessLevel: AccessLevel::Guest,
		description: 'Shows info about Alien City Generals',
	)
]
class AlienMiscController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Setup]
	public function setup(): void {
		// load database tables from .sql-files
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/leprocs.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/ofabarmor.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/ofabarmortype.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/ofabarmorcost.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/ofabweapons.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/ofabweaponscost.csv');
	}

	/** See a list of professions that have LE procs */
	#[NCA\HandlesCommand('leprocs')]
	public function leprocsCommand(CmdContext $context): void {
		$links = $this->db->table(LEProc::getTable())
			->orderBy('profession')
			->select('profession')
			->distinct()
			->pluckStrings('profession')
			->map(static fn (string $profession): InlineContent => B::cmd("leprocs {$profession}", $profession))
			->toList();

		$window = B::window('LE Procs (Choose profession)')
			->add(B::section('Choose a profession')->add(B::p(B::join($links, B::br()))));
		$context->reply($window->asDocument());
	}

	/** Shows the LE procs for a specific profession */
	#[NCA\HandlesCommand('leprocs')]
	public function leprocsInfoCommand(
		CmdContext $context,
		Profession $profession
	): void {
		$data = $this->db->table(LEProc::getTable())
			->whereIlike('profession', $profession->value)
			->orderBy('proc_type')
			->orderByDesc('research_lvl')
			->asObj(LEProc::class);
		if ($data->count() === 0) {
			$context->reply(B::format('No procs found for profession <strong>{profession}</strong>.', profession: $profession->value));
			return;
		}
		$window = B::window("{$profession->value} LE Procs");
		foreach ($data->groupBy('proc_type') as $type => $procs) {
			$table = B::table();
			foreach ($procs as $row) {
				$table->addRow(
					B::td($row->research_lvl, align: Align::Right),
					$row->name,
					B::orange($row->modifiers),
					$row->duration,
					B::green($row->proc_trigger),
				);
			}
			$window->add(
				B::h2(B::img('rdb:' . ($type === 1 ? 84_789 : 84_310)), "Type {$type}"),
				$table,
			);
		}
		$window->add(B::footer(B::join([
			B::i('Offensive procs have a 5% chance of firing every time you attack'),
			B::i('Defensive procs have a 10% chance of firing every time something attacks you.'),
		], B::br())));
		$context->reply($window->asDocument());
	}

	/** Show a list of professions and their LE bio types */
	#[NCA\HandlesCommand('ofabarmor')]
	#[NCA\Help\Epilogue(
		'Valid QLs are:'.
		'<indent>1, 25, 50, 75, 100, 125, 150, 175, 200, 225, 250, 275, and 300.</indent>'
	)]
	public function ofabarmorCommand(CmdContext $context): void {
		$qls = $this->db->table(OfabArmorCost::getTable())
			->orderBy('ql')
			->select('ql')
			->distinct()
			->pluckInts('ql')
			->toList();
		$window = B::window('Ofab Armor Bio-Material Types');
		$types = $this->db->table(OfabArmorType::getTable())
			->orderBy('profession')
			->asObj(OfabArmorType::class);
		foreach ($types as $row) {
			$window->add(B::p(
				"{$row->profession->value} - Type {$row->type}",
				B::br(),
				self::qlLinks($qls, null, "ofabarmor {$row->profession->short()}"),
			));
		}
		$context->reply($window->asDocument());
	}

	/** Show Ofab armor for a specific profession at a certain ql */
	#[NCA\HandlesCommand('ofabarmor')]
	public function ofabarmorInfoCommand2(
		CmdContext $context,
		Profession $profession,
		int $ql
	): void {
		$this->ofabarmorInfoCommand($context, $ql, $profession);
	}

	/** Show Ofab armor for a specific profession at a certain ql */
	#[NCA\HandlesCommand('ofabarmor')]
	public function ofabarmorInfoCommand(
		CmdContext $context,
		?int $ql,
		Profession $profession,
	): void {
		$ql ??= 300;

		$type = $this->db->table(OfabArmorType::getTable())
			->where('profession', $profession->value)
			->pluckInts('type')
			->first();

		$armors = $this->db->table(OfabArmor::getTable())
			->where('profession', $profession->value)
			->orderBy('upgrade')
			->orderBy('name')
			->asObj(OfabArmor::class);

		$costBySlot = $this->db->table(OfabArmorCost::getTable())
			->where('ql', $ql)
			->asObj(OfabArmorCost::class)
			->keyByString('slot');

		if ($armors->count() === 0 || $costBySlot->count() === 0) {
			$context->reply(B::formatError(
				'Could not find any OFAB armor for <strong>{profession}</strong> in QL <strong>{ql}</strong>.',
				profession: $profession->value,
				ql: $ql,
			));
			return;
		}

		$typeQl = round(.8 * $ql);
		$qls = $this->db->table(OfabArmorCost::getTable())
			->orderBy('ql')
			->select('ql')->distinct()
			->pluckInts('ql')
			->toList();
		$window = B::window("{$profession->value} Ofab Armor (QL {$ql})")->add(
			B::p(
				'Upgrade with ',
				B::cmd("bioinfo {$type}", "Kyr'Ozch Bio-Material - Type {$type}"),
				" (minimum QL {$typeQl})",
			),
			B::p(self::qlLinks($qls, $ql, "ofabarmor {$profession->short()}")),
		);

		$fullSetVP = 0;
		foreach ($armors->groupBy('upgrade') as $upgrade => $rows) {
			$table = B::table();
			$rows = $rows->filter(static fn (OfabArmor $row): bool => $costBySlot->has($row->slot));
			if ($rows->isEmpty()) {
				continue;
			}
			foreach ($rows as $row) {
				$vp = null;
				if ($row->upgrade === 0 || $row->upgrade === 3) {
					$vp = $costBySlot->get($row->slot)->vp ?? 0;
					$fullSetVP += $vp;
				}
				$table->addRow(
					$row->itemLink($ql),
					isset($vp) ? B::td(B::text(B::strong($vp), ' VP'), align: Align::Right) : null,
				);
			}
			$window->add(B::section(match ($upgrade) {
				0 => 'No upgrades',
				1 => '1 upgrade',
				default => "{$upgrade} upgrades",
			})->add($table));
		}
		$window->add(B::p(B::format('Cost for full set: <strong>{vp}</strong> VP', vp: $fullSetVP)));
		$context->reply($window->asDocument());
	}

	/** Show a list of Ofab weapons and the type needed to upgrade */
	#[NCA\HandlesCommand('ofabweapons')]
	#[NCA\Help\Epilogue(
		'Valid QLs are:'.
		'<indent>1, 25, 50, 75, 100, 125, 150, 175, 200, 225, 250, 275, and 300.</indent>'
	)]
	public function ofabweaponsCommand(CmdContext $context): void {
		$qls = $this->db->table(OfabWeaponCost::getTable())
			->orderBy('ql')
			->select('ql')->distinct()
			->pluckInts('ql')
			->toList();
		$window = B::window('Ofab Weapons');
		$weapons = $this->db->table(OfabWeapon::getTable())
			->orderBy('name')
			->asObj(OfabWeapon::class);
		foreach ($weapons as $weapon) {
			$window->add(B::p(
				"{$weapon->name} - Type {$weapon->type}",
				B::br(),
				self::qlLinks($qls, null, "ofabweapons {$weapon->name}"),
			));
		}
		$context->reply($window->asDocument());
	}

	/** Show all 6 marks for a particular Ofab weapon at ql 300, or &lt;search ql&gt; */
	#[NCA\HandlesCommand('ofabweapons')]
	public function ofabweaponsInfoCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $weapon,
		?int $searchQL
	): void {
		$weapon = ucfirst($weapon);
		$searchQL ??= 300;

		$row = $this->db->table(OfabWeapon::getTable(), 'w')
			->crossJoin('ofabweaponscost AS c')
			->where('w.name', $weapon)
			->where('c.ql', $searchQL)
			->firstObj(OfabWeaponWithCost::class);
		if ($row === null) {
			$context->reply(B::formatError(
				'Could not find any OFAB weapon <kbd>{weapon}</kbd> in QL <strong>{ql}</strong>.',
				weapon: $weapon,
				ql: $searchQL,
			));
			return;
		}

		$typeQl = round(.8 * $searchQL);
		$qls = $this->db->table(OfabWeaponCost::getTable())
			->orderBy('ql')
			->select('ql')->distinct()
			->pluckInts('ql')
			->toList();

		$table = B::table();
		for ($i = 1; $i <= 6; $i++) {
			$item = $this->itemsController->itemByName("Ofab {$weapon} Mk {$i}", $searchQL);
			if (isset($item)) {
				$table->addRow(
					$item,
					($i === 1) ? B::td(B::text(B::strong($row->vp), ' VP'), align: Align::Right) : null,
				);
			}
		}

		$window = B::window("Ofab {$weapon} (QL {$searchQL})")->add(
			B::p(
				'Upgrade with ',
				B::cmd("bioinfo {$row->type} {$typeQl}", "Kyr'Ozch Bio-Material - Type {$row->type}"),
				" (minimum QL {$typeQl})",
			),
			B::p(self::qlLinks($qls, $searchQL, "ofabweapons {$weapon}")),
			B::section('Upgrades')->add($table),
		);
		$context->reply($window->asDocument());
	}

	/** Show info about the Alien City Generals */
	#[NCA\HandlesCommand('aigen')]
	public function aigenCommand(
		CmdContext $context,
		#[NCA\Parameter\StrChoice('ankari', 'ilari', 'rimah', 'jaax', 'xoch', 'cha')] string $general
	): void {
		$gen = ucfirst(strtolower($general));

		[$description, $viralbots, $buffs, $bios] = match ($gen) {
			'Ankari' => ['Low Evade/Dodge, Low AR, Casts Viral/Virral nukes', 'Arithmetic', 'Nanoskill / Tradeskill', [1, 2, 48]],
			'Ilari' => ['Low Evade/Dodge', 'Spiritual', 'Nanocost / Nanopool / Max Nano', [992, 880]],
			'Rimah' => ['Low Evade/Dodge', 'Observant', 'Init / Evades', [112, 240]],
			'Jaax' => ['High Evade, Low Dodge', 'Strong', 'Melee / Spec Melee / Add All Def / Add Damage', [3, 4]],
			'Xoch' => ['High Evade/Dodge, Casts Ilari Biorejuvenation heals', 'Enduring', 'Max Health / Body Dev', [5, 12]],
			default => ['High Evade/NR, Low Dodge', 'Supple', 'Ranged / Spec Ranged / Add All Off', [13, 76]],
		};

		$loot = B::ul()->add($this->iconItem("{$viralbots} Lead Viralbots", " ({$buffs})"));
		foreach ($bios as $bio) {
			$loot->add($this->iconItem("Kyr'Ozch Bio-Material - Type {$bio}"));
		}
		$window = B::window("General {$gen}")->add(B::p($description), $loot);
		$context->reply($window->asDocument());
	}

	/** A list item with the item's icon and link, or just its name if it is not known */
	private function iconItem(string $name, ?string $suffix=null): LiBuilder {
		$item = $this->itemsController->findByName($name);
		if ($item === null) {
			return B::li(B::p($name, $suffix));
		}
		return B::li(B::p($item->itemLink($item->highql), $suffix), $item->iconImage());
	}

	/**
	 * A link for each QL to $command with that QL, the current QL marked instead
	 *
	 * @param list<int> $qls
	 */
	private static function qlLinks(array $qls, ?int $current, string $command): InlineContent {
		$links = [];
		foreach ($qls as $ql) {
			$links []= ($ql === $current)
				? B::text(B::yellow('['), (string)$ql, B::yellow(']'))
				: B::text('[', B::cmd("{$command} {$ql}", (string)$ql), ']');
		}
		return B::join($links, ' ');
	}
}
