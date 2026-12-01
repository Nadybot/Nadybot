<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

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
 * @author Jaqueme
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Research'),
	NCA\DefineCommand(
		command: 'research',
		accessLevel: AccessLevel::Guest,
		description: 'Show info on Research',
	)
]
class ResearchController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/research.csv');
	}

	/** Show information about a specific research level */
	#[NCA\HandlesCommand('research')]
	public function researchSingleCommand(CmdContext $context, int $level): void {
		if ($level < 1 || $level > 10) {
			$context->reply(B::error(B::format('Valid values are 1-10.')));
			return;
		}

		$row = $this->db->table(Research::getTable())
			->where('level', $level)
			->asObj(Research::class)
			->firstOrFail();

		$levelcap = $row->levelcap;
		$sk = $row->sk;
		$xp = $sk * 1_000;
		$capXP = number_format(round($xp * .1));
		$capSK = number_format(round($sk * .1));
		$xp = number_format($xp);
		$sk = number_format($sk);

		$window = B::window("Research Level {$level}")->add(B::format(
			'You must be <strong>Level {levelcap}</strong> to reach <strong>Research Level {level}</strong>.'."\n".
			'You need <strong>{sk} SK</strong> to reach <strong>Research Level {level}</strong> per research line.'."\n\n".
			'This equals <strong>{xp} XP</strong>.'."\n\n".
			'Your research will cap at <strong>~{capXP} XP</strong> or <strong>~{capSK} SK</strong>.',
			levelcap: $levelcap,
			level: $level,
			sk: $sk,
			xp: $xp,
			capXP: $capXP,
			capSK: $capSK,
		));
		$context->reply($window->asDocument());
	}

	/** Show the amount of SK needed from one research level to another */
	#[NCA\HandlesCommand('research')]
	public function researchDoubleCommand(CmdContext $context, int $from, int $to): void {
		if ($from < 1 || $from > 10 || $to < 1 || $to > 10) {
			$context->reply(B::error(B::format('Valid values are 1-10.')));
			return;
		}
		$loLevel = min($from, $to);
		$hiLevel = max($from, $to);
		if ($hiLevel <= $loLevel) {
			$context->reply(B::format('No research is needed to stay on your current level.'));
			return;
		}
		$query = $this->db->table(Research::getTable())
			->where('level', '>', $loLevel)
			->where('level', '<=', $hiLevel);
		$query->selectRaw($query->colFunc('SUM', 'sk', 'totalsk'));
		$query->addSelect($query->raw($query->colFunc('MAX', 'levelcap', 'levelcap')));

		/** @var ?ResearchResult */
		$row = $query->firstObj(ResearchResult::class);
		if (!isset($row) || $loLevel === $hiLevel) {
			$context->reply(B::error(B::format("That doesn't make any sense.")));
			return;
		}

		$xp = number_format($row->totalsk * 1_000);
		$sk = number_format($row->totalsk);

		$window = B::window("Research Levels {$loLevel} - {$hiLevel}")->add(B::format(
			'You must be <strong>Level {levelcap}</strong> to reach Research Level <strong>{hiLevel}.</strong>'."\n".
			'It takes <strong>{sk} SK</strong> to go from Research Level <strong>{loLevel}</strong> to Research Level <strong>{hiLevel}</strong> per research line.'."\n\n".
			'This equals <strong>{xp} XP</strong>.',
			levelcap: $row->levelcap,
			hiLevel: $hiLevel,
			sk: $sk,
			loLevel: $loLevel,
			xp: $xp,
		));
		$context->reply($window->asDocument());
	}
}
