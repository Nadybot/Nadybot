<?php declare(strict_types=1);

namespace Nadybot\Modules\LEVEL_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Node\Align;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Types\AccessLevel,
	Types\AlienRank,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'axp',
		accessLevel: AccessLevel::Guest,
		description: 'Show axp needed for specified level(s)',
	)
]
class AXPController extends ModuleInstance {
	/**
	 * @var array<array<int|string>>
	 *
	 * @psalm-var array{0:int, 1:int, 2:string}[]
	 *
	 * @phpstan-var array{0:int, 1:int, 2:string}[]
	 */
	private array $aiRanks = AlienRank::LEVELS;

	/** See a list of all Alien Levels */
	#[NCA\HandlesCommand('axp')]
	#[NCA\Help\Group('xp')]
	public function axpListCommand(CmdContext $context): void {
		$table = B::table()->addHeaderRow(
			B::th('AI Lvl', Align::Right),
			B::th('Lvl Req', Align::Right),
			B::th('AXP', Align::Right),
			B::th('Rank'),
		);
		foreach (array_values($this->aiRanks) as $aiRank => [$axp, $levelReq, $rank]) {
			$table->addRow($aiRank + 1, $levelReq, B::strong(number_format($axp)), $rank);
		}
		$msg = B::window('Alien Experience')->add($table)->asDocument();
		$context->reply($msg);
	}

	/** See needed XP to level up for a single Alien Level */
	#[NCA\HandlesCommand('axp')]
	#[NCA\Help\Group('xp')]
	public function axpSingleCommand(CmdContext $context, int $level): void {
		if ($level > 30) {
			$context->reply(B::formatError('AI level must be between <strong>0</strong> and <strong>30</strong>.'));
			return;
		}
		$msg = B::format(
			'At AI level <strong>{level}</strong> you need <strong>{axp}</strong> AXP to level up.',
			level: $level,
			axp: number_format($this->aiRanks[$level][0]),
		);

		$context->reply($msg);
	}

	/** See how much AXP is needed from one level to another */
	#[NCA\HandlesCommand('axp')]
	#[NCA\Help\Group('xp')]
	public function axpDoubleCommand(CmdContext $context, int $startLevel, int $endLevel): void {
		if ($startLevel > 30 || $endLevel > 30) {
			$context->reply(B::formatError('AI level must be between <strong>0</strong> and <strong>30</strong>.'));
			return;
		}
		if ($startLevel > $endLevel) {
			$context->reply(B::error('The start level cannot be higher than the end level.'));
			return;
		}

		$axpComp = 0;
		for ($i = $startLevel; $i < $endLevel; $i++) {
			$axpComp += $this->aiRanks[$i][0];
		}

		$msg = B::format(
			'From the beginning of AI level <strong>{start}</strong> you need <strong>{axp}</strong> AXP '.
			'to reach AI level <strong>{end}</strong>.',
			start: $startLevel,
			axp: number_format($axpComp),
			end: $endLevel,
		);

		$context->reply($msg);
	}
}
