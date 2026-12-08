<?php declare(strict_types=1);

namespace Nadybot\Modules\LEVEL_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 * @author Derroylo (RK2)
 * @author Legendadv (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'level',
		accessLevel: AccessLevel::Guest,
		description: 'Show level ranges',
		alias: ['pvp', 'lvl'],
	),
	NCA\DefineCommand(
		command: 'missions',
		accessLevel: AccessLevel::Guest,
		description: 'Shows what ql missions a character can roll',
		alias: 'mission'
	),
	NCA\DefineCommand(
		command: 'xp',
		accessLevel: AccessLevel::Guest,
		description: 'Show xp/sk needed for specified level(s)',
		alias: 'sk'
	)
]
class LevelController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/levels.csv');
	}

	/** Show information and level ranges for a character level */
	#[NCA\HandlesCommand('level')]
	public function levelCommand(CmdContext $context, int $level): void {
		if (($row = $this->getLevelInfo($level)) === null) {
			$context->reply(B::formatError('Level must be between <strong>1</strong> and <strong>220</strong>.'));
			return;
		}
		$context->reply(B::join(
			[
				B::white("L {$row->level}: Team {$row->teamMin}-{$row->teamMax}"),
				B::cyan("PvP {$row->pvpMin}-{$row->pvpMax}"),
				B::orange("Missions {$row->missions}"),
				B::blue(B::count($row->tokens, 'token')),
			],
			B::text(' ', B::strong('|'), ' '),
		));
	}

	/** See which levels can roll a mission in the given QL */
	#[NCA\HandlesCommand('missions')]
	public function missionsCommand(CmdContext $context, int $missionQL): void {
		if ($missionQL <= 0 || $missionQL > 250) {
			$context->reply(B::error('Missions are only available between QL1 and QL250.'));
			return;
		}
		$levels = [];
		foreach ($this->findAllLevels() as $row) {
			if (in_array((string)$missionQL, explode(',', $row->missions), true)) {
				$levels []= $row->level;
			}
		}
		$context->reply(B::text("QL{$missionQL} missions can be rolled from these levels: " . implode(' ', $levels)));
	}

	/** See needed XP to level up for a single level */
	#[NCA\HandlesCommand('xp')]
	#[NCA\Help\Group('xp')]
	public function xpSingleCommand(CmdContext $context, int $level): void {
		if (($row = $this->getLevelInfo($level)) === null) {
			$context->reply(B::formatError('Level must be between <strong>1</strong> and <strong>219</strong>.'));
			return;
		}
		$xp = 'XP';
		if ($level >= 200) {
			$xp = 'SK';
		}
		$context->reply(B::format(
			'At level <strong>{level}</strong> you need <strong>{amount}</strong> {unit} to level up.',
			level: $row->level,
			amount: number_format($row->xpsk),
			unit: $xp,
		));
	}

	/** See how much XP is needed from one level to another */
	#[NCA\HandlesCommand('xp')]
	#[NCA\Help\Group('xp')]
	public function xpDoubleCommand(CmdContext $context, int $startLevel, int $endLevel): void {
		if ($startLevel < 1 || $startLevel > 220 || $endLevel < 1 || $endLevel > 220) {
			$context->reply(B::formatError('Level must be between <strong>1</strong> and <strong>220</strong>.'));
			return;
		}
		if ($startLevel >= $endLevel) {
			$context->reply(B::error('The start level must be lower than the end level.'));
			return;
		}

		$data = $this->db->table(Level::getTable())
			->where('level', '>=', $startLevel)
			->where('level', '<', $endLevel)
			->asObj(Level::class);
		$xp = 0;
		$sk = 0;
		foreach ($data as $row) {
			if ($row->level < 200) {
				$xp += $row->xpsk;
			} else {
				$sk += $row->xpsk;
			}
		}
		$needed = [];
		if ($xp > 0) {
			$needed []= B::format('<strong>{xp}</strong> XP', xp: number_format($xp));
		}
		if ($sk > 0) {
			$needed []= B::format('<strong>{sk}</strong> SK', sk: number_format($sk));
		}
		if ($needed === []) {
			$context->reply(B::error('You somehow managed to pass illegal parameters.'));
			return;
		}
		$context->reply(B::format(
			'From the beginning of level <strong>{start}</strong> you need {needed} to reach level <strong>{end}</strong>.',
			start: $startLevel,
			needed: B::join($needed, ' and '),
			end: $endLevel,
		));
	}

	public function getLevelInfo(int $level): ?Level {
		return $this->db->table(Level::getTable())
			->where('level', $level)
			->firstObj(Level::class);
	}

	/** @return list<Level> */
	public function findAllLevels(): array {
		return $this->db->table(Level::getTable())
			->orderBy('level')
			->asObjArr(Level::class);
	}
}
