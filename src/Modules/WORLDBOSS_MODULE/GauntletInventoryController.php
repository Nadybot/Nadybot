<?php declare(strict_types=1);

namespace Nadybot\Modules\WORLDBOSS_MODULE;

use function Safe\json_encode;

use AO\Markup\{
	Build as B,
	Builder\CellBuilder,
	Builder\TableBuilder,
	Document,
	Node\ItemShow,
};
use AO\Markup\Node\Align;
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\PREFERENCES\Preferences,
	ParamClass\PCharacter,
	Safe,
	Types\AccessLevel,
};
use Nadylib\Type;

/**
 * @author Equi
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\Preference(name: 'gauntlet', perCharacter: true),
	NCA\DefineCommand(
		command: 'gaulist',
		accessLevel: AccessLevel::Member,
		description: 'Manage the stuff you got and need from the Gauntlet',
	)
]
class GauntletInventoryController extends ModuleInstance {
	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Inject]
	private Preferences $preferences;

	/**
	 * (ref , image, need) 17 items without basic armor
	 *
	 * @var list<list<int>>
	 *
	 * @psalm-var list<list{int,int,int}>
	 */
	private array $gaulisttab = [
		[292_507, 292_793, 3], [292_509, 292_775, 1], [292_508, 292_776, 1], [292_510, 292_774, 1],
		[292_514, 292_764, 1], [292_515, 292_780, 1], [292_516, 292_792, 1], [292_532, 292_760, 3],
		[292_533, 292_788, 3], [292_529, 292_779, 3], [292_530, 292_759, 3], [292_524, 292_784, 3],
		[292_538, 292_772, 3], [292_525, 292_763, 3], [292_526, 292_777, 3], [292_528, 292_778, 3],
		[292_517, 292_762, 3],
	];

	/** @return non-empty-list<int> */
	public function getData(string $name): array {
		$data = $this->preferences->get($name, 'gauntlet');
		if (isset($data)) {
			try {
				$array = Safe::jsonDecode($data, Type\nonEmptyVec(Type\int()));
				if (count($array) !== 17) {
					throw new Exception('Invalid save data');
				}
			} catch (Exception) {
				return array_fill(0, 17, 0);
			}

			return $array;
		}
		return array_fill(0, 17, 0);
	}

	/** @param non-empty-array<array-key,int> $inv */
	public function saveData(string $sender, array $inv): void {
		$this->preferences->save($sender, 'gauntlet', json_encode(array_values($inv)));
	}

	/** Show the Gauntlet inventory for you or someone else, wanting to make &lt;num armors&gt; */
	#[NCA\HandlesCommand('gaulist')]
	public function gaulistExtraCommand(
		CmdContext $context,
		?PCharacter $name,
		?int $numArmors
	): void {
		$name = isset($name) ? $name() : $context->char->name;
		$numArmors ??= 1;
		$msg = $this->renderBastionInventory($name, $numArmors);
		$context->reply($msg);
	}

	/** Add the item &lt;pos&gt; to &lt;name&gt;'s Gauntlet inventory */
	#[NCA\HandlesCommand('gaulist')]
	#[NCA\Help\Hide()]
	public function gaulistAddCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('add')] string $action,
		PCharacter $name,
		int $pos
	): void {
		$name = $name();
		// Check and increase item
		if ($this->altCheck($context, $context->char->name, $name) === false) {
			return;
		}
		if ($pos < 0 || $pos > 16) {
			$context->reply(B::formatError('No valid itemID.'));
			return;
		}
		$items = $this->getData($name);
		if (isset($items[$pos])) {
			++$items[$pos];
		}
		$this->saveData($name, $items);
		$context->reply(B::formatSuccess('Item increased!'));
	}

	/** Remove the item &lt;pos&gt; from &lt;name&gt;'s Gauntlet inventory */
	#[NCA\HandlesCommand('gaulist')]
	#[NCA\Help\Hide()]
	public function gaulistDelCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action,
		PCharacter $name,
		int $pos
	): void {
		$name = $name();
		// Check and increase item
		if ($this->altCheck($context, $context->char->name, $name) === false) {
			return;
		}
		if ($pos < 0 || $pos > 16) {
			$context->reply(B::formatError('No valid itemID.'));
			return;
		}
		$items = $this->getData($name);
		if ($items[$pos] < 1) {
			$context->reply(B::formatError('You cannot decrease any further'));
		} else {
			--$items[$pos];
			$this->saveData($name, $items);
			$context->reply(B::formatSuccess('Item decreased!'));
		}
	}

	protected function altCheck(CmdContext $context, string $sender, string $name): bool {
		$altInfo = $this->altsController->getAltInfo($sender);
		if ($altInfo->main !== $name && !in_array($name, $altInfo->getAllValidatedAlts(), true)) {
			$context->reply(B::formatError(
				'Player {name} is not your alt.',
				name: B::kbd($name),
			));
			return false;
		}
		return true;
	}

	/** Build the Gauntlet inventory window with its item table */
	private function renderBastionInventory(string $name, int $numArmors): Document {
		$inventory = $this->getData($name);
		if (($numArmors < 1) || ($numArmors > 3)) {
			$numArmors = 1;
		}
		$window = B::window("Bastion inventory for {$name}");
		$window->add(
			B::p('Tradeskill: [', B::cmd('gautrade'), ']'),
			B::p(
				'Needed items for: [',
				B::cmd("gaulist {$name} 1", '1 Armor'),
				' | ',
				B::cmd("gaulist {$name} 2", '2 Armor'),
				' | ',
				B::cmd("gaulist {$name} 3", '3 Armor'),
				']',
			),
			B::section(
				"Items needed for {$numArmors} Bastion armor parts",
				B::p(
					'[ + increase amount | ',
					B::green('Amount you have'),
					' | ',
					B::red('Amount you still need'),
					' | - decrease amount ]',
				),
				$this->inventoryTable($name, $numArmors, $inventory),
			),
			B::p('[', B::cmd("gaulist {$name} {$numArmors}", 'Refresh'), ']'),
		);
		return B::document('Bastion inventory: ', $window->link());
	}

	/**
	 * The inventory as one row per 4 items: the item link on top of the amount line
	 *
	 * @param non-empty-list<int> $inventory
	 */
	private function inventoryTable(string $name, int $numArmors, array $inventory): TableBuilder {
		/** @psalm-var list<list{int,int,int}> */
		$gaulisttab = $this->gaulisttab;
		$table = B::table(border: false);
		for ($pos = 0; $pos <= count($gaulisttab) - 1; $pos += 4) {
			$positions = range($pos, min($pos + 3, count($gaulisttab) - 1));
			$table->addRow(...array_map(
				fn (int $i): CellBuilder => $this->inventoryCell($name, $i, $numArmors, $inventory),
				$positions,
			));
		}
		return $table;
	}

	/**
	 * One item's inventory cell: the item link and its amount control below
	 *
	 * @param non-empty-list<int> $inventory
	 */
	private function inventoryCell(string $name, int $pos, int $numArmors, array $inventory): CellBuilder {
		$data = $this->gaulisttab[$pos];
		$weHave = $inventory[$pos] ?? 0;
		$weNeed = max(0, $numArmors * $data[2] - $weHave);
		return B::td(B::item($data[0], $data[0], 1, icon: $data[1], show: ItemShow::Icon), align: Align::Center)->add(B::p(
			'[',
			B::cmd("gaulist add {$name} {$pos}", ' + '),
			'|',
			B::green($weHave),
			'|',
			B::red($weNeed),
			'|',
			B::cmd("gaulist del {$name} {$pos}", ' - '),
			']',
			B::br(),
		));
	}
}
