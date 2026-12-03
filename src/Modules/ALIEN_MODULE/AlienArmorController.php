<?php declare(strict_types=1);

namespace Nadybot\Modules\ALIEN_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\DlBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Types\AccessLevel,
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
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'aiarmor',
		accessLevel: AccessLevel::Guest,
		description: 'Shows tradeskill process for Alien Armor',
	)
]
class AlienArmorController extends ModuleInstance {
	#[NCA\Inject]
	private ItemsController $itemsController;

	/** Get an overview of the supported alien armor types */
	#[NCA\HandlesCommand('aiarmor')]
	#[NCA\Help\Epilogue(
		'<section title="Allowed Types:"><dl>'.
		"<dt>cc</dt><dd>Combined Commando's</dd>".
		"<dt>cm</dt><dd>Combined Mercenary's</dd>".
		"<dt>co</dt><dd>Combined Officer's</dd>".
		"<dt>cp</dt><dd>Combined Paramedic's</dd>".
		"<dt>cs</dt><dd>Combined Scout's</dd>".
		"<dt>ss, css</dt><dd>Combined Sharpshooter's</dd>".
		'<dt>strong</dt><dd>Strong Armor</dd>'.
		'<dt>supple</dt><dd>Supple Armor</dd>'.
		'<dt>enduring</dt><dd>Enduring Armor</dd>'.
		'<dt>observant</dt><dd>Observant Armor</dd>'.
		'<dt>arithmetic</dt><dd>Arithmetic Armor</dd>'.
		'<dt>spiritual</dt><dd>Spiritual Armor</dd>'.
		'</dl></section>'
	)]
	public function aiarmorListCommand(CmdContext $context): void {
		$normal = [
			'Strong' => 'Strong Armor',
			'Supple' => 'Supple Armor',
			'Enduring' => 'Enduring Armor',
			'Observant' => 'Observant Armor',
			'Arithmetic' => 'Arithmetic Armor',
			'Spiritual' => 'Spiritual Armor',
		];
		$combined = [
			'cc' => "Combined Commando's Armor",
			'cm' => "Combined Mercenary's Armor",
			'co' => "Combined Officer's",
			'cp' => "Combined Paramedic's Armor",
			'cs' => "Combined Scout's Armor",
			'css' => "Combined Sharpshooter's Armor",
		];
		$window = B::window('Alien Armor List')->add(
			B::p('Please choose from the following which armor to view information on:'),
			B::section('Normal Armor')->add(B::p(self::choices($normal))),
			B::section('Combined Armor')->add(B::p(self::choices($combined))),
		);
		$context->reply($window->asDocument());
	}

	/** Show the tradeskill process for normal Alien Armor. */
	#[NCA\HandlesCommand('aiarmor')]
	public function aiarmorNormal2Command(CmdContext $context, PBotType $armortype, int $ql): void {
		$this->aiarmorNormalCommand($context, $ql, $armortype);
	}

	/** Show the tradeskill process for normal Alien Armor. */
	#[NCA\HandlesCommand('aiarmor')]
	public function aiarmorNormalCommand(CmdContext $context, ?int $ql, PBotType $armortype): void {
		$ql ??= 300;
		$armortype = $armortype();
		$miscQL = (int)floor($ql * 0.8);

		$window = B::window("Building process for {$ql} {$armortype}")->add(
			B::p('Note: All tradeskill processes are based on the lowest QL items usable.'),
			B::section("You need the following items to build {$armortype} Armor:")->add(
				B::ul()
					->addItem("Kyr'Ozch Viralbots (QL{$miscQL}+)")
					->addItem("Kyr'Ozch Atomic Re-Structulazing Tool")
					->addItem("Solid Clump of Kyr'Ozch Biomaterial (QL{$ql})")
					->addItem("Arithmetic/Strong/Enduring/Spiritual/Observant/Supple Viralbots (QL{$miscQL}+)")
			),
			$this->step(
				'Step 1',
				[
					$this->item("Kyr'Ozch Viralbots", $miscQL, "QL{$miscQL}+", 'Drops from Alien City Generals'),
					$this->item("Kyr'Ozch Atomic Re-Structuralizing Tool", 100, null, 'Drops from every Alien'),
				],
				$this->item("Memory-Wiped Kyr'Ozch Viralbots", $miscQL),
				B::dl()
					->addField('Computer Literacy', (int)ceil($miscQL * 4.5))
					->addField('Nano Programming', (int)ceil($miscQL * 4.5)),
			),
			$this->step(
				'Step 2',
				[
					$this->item('Nano Programming Interface', 1, null, 'Can be bought in General Shops'),
					$this->item("Memory-Wiped Kyr'Ozch Viralbots", $miscQL),
				],
				$this->item("Formatted Kyr'Ozch Viralbots", $miscQL),
				B::dl()
					->addField('Computer Literacy', (int)ceil($miscQL * 4.5))
					->addField('Nano Programming', (int)ceil($miscQL * 6)),
			),
			$this->step(
				'Step 3',
				[
					$this->item("Kyr'Ozch Structural Analyzer", 100),
					$this->item("Solid Clump of Kyr'Ozch Bio-Material", $ql, "QL{$ql}", 'Drops from every Alien'),
				],
				$this->bioMaterial($ql),
				B::dl()
					->addField('Chemistry', B::text((int)ceil($ql * 4.5), ' (both require the same amount)')),
			),
			$this->step(
				'Step 4',
				[
					$this->bioMaterial($ql),
					$this->item("Uncle Bazzit's Generic Nano-Solvent", 100, null, 'Can be bought in Bazzit Shop in MMD'),
				],
				$this->item("Generic Kyr'Ozch DNA-Soup", $ql),
				B::dl()
					->addField('Chemistry (for Pristine)', (int)ceil($ql * 4.5))
					->addField('Chemistry (for Mutated)', (int)ceil($ql * 7)),
			),
			$this->step(
				'Step 5',
				[
					$this->item("Generic Kyr'Ozch DNA-Soup", $ql),
					$this->item('Essential Human DNA', 100, null, 'Can be bought in Bazzit Shop in MMD'),
				],
				$this->item('DNA Cocktail', $ql),
				B::dl()->addField('Pharma Tech', (int)ceil($ql * 6)),
			),
			$this->step(
				'Step 6',
				[
					$this->item("Formatted Kyr'Ozch Viralbots", $miscQL),
					$this->item('DNA Cocktail', $ql),
				],
				$this->item("Kyr'Ozch Formatted Viralbot Solution", $ql),
				B::dl()->addField('Pharma Tech', (int)ceil($ql * 6)),
			),
			$this->step(
				'Step 7',
				[
					$this->item("Kyr'Ozch Formatted Viralbot Solution", $ql),
					$this->item('Basic Fashion Vest', 1, null, 'Can be obtained by the Basic Armor Quest'),
				],
				$this->item('Formatted Viralbot Vest', $ql),
			),
			$this->step(
				'Step 8',
				[
					$this->item("{$armortype} Lead Viralbots", $miscQL, "QL{$miscQL}", 'Rare Drop off Alien City Generals'),
					$this->item('Formatted Viralbot Vest', $ql),
				],
				$this->item("{$armortype} Body Armor", $ql, "QL{$ql}"),
				B::dl()->addField('Psychology', (int)floor($ql * 6)),
			),
		);
		$context->reply($window->asDocument());
	}

	/** Show the tradeskill process for combined Alien Armor. */
	#[NCA\HandlesCommand('aiarmor')]
	public function aiarmorCombinedCommand2(
		CmdContext $context,
		#[NCA\Parameter\Regexp('c[cmops]|c?ss', example: 'cc|cm|co|cp|cs|css|ss')] string $type,
		int $ql
	): void {
		$this->aiarmorCombinedCommand($context, $ql, $type);
	}

	/** Show the tradeskill process for combined Alien Armor. */
	#[NCA\HandlesCommand('aiarmor')]
	public function aiarmorCombinedCommand(
		CmdContext $context,
		?int $ql,
		#[NCA\Parameter\Regexp('c[cmops]|c?ss', example: 'cc|cm|co|cp|cs|css|ss')] string $type,
	): void {
		$ql ??= 300;
		$armortype = strtolower($type);
		$targetQL = $ql;
		$sourceQL = (int)floor($targetQL * 0.8);

		switch ($armortype) {
			case 'cc':
				$nameArmorResult = "Combined Commando's Jacket";

				$nameArmorSource = 'Strong Body Armor';
				$nameSrc = 'strong';

				$nameArmorTarget = 'Supple Body Armor';
				$nameTarget = 'supple';
				break;

			case 'cm':
				$nameArmorResult = "Combined Mercenary's Jacket";

				$nameArmorSource = 'Strong Body Armor';
				$nameSrc = 'strong';

				$nameArmorTarget = 'Enduring Body Armor';
				$nameTarget = 'enduring';
				break;

			case 'co':
				$nameArmorResult = "Combined Officer's Jacket";

				$nameArmorSource = 'Spiritual Body Armor';
				$nameSrc = 'spiritual';

				$nameArmorTarget = 'Arithmetic Body Armor';
				$nameTarget = 'arithmetic';
				break;

			case 'cp':
				$nameArmorResult = "Combined Paramedic's Jacket";

				$nameArmorSource = 'Spiritual Body Armor';
				$nameSrc = 'spiritual';

				$nameArmorTarget = 'Enduring Body Armor';
				$nameTarget = 'enduring';
				break;

			case 'cs':
				$nameArmorResult = "Combined Scout's Jacket";

				$nameArmorSource = 'Observant Body Armor';
				$nameSrc = 'observant';

				$nameArmorTarget = 'Arithmetic Body Armor';
				$nameTarget = 'arithmetic';
				break;

			case 'css':
			case 'ss':
				$nameArmorResult = "Combined Sharpshooter's Jacket";

				$nameArmorSource = 'Observant Body Armor';
				$nameSrc = 'observant';

				$nameArmorTarget = 'Supple Body Armor';
				$nameTarget = 'supple';
				break;
			default:
				$context->reply(B::error('Unknown type selected.'));
				return;
		}

		$window = B::window("Building process for {$ql} {$nameArmorResult}")->add(
			B::section('Result')->add(B::p($this->item($nameArmorResult, $ql, "QL{$ql}"))),
			B::section('Source Armor')->add(
				B::p(
					$this->item($nameArmorSource, $sourceQL, "QL{$sourceQL}"),
					B::br(),
					B::cmd("aiarmor {$nameSrc} {$sourceQL}", 'Tradeskill process for this item'),
				),
			),
			B::section('Target Armor')->add(
				B::p(
					$this->item($nameArmorTarget, $targetQL, "QL{$targetQL}"),
					B::br(),
					B::cmd("aiarmor {$nameTarget} {$targetQL}", 'Tradeskill process for this item'),
				),
			),
		);
		$context->reply($window->asDocument());
	}

	/**
	 * One link per line to the !aiarmor command for each type
	 *
	 * @param array<string,string> $types
	 */
	private static function choices(array $types): InlineContent {
		$links = [];
		foreach ($types as $type => $label) {
			$links []= B::cmd("aiarmor {$type}", $label);
		}
		return B::join($links, B::br());
	}

	/** The icon and link of an item, with its QL and a note where to get it after it */
	private function item(string $name, int $ql, ?string $qlText=null, ?string $note=null): InlineContent {
		return B::text(
			$this->itemsController->itemWithIconByName($name, $ql),
			isset($qlText) ? " {$qlText}" : null,
			isset($note) ? B::text(' (', B::strong($note), ')') : null,
		);
	}

	/** Mutated or pristine bio-material */
	private function bioMaterial(int $ql): InlineContent {
		return B::join(
			[
				$this->item("Mutated Kyr'Ozch Bio-Material", $ql, "QL{$ql}"),
				$this->item("Pristine Kyr'Ozch Bio-Material", $ql, "QL{$ql}"),
			],
			B::text(B::br(), 'or', B::br()),
		);
	}

	/**
	 * A step of a tradeskill process: the inputs and the result as one paragraph, then the skills it needs
	 *
	 * @param list<InlineContent> $inputs
	 */
	private function step(string $title, array $inputs, InlineContent $result, ?DlBuilder $skills=null): Content {
		return B::section($title)->add(
			B::p(
				B::join($inputs, B::text(B::br(), '+', B::br())),
				B::br(),
				'=',
				B::br(),
				$result,
			),
			$skills,
		);
	}
}
