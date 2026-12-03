<?php declare(strict_types=1);

namespace Nadybot\Modules\ALIEN_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Exception;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	ParamClass\PItem,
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
	NCA\HasMigrations('Migrations/Weapons'),
	NCA\DefineCommand(
		command: 'bio',
		accessLevel: AccessLevel::Guest,
		description: "Identifies Solid Clump of Kyr'Ozch Bio-Material",
	),
	NCA\DefineCommand(
		command: 'bioinfo',
		accessLevel: AccessLevel::Guest,
		description: 'Shows info about a particular bio type',
	)
]
class AlienBioController extends ModuleInstance {
	private const array LE_ARMOR_TYPES  = [64, 295, 468, 935];
	private const array LE_WEAPON_TYPES = [18, 34, 687, 812];
	private const array AI_ARMOR_TYPES  = ['mutated', 'pristine'];
	private const array AI_WEAPON_TYPES = [1, 2, 3, 4, 5, 12, 13, 48, 76, 112, 240, 880, 992];
	private const string CREDITS = 'Tradeskilling info added by Mdkdoc420 (RK2)';

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Setup]
	public function setup(): void {
		// load database tables from .sql-files
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/alienweapons.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/alienweaponspecials.csv');
	}

	/** Identify a "Solid Clump of Kyr'Ozch Bio-Material" */
	#[NCA\HandlesCommand('bio')]
	#[NCA\Help\Epilogue('Just drag and drop biomaterials into the chat as parameters.')]
	public function bioCommand(
		CmdContext $context,
		#[NCA\Parameter\SpaceOptional] PItem ...$clumps
	): void {
		$window = B::window('Identified Bio-Materials');
		$bioinfo = '';
		$name = 'Unknown Bio-Material';
		foreach ($clumps as $clump) {
			switch ($clump->highID) {
				case 247_707:
				case 247_708:
					$bioinfo = '1';
					$name = "Kyr'Ozch Bio-Material - Type 1";
					break;
				case 247_709:
				case 247_710:
					$bioinfo = '2';
					$name = "Kyr'Ozch Bio-Material - Type 2";
					break;
				case 247_717:
				case 247_718:
					$bioinfo = '3';
					$name = "Kyr'Ozch Bio-Material - Type 3 ";
					break;
				case 247_711:
				case 247_712:
					$bioinfo = '4';
					$name = "Kyr'Ozch Bio-Material - Type 4";
					break;
				case 247_713:
				case 247_714:
					$bioinfo = '5';
					$name = "Kyr'Ozch Bio-Material - Type 5";
					break;
				case 247_715:
				case 247_716:
					$bioinfo = '12';
					$name = "Kyr'Ozch Bio-Material - Type 12 ";
					break;
				case 247_719:
				case 247_720:
					$bioinfo = '13';
					$name = "Kyr'Ozch Bio-Material - Type 13";
					break;
				case 288_699:
				case 288_700:
					$bioinfo = '48';
					$name = "Kyr'Ozch Bio-Material - Type 48";
					break;
				case 247_697:
				case 247_698:
					$bioinfo = '76';
					$name = "Kyr'Ozch Bio-Material - Type 76";
					break;
				case 247_699:
				case 247_700:
					$bioinfo = '112';
					$name = "Kyr'Ozch Bio-Material - Type 112";
					break;
				case 247_701:
				case 247_702:
					$bioinfo = '240';
					$name = "Kyr'Ozch Bio-Material - Type 240";
					break;
				case 247_703:
				case 247_704:
					$bioinfo = '880';
					$name = "Kyr'Ozch Bio-Material - Type 880";
					break;
				case 247_705:
				case 247_706:
					$bioinfo = '992';
					$name = "Kyr'Ozch Bio-Material - Type 992";
					break;
				case 247_102:
				case 247_103:
					$bioinfo = 'pristine';
					$name = "Pristine Kyr'Ozch Bio-Material";
					break;
				case 247_104:
				case 247_105:
					$bioinfo = 'mutated';
					$name = "Mutated Kyr'Ozch Bio-Material";
					break;
				case 247_764:
				case 254_804:
					$bioinfo = 'serum';
					$name = "Kyr'Ozch Viral Serum";
					break;
				default:
					$bioinfo = '';
					if ($clump->name === "Solid Clump of Kyr'Ozch Bio-Material") {
						$name = 'Unknown Bio-Material';
					} else {
						$context->reply(B::formatError('{clump} is not bio material.', clump: $clump->itemLink()));
						return;
					}
					break;
			}

			$biotypeLink = ($bioinfo === '') ? B::text($name) : B::cmd("bioinfo {$bioinfo} {$clump->ql}", $name);
			$window->add(B::section("QL {$clump->ql} clump")->add(B::p($biotypeLink, " (QL {$clump->ql})")));
		}

		if (count($clumps) === 1) {
			// if there is only one bio, show detailed info by calling !bioinfo command handler directly
			if (is_numeric($bioinfo)) {
				$this->bioinfoIDCommand($context, (int)$bioinfo, $clumps[0]->ql);
			} elseif (strlen($bioinfo) > 0) {
				/** @psalm-var non-empty-string $bioinfo */
				$this->bioinfoCommand($context, $bioinfo, $clumps[0]->ql);
			}
		} else {
			$context->reply($window->asDocument());
		}
	}

	/** See all bio material types */
	#[NCA\HandlesCommand('bioinfo')]
	public function bioinfoListCommand(CmdContext $context): void {
		$window = B::window('Bio-Material Types')->add(
			B::section('OFAB Armor Types')->add(self::typeLinks(self::LE_ARMOR_TYPES)),
			B::section('OFAB Weapon Types')->add(self::typeLinks(self::LE_WEAPON_TYPES)),
			B::section('AI Armor Types')->add(self::typeLinks(self::AI_ARMOR_TYPES)),
			B::section('AI Weapon Types')->add(self::typeLinks(self::AI_WEAPON_TYPES)),
		);
		$context->reply($window->asDocument());
	}

	/** Show info about a particular bio type */
	#[NCA\HandlesCommand('bioinfo')]
	public function bioinfoIDCommand(CmdContext $context, int $bio, ?int $ql): void {
		$ql ??= 300;
		$ql = min(300, max(1, $ql));

		$msg = B::error('Unknown Bio-Material');
		if (in_array($bio, self::LE_ARMOR_TYPES, true)) {
			$msg = $this->ofabArmorBio($ql, $bio);
		} elseif (in_array($bio, self::LE_WEAPON_TYPES, true)) {
			$msg = $this->ofabWeaponBio($ql, $bio);
		} elseif (in_array($bio, self::AI_WEAPON_TYPES, true)) {
			$msg = $this->alienWeaponBio($ql, $bio);
		}

		$context->reply($msg);
	}

	/** This command handler shows info about a particular bio type. */
	#[NCA\HandlesCommand('bioinfo')]
	public function bioinfoCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $bio,
		?int $ql
	): void {
		$bio = strtolower($bio);
		$ql ??= 300;
		$ql = min(300, max(1, $ql));

		$msg = B::error('Unknown Bio-Material');
		if (in_array($bio, self::AI_ARMOR_TYPES, true)) {
			$msg = $this->alienArmorBio($ql, $bio);
		} elseif ($bio === 'serum') {
			$msg = $this->serumBio($ql);
		}

		$context->reply($msg);
	}

	/**
	 * One link per line to !bioinfo for each type
	 *
	 * @param iterable<int>|iterable<string> $types
	 */
	private static function typeLinks(iterable $types): Content {
		$links = [];
		foreach ($types as $type) {
			$links []= B::cmd("bioinfo {$type}", (string)$type);
		}
		return B::p(B::join($links, B::br()));
	}

	/**
	 * Returns information of how much weapon of given $ql requires skills
	 * to upgrade it.
	 *
	 * @return list<Content>
	 */
	private function getWeaponInfo(int $ql): array {
		$requiredMEandWS = (int)floor($ql * 6);
		$info = [B::p(B::format('<strong>QL {ql}</strong> is the highest weapon this type will combine into.', ql: $ql))];
		if ($ql !== 300) {
			$info []= B::p(B::format('Note: <strong>The weapon can bump several QLs.</strong>'));
		}
		$info []= B::p(B::format(
			"It will take <strong>{skill}</strong> ME & WS (<strong>6 * QL</strong>) to combine with a <strong>QL {ql}</strong> Kyr'ozch Weapon.",
			skill: $requiredMEandWS,
			ql: $ql,
		));
		return $info;
	}

	/** The item link of a bio-material, or an exception if it is missing */
	private function bioMaterial(string $name, int $ql): Content {
		$item = $this->itemsController->itemByName($name, $ql);
		if ($item === null) {
			throw new Exception('Cannot find expected bio material in database.');
		}
		return B::p($item);
	}

	/** How much EE and CL it takes to analyze the bio-material */
	private static function analyzeInfo(int $ql): Content {
		return B::p(B::format(
			'It will take <strong>{skill}</strong> EE & CL (<strong>4.5 * QL</strong>) to analyze the Bio-Material.',
			skill: (int)floor($ql * 4.5),
		));
	}

	/**
	 * Returns list of professions (in a window) whose ofab armor given $type
	 * will upgrade.
	 */
	private function ofabArmorBio(int $ql, int $type): Content {
		$name = "Kyr'Ozch Bio-Material - Type {$type}";
		$item = $this->bioMaterial($name, $ql);

		$links = $this->db->table(OfabArmorType::getTable())
			->where('type', $type)
			->asObj(OfabArmorType::class)
			->map(static fn (OfabArmorType $row): InlineContent => B::cmd("ofabarmor {$row->profession->short()}", $row->profession->value))
			->toList();

		return B::window("{$name} (QL {$ql})")->add(
			$item,
			B::section('Upgrades Ofab armor for:')->add(B::p(B::join($links, B::br()))),
		)->asDocument();
	}

	/**
	 * Returns list of professions (in a window) whose ofab weapon given $type
	 * will upgrade.
	 */
	private function ofabWeaponBio(int $ql, int $type): Content {
		$name = "Kyr'Ozch Bio-Material - Type {$type}";
		$item = $this->bioMaterial($name, $ql);

		$links = $this->db->table(OfabWeapon::getTable())
			->where('type', $type)
			->asObj(OfabWeapon::class)
			->map(static fn (OfabWeapon $row): InlineContent => B::cmd("ofabweapons {$row->name}", "Ofab {$row->name} Mk 1"))
			->toList();

		return B::window("{$name} (QL {$ql})")->add(
			$item,
			B::section('Upgrades Ofab weapons:')->add(B::p(B::join($links, B::br()))),
		)->asDocument();
	}

	/**
	 * Returns what special attacks given bio type adds to each ofab weapon and
	 * tells how much skills analyzing the clump requires and how much skills
	 * is needed to upgrade the weapon.
	 */
	private function alienWeaponBio(int $ql, int $type): Content {
		$name = "Kyr'Ozch Bio-Material - Type {$type}";
		$item = $this->bioMaterial($name, $ql);

		// Ensures that the maximum AI weapon that combines into doesn't go over QL 300 when the user presents a QL 271+ bio-material
		$maxAIType = (int)floor($ql / 0.9);
		if ($maxAIType > 300 || $maxAIType < 1) {
			$maxAIType = 300;
		}

		$specials = $this->db->table(AlienWeaponSpecials::getTable())
			->where('type', $type)
			->select('specials')
			->limit(1)
			->pluckStrings('specials')
			->first();

		$weapons = $this->db->table(AlienWeapon::getTable())
			->where('type', $type)
			->asObj(AlienWeapon::class)
			->map(function (AlienWeapon $row) use ($maxAIType): InlineContent {
				return $this->itemsController->itemByName($row->name, $maxAIType)
					?? throw new Exception('Cannot find expected alien weapon in database.');
			})
			->toList();

		return B::window("{$name} (QL {$ql})")->add(
			$item,
			self::analyzeInfo($ql),
			B::section("Adds {$specials} to:")->add(
				B::p(B::join($weapons, B::br())),
				...$this->getWeaponInfo($maxAIType),
			),
			B::footer(self::CREDITS),
		)->asDocument();
	}

	/**
	 * Returns what skills and how much is required for analyzing the bio
	 * material and building alien armor of it.
	 */
	private function alienArmorBio(int $ql, string $type): Content {
		// All the min/max QL and tradeskill calcs for the mutated/pristine process
		$minQL = (int)floor($ql * 0.8);
		if ($minQL < 1) {
			$minQL = 1;
		}
		$maxQL = 300;
		if ($ql >= 1 && $ql <= 240) {
			$maxQL = (int)floor($ql / 0.8);
		}

		$requiredCL         = (int)floor($minQL * 4.5);
		$requiredPharma     = (int)floor($ql    * 6);
		$requiredNP         = (int)floor($minQL * 6);
		$requiredPsychology = (int)floor($ql    * 6);
		$max_psyco          = (int)floor($maxQL * 6);
		if (strtolower($type) === 'mutated') {
			$name = "Mutated Kyr'Ozch Bio-Material";
			$reqiredChem = (int)floor($ql * 7);
			$chemMsg = '7 * QL';
			$extraInfo = null;
		} elseif (strtolower($type) === 'pristine') {
			$name = "Pristine Kyr'Ozch Bio-Material";
			$reqiredChem = (int)floor($ql * 4.5);
			$chemMsg = '4.5 * QL';
			$extraInfo = B::text(' (', B::strong('less tradeskill requirements than mutated'), ')');
		} else {
			return B::error('Unknown tradeskill process');
		}
		// End of tradeskill processes

		$item = $this->bioMaterial($name, $ql);

		return B::window("{$name} (QL {$ql})")->add(
			$item,
			self::analyzeInfo($ql),
			B::p('Used to build Alien Armor', $extraInfo),
			B::section("Tradeskills to make QL {$ql} strong/arithmetic/enduring/spiritual/supple/observant armor")->add(
				B::dl()
					->addField('Computer Literacy', "{$requiredCL} (4.5 * QL)")
					->addField('Chemistry', "{$reqiredChem} ({$chemMsg})")
					->addField('Nano Programming', "{$requiredNP} (6 * QL)")
					->addField('Pharma Tech', "{$requiredPharma} (6 * QL)")
					->addField('Psychology', "{$requiredPsychology} (6 * QL)"),
				B::p('Note: Tradeskill requirements are based off the lowest QL items needed throughout the entire process.'),
			),
			B::section('For Supple, Arithmetic, or Enduring')->add(
				B::p(B::format(
					'When completed, the armor piece can have as low as <strong>QL {ql}</strong> combined into it, depending on available tradeskill options.',
					ql: $minQL,
				)),
				B::p(B::format(
					'Does not change QLs, therefore takes <strong>{skill}</strong> Psychology for available combinations.',
					skill: $requiredPsychology,
				)),
			),
			B::section('For Spiritual, Strong, or Observant')->add(
				B::p(B::format(
					'When completed, the armor piece can combine up to <strong>QL {ql}</strong>, depending on available tradeskill options.',
					ql: $maxQL,
				)),
				B::p(B::format(
					"Changes QL depending on the target's QL. The max combination is <strong>QL {ql}</strong> (<strong>{skill}</strong> Psychology required for this combination).",
					ql: $maxQL,
					skill: $max_psyco,
				)),
			),
			B::footer(self::CREDITS),
		)->asDocument();
	}

	/**
	 * Tells how much skills is required to analyze serum bio material and how
	 * much skills are needed to build buildings from it.
	 */
	private function serumBio(int $ql): Content {
		$name = "Kyr'Ozch Viral Serum";
		$item = $this->bioMaterial($name, $ql);

		$requiredPharma    = (int)floor($ql * 3.5);
		$requiredChemAndME = (int)floor($ql * 4);
		$requiredEE        = (int)floor($ql * 4.5);
		$requiredCL        = (int)floor($ql * 5);

		return B::window("{$name} (QL {$ql})")->add(
			$item,
			self::analyzeInfo($ql),
			B::section('Required skills to build city buildings')->add(
				B::dl()
					->addField('Quantum FT', '400 (static)')
					->addField('Pharma Tech', max(400, $requiredPharma) . ' (3.5 * QL, at least 400)')
					->addField('Chemistry', max(400, $requiredChemAndME) . ' (4 * QL, at least 400)')
					->addField('Mechanical Engineering', "{$requiredChemAndME} (4 * QL)")
					->addField('Electrical Engineering', "{$requiredEE} (4.5 * QL)")
					->addField('Computer Literacy', "{$requiredCL} (5 * QL)"),
			),
			B::footer(self::CREDITS),
		)->asDocument();
	}
}
