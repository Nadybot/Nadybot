<?php declare(strict_types=1);

namespace Nadybot\Modules\WORLDBOSS_MODULE;

use function Safe\json_encode;

use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Modules\PREFERENCES\Preferences,
	ParamClass\PCharacter,
	Safe,
	Text,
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
			$msg = 'No valid itemID.';
			$context->reply($msg);
			return;
		}
		$items = $this->getData($name);
		if (isset($items[$pos])) {
			++$items[$pos];
		}
		$this->saveData($name, $items);
		$msg = 'Item increased!';
		$context->reply($msg);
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
			$msg = 'No valid itemID.';
			$context->reply($msg);
			return;
		}
		$items = $this->getData($name);
		if ($items[$pos] < 1) {
			$msg = 'You cannot decrease any further';
		} else {
			--$items[$pos];
			$this->saveData($name, $items);
			$msg = 'Item decreased!';
		}
		$context->reply($msg);
	}

	protected function altCheck(CmdContext $context, string $sender, string $name): bool {
		$altInfo = $this->altsController->getAltInfo($sender);
		if ($altInfo->main !== $name && !in_array($name, $altInfo->getAllValidatedAlts(), true)) {
			$context->reply("Player \"{$name}\" is not your alt.");
			return false;
		}
		return true;
	}

	private function renderBastionInventory(string $name, int $numArmors): string {
		$inventory = $this->getData($name);
		if (($numArmors < 1) || ($numArmors > 3)) {
			$numArmors = 1;
		}
		// Do blob box
		$gauTradeCmd = Text::makeChatcmd('<symbol>gautrade', '/tell <myname> gautrade');
		$gauListMask = Text::makeChatcmd('%d Armor', "/tell <myname> gaulist {$name} %d");
		$list = sprintf(
			"Tradeskill: [%s]\n".
			"Needed items for: [{$gauListMask}|{$gauListMask}|{$gauListMask}]\n\n",
			$gauTradeCmd,
			1,
			1,
			2,
			2,
			3,
			3
		);
		$list .= "<header2>Items needed for {$numArmors} Bastion armor parts<end>\n".
			"<tab>[ + increase amount | <green>Amount you have<end> | <red>Amount you still need<end> | - decrease amount ]\n\n";

		$incMask = Text::makeChatcmd(' + ', "/tell <myname> gaulist add {$name} %d");
		$decMask = Text::makeChatcmd(' - ', "/tell <myname> gaulist del {$name} %d");
		$headerLine = '<tab>';
		$line = '<tab>';
		for ($i = 0; $i <= 16; $i++) {
			$data = $this->gaulisttab[$i];
			$itemLink = Text::makeItem($data[0], $data[0], 1, Text::makeImage($data[1]));
			$headerLine .= "    {$itemLink}    ";
			$incLink = sprintf($incMask, $i);
			$decLink = sprintf($decMask, $i);
			$weHave = ($inventory[$i]??0);
			$weNeed = max(0, ($numArmors*$data[2])-$weHave);
			$line .= "[{$incLink}|<green>{$weHave}<end>|<red>{$weNeed}<end>|{$decLink}] ";
			if ((($i+1) % 4) === 0 || $i === 16) {
				$list .= $headerLine . "\n" . $line . "\n\n";
				$headerLine = '<tab>';
				$line = '<tab>';
			}
		}
		$refreshLink = Text::makeChatcmd('Refresh', "/tell <myname> gaulist {$name} {$numArmors}");
		$list .= "\n<tab>[{$refreshLink}]";
		$blob = Text::makeBlob("Bastion inventory for {$name}", $list);
		return "Bastion inventory: {$blob}";
	}
}
