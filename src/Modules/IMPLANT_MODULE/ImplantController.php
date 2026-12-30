<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Builder\{DlBuilder, WindowBuilder};
use AO\Markup\Node\StyleName;
use Exception;
use Nadybot\Core\{Attributes as NCA, CmdContext, DB, ModuleInstance};
use Nadybot\Core\Types\{AccessLevel, MinMax};
use UnexpectedValueException;

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'implant',
		accessLevel: AccessLevel::Guest,
		description: 'Get information about the QL of an implant',
	),
	NCA\DefineCommand(
		command: 'npreq',
		accessLevel: AccessLevel::Guest,
		description: 'Show the Nanoprogramming needed to insert clusters into an implant',
		alias: 'clusterreq',
	),
]
class ImplantController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	/**
	 * Find the highest implant QL you can equip with given attribute and treatment
	 *
	 * @param int $ability   How much of the implant's ability do you have?
	 * @param int $treatment How much treatment do you have?
	 *
	 * @return int The highest usable regular implant QL
	 *
	 * @psalm-return int<0,300> The highest usable regular implant QL
	 */
	public function findHighestEquippableImplant(int $ability, int $treatment, bool $jobe): int {
		$searchedQL = 1;
		for (; $searchedQL <= 300; $searchedQL++) {
			$abiReq = Implant::getRequirement(ImplantRequirement::Ability, $jobe, $searchedQL);
			$treatReq = Implant::getRequirement(ImplantRequirement::Treatment, $jobe, $searchedQL);
			if ($abiReq > $ability || $treatReq > $treatment) {
				break;
			}
		}

		/** @var int<1,301> $searchedQL */
		return min(300, $searchedQL - 1);
	}

	/** Show the highest QL implant for a given ability and treatment */
	#[NCA\HandlesCommand('implant')]
	#[NCA\Help\Epilogue(
		'<h2>Explanation</h2>'
		. "If you had 404 agility and 951 treatment, you would do\n"
		. '<indent><syntax>implant 404 951</syntax></indent>'
		. "And the bot would tell you the highest ql implant you could wear, but\n"
		. "also the requirements to reach the next breakpoint for each slot.\n\n"
		. "When you view more info on an implant ql, the range of numbers next to the modifier tells you the range of quality levels that will give you the same modifier.\n\n"
		. "For instance,\n\n"
		. '<indent><pre>Faded   22 (196 - 208)</pre></indent>'
		. 'means that you will get 22 points (of ability, in this case) from the faded cluster slot starting with ql 196 on up to ql 208.',
	)]
	public function impQlDetermineCommand(CmdContext $context, int $attrib, int $treatment): void {
		$regularQL = $this->findHighestEquippableImplant($attrib, $treatment, false);
		$jobeQL = $this->findHighestEquippableImplant($attrib, $treatment, true);

		if ($regularQL === 0) {
			$context->reply(B::error('Your pathetic stats aren\'t even enough for a QL 1 implant.'));
			return;
		}

		$regularWindow = $this->renderBlob(false, $regularQL);
		$msg = B::text(
			'With ',
			B::strong($attrib),
			' Ability and ',
			B::strong($treatment),
			' Treatment, the highest possible ',
			$regularWindow->link($this->implantName(false, $regularQL)),
			' is QL ',
			B::strong($regularQL),
		);
		if ($jobeQL >= Implant::JOBE_MIN_QL) {
			$jobeWindow = $this->renderBlob(true, $jobeQL);
			$msg->add(
				' and the highest possible ',
				$jobeWindow->link($this->implantName(true, $jobeQL)),
				' is QL ',
				B::strong($jobeQL),
			);
		}
		$msg->add('.');

		$context->reply(B::document($msg));
	}

	/** Show the stats for implants at a given QL */
	#[NCA\HandlesCommand('implant')]
	public function impQlCommand(CmdContext $context, int $ql): void {
		if ($ql < 1 || $ql > 300) {
			$context->reply(B::error('Implants only exist in QLs between 1 and 300.'));
			return;
		}

		$regularWindow = $this->renderBlob(false, $ql);
		$msg = B::text('QL ', B::strong($ql), ' ', $regularWindow->link($this->implantName(false, $ql)), ' details');
		if ($ql >= Implant::JOBE_MIN_QL) {
			$jobeWindow = $this->renderBlob(true, $ql);
			$msg->add(' and ', $jobeWindow->link($this->implantName(true, $ql)), ' details');
		}
		$msg->add('.');

		$context->reply(B::document($msg));
	}

	/** Show the skill needed to insert each type of RK or Jobe cluster into an implant */
	#[NCA\HandlesCommand('npreq')]
	#[NCA\Help\Example('npreq shiny 190')]
	#[NCA\Help\Example('npreq faded 120 jobe', 'Show the requirements of the Jobe clusters')]
	#[NCA\Help\Epilogue(
		"The Nanoprogramming requirement depends on the skill being implanted:\n"
		. "faded takes 1 x multiplier x QL, bright 1.5 x and shiny 2 x,\n"
		. "with the multiplier being a property of the cluster,\n"
		. "between 1.0 (e.g. Heavy Weapons) and 3.0 (Nano Pool).\n\n"
		. "Jobe clusters need a tradeskill depending on the cluster instead of\n"
		. "Nanoprogramming: faded takes 3.25 x QL, bright 4.75 x and shiny 6.25 x,\n"
		. "except for Nano Delta with 2.75 x, 4 x and 5.25 x.\n"
		. 'They cannot be inserted into implants below QL '
		. Implant::JOBE_MIN_QL
		. ".\n\n"
		. 'The QL given is the QL of the implant, not the cluster.',
	)]
	public function npreqCommand(
		CmdContext $context,
		ClusterGrade $grade,
		int $ql,
		#[NCA\Parameter\Str('jobe')] ?string $jobe,
	): void {
		if ($ql < 1 || $ql > 300) {
			$msg = B::error('Implants only exist in QLs between 1 and 300.');
			$context->reply($msg);
			return;
		}
		$isJobe = isset($jobe);
		if ($isJobe && $ql < Implant::JOBE_MIN_QL) {
			$context->reply(B::formatError('Jobe clusters cannot be inserted into implants below QL {ql}.', ql: Implant::JOBE_MIN_QL));
			return;
		}

		// The empty cluster (for empty slots) has no tradeskill
		$clusters = $this->db
			->table(Cluster::getTable())
			->where('jobe', $isJobe)
			->whereNotNull('tradeskill_id')
			->orderBy('long_name')
			->asObj(Cluster::class);
		if ($clusters->isEmpty()) {
			$context->reply(B::error('No cluster data found.'));
			return;
		}

		$fields = B::dl();
		foreach ($clusters as $cluster) {
			$required = Implant::getRequiredSkill($cluster, $grade, $ql);
			if ($isJobe) {
				$fields->addField(
					$cluster->long_name,
					B::dd($required, unit: '(' . ($cluster->tradeskill?->fullName() ?? '') . ')'),
				);
			} else {
				$fields->addField($cluster->long_name, $required);
			}
		}
		$window = B::window(
			($isJobe ? 'Tradeskill' : 'NP')
			. " requirement for each {$grade->value} "
			. ($isJobe ? 'Jobe ' : '')
			. "cluster (QL {$ql} implant)",
		)->add(B::section(
			title: $isJobe
				? 'Skill needed to insert a ' . "{$grade->value} Jobe cluster into a QL {$ql} implant:"
				: "NP needed to insert a {$grade->value} cluster into a QL {$ql} implant:",
		)->add($isJobe ? B::i('Jobe clusters need this tradeskill instead of Nanoprogramming.') : null, $fields));
		if (!$isJobe && $ql >= Implant::JOBE_MIN_QL) {
			$window->add(B::p(
				B::cmd("npreq {$grade->value} {$ql} jobe", 'Jobe clusters'),
				' need a tradeskill instead of Nanoprogramming.',
			));
		}
		$context->reply($window->asDocument());
	}

	/**
	 * Render the popup-window for a regular or jobe implant at a given QL
	 *
	 * The window carries the title "QL {ql} {implant name} Details"; the popup link
	 * inside the reply line uses {@see implantName()} as its label.
	 *
	 * @param int $ql The QL to render for
	 *
	 * @psalm-param int<1,300>    $ql   The QL to render for
	 */
	public function renderBlob(bool $jobe, int $ql): WindowBuilder {
		$specs = $this->getImplantQLSpecs($jobe, $ql);
		$impName = $this->implantName($jobe, $ql);
		$window = B::window("QL {$ql} {$impName} Details");

		$wearList = B::dl()->addField('Ability', $specs->requirements->abilities)->addField(
			'Treatment',
			$specs->requirements->treatment,
		);
		if ($specs->requirements->titleLevel > 0) {
			$wearList->addField('Title level', $specs->requirements->titleLevel);
		}
		$window->add(
			B::section('Requirements to wear')->add($wearList),
			B::section('Ability Clusters')->add($this->renderBonusFields($specs->abilities, $jobe)),
			B::section('Skill Clusters')->add($this->renderBonusFields($specs->skills, $jobe)),
		);

		$buildSection = B::section('Requirements to build')->add(
			$this->renderRequiredSkillRanges(false, $ql),
			B::i('The exact requirement depends on the implanted skill'),
		);
		if ($jobe) {
			$buildSection->add(
				$this->renderRequiredSkillRanges(true, $ql),
				B::i('Jobe clusters need this tradeskill instead of NP, depending on the cluster'),
			);
		}
		$window->add($buildSection);

		if ($jobe) {
			$cleanContent = B::p('Jobe Implants cannot be cleaned.');
		} elseif ($ql > 200) {
			$cleanContent = B::p('Refined Implants cannot be cleaned.');
		} else {
			$cleanContent = B::dl()->addField('NanoProgramming', $ql)->addField('Break&Entry', (int)floor(4.75 * $ql));
		}
		$window->add(B::section('Requirements to clean')->add($cleanContent));

		$minQL = $ql >= 201 ? 201 : 1;
		$window->add(B::section('Minimum Cluster QL')->add(
			B::dl()
				->addField('Shiny', max($minQL, $this->getClusterMinQl($ql, ClusterGrade::Shiny)))
				->addField('Bright', max($minQL, $this->getClusterMinQl($ql, ClusterGrade::Bright)))
				->addField('Faded', max($minQL, $this->getClusterMinQl($ql, ClusterGrade::Faded))),
		));

		return $window;
	}

	/**
	 * The name of the implant at this QL, used as the popup link's label
	 *
	 * @psalm-param int<1,300> $ql
	 */
	public function implantName(bool $jobe, int $ql): string {
		if (!$jobe) {
			return 'Implant';
		}
		return $ql >= 201 ? 'Implant with a shiny Jobe cluster and all other clusters filled' : 'Jobe Implant';
	}

	/**
	 * @psalm-param int<1,300> $ql
	 *
	 * @psalm-return int<1,300>
	 */
	public function getClusterMinQl(int $ql, ClusterGrade $grade): int {
		/** @var int<1,300> */
		$minQL = match ($grade) {
			ClusterGrade::Shiny => (int)floor($ql * 0.86),
			ClusterGrade::Bright => (int)floor($ql * 0.84),
			ClusterGrade::Faded => (int)floor($ql * 0.82),
		};
		return max(min($minQL, 300), 1);
	}

	/**
	 * Get the min- and max-requirement of the tradeskill to insert a cluster,
	 * because it varies by the skill being implanted
	 *
	 * @param bool $jobe If true, get the range for Jobe clusters, otherwise for RK clusters
	 * @param int  $ql   The QL of the implant to insert the clusters into
	 *
	 * @return array<string,MinMax> The min- and max-requirement per grade
	 *
	 * @psalm-param int<1,300> $ql
	 */
	public function getRequiredSkillRange(bool $jobe, int $ql): array {
		$ranges = [];
		foreach (ClusterGrade::cases() as $grade) {
			$column = "req_{$grade->value}";
			$query = $this->db->table(Cluster::getTable())->where('jobe', $jobe)->whereNotNull('tradeskill_id');
			$ranges[$grade->value] = new MinMax(
				min: Implant::getRequiredSkillForFactor(self::toFactor((clone $query)->min($column)), $ql),
				max: Implant::getRequiredSkillForFactor(self::toFactor((clone $query)->max($column)), $ql),
			);
		}
		return $ranges;
	}

	/**
	 * Returns the min- and max-ql for an implant to return a bonus
	 *
	 * @param ImplantBuff  $type  The cluster type (Skill or Ability)
	 * @param ClusterGrade $grade The cluster slot type (Shiny, Bright, or Faded)
	 * @param int          $bonus The bonus for which to return the QL-range
	 *
	 * @return ?MinMax The min- and the max-ql
	 */
	public function getBonusQLRange(ImplantBuff $type, ClusterGrade $grade, int $bonus): ?MinMax {
		$foundMinQL = 0;
		$foundMaxQL = 300;
		$ql = 1;
		$statBonus = 0;
		for (; $ql <= 300; $ql++) {
			$statBonus = Implant::getBuff($type, $grade, $ql);
			if ($statBonus > $bonus) {
				return new MinMax(min: $foundMinQL, max: $foundMaxQL);
			} elseif ($statBonus === $bonus) {
				$foundMaxQL = $ql;
				if ($foundMinQL === 0) {
					$foundMinQL = $ql;
				}
			}
		}
		if ($statBonus === $bonus) {
			return new MinMax(min: $foundMinQL, max: $foundMaxQL);
		}
		return null;
	}

	/**
	 * Get all specs of an implant at a certain ql
	 *
	 * @param int $ql The QL of the implant you want to build
	 */
	public function getImplantQLSpecs(bool $jobe, int $ql): ImplantSpecs {
		return new ImplantSpecs(
			ql: $ql,
			requirements: new ImplantRequirements(
				treatment: Implant::getRequirement(ImplantRequirement::Treatment, $jobe, $ql),
				abilities: Implant::getRequirement(ImplantRequirement::Ability, $jobe, $ql),
				titleLevel: Implant::getRequirement(ImplantRequirement::TitleLevel, $jobe, $ql),
			),
			skills: new ImplantBonusTypes(
				faded: $this->getBonusStatsForType(ImplantBuff::Skill, ClusterGrade::Faded, $ql),
				bright: $this->getBonusStatsForType(ImplantBuff::Skill, ClusterGrade::Bright, $ql),
				shiny: $this->getBonusStatsForType(ImplantBuff::Skill, ClusterGrade::Shiny, $ql),
			),
			abilities: new ImplantBonusTypes(
				faded: $this->getBonusStatsForType(ImplantBuff::Ability, ClusterGrade::Faded, $ql),
				bright: $this->getBonusStatsForType(ImplantBuff::Ability, ClusterGrade::Bright, $ql),
				shiny: $this->getBonusStatsForType(ImplantBuff::Ability, ClusterGrade::Shiny, $ql),
			),
		);
	}

	/**
	 * Render one field per cluster grade of a bonus type
	 *
	 * Every field reads like `Shiny:  44  (QL 147 - QL 150) -> 306 / 720`; the
	 * arrow-remainder is only there when a higher QL changes the requirements.
	 *
	 * @param ImplantBonusTypes $types The per-grade stats to render
	 */
	protected function renderBonusFields(ImplantBonusTypes $types, bool $jobe): DlBuilder {
		$list = B::dl();
		foreach ([$types->shiny, $types->bright, $types->faded] as $stats) {
			$noteArgs = [
				'min' => B::strong(B::number($stats->range->min, width: 3)),
				'max' => B::strong(B::number($stats->range->max, width: 3)),
			];
			if ($stats->range->max < 300) {
				$nextBest = $this->getImplantQLSpecs($jobe, $stats->range->max + 1);
				$noteArgs['arrow'] = B::text(
					B::style(StyleName::Yellow, ' -> '),
					B::strong($nextBest->requirements->abilities),
					' / ',
					B::strong($nextBest->requirements->treatment),
				);
			}
			$note = B::format('(QL {min} - QL {max}){arrow}', ...$noteArgs);
			$list->addField($stats->slot->name, B::dd($stats->buff, note: $note));
		}
		return $list;
	}

	/**
	 * Get the bonus stats for an implant slot and ql
	 *
	 * @param ImplantBuff  $type  Type of bonus (Skill or Ability)
	 * @param ClusterGrade $grade Shiny, Bright or Faded
	 * @param int          $ql    The QL of the implant
	 */
	protected function getBonusStatsForType(ImplantBuff $type, ClusterGrade $grade, int $ql): ImplantBonusStats {
		$buff = Implant::getBuff($type, $grade, $ql);
		$range = $this->getBonusQLRange($type, $grade, $buff);
		if (!isset($range)) {
			throw new Exception("Cannot calculate QL for giving +{$buff}");
		}
		return new ImplantBonusStats(slot: $grade, range: $range, buff: $buff);
	}

	/**
	 * Convert the result of an aggregate over a requirement column into a factor
	 *
	 * @throws UnexpectedValueException if the result is no number, e.g. because the table is empty
	 */
	private static function toFactor(mixed $value): float {
		if (!is_numeric($value)) {
			throw new UnexpectedValueException('The cluster table contains no requirements');
		}
		return (float)$value;
	}

	/**
	 * Render one field per grade with the range of the required skill,
	 * linking to the exact requirements per cluster
	 *
	 * @param bool $jobe If true, render the range for Jobe clusters, otherwise for RK clusters
	 *
	 * @psalm-param int<1,300> $ql
	 */
	private function renderRequiredSkillRanges(bool $jobe, int $ql): DlBuilder {
		$ranges = $this->getRequiredSkillRange($jobe, $ql);
		$list = B::dl();
		foreach (ClusterGrade::cases() as $grade) {
			$range = $ranges[$grade->value];
			$list->addField(
				B::cmd("npreq {$grade->value} {$ql}" . ($jobe ? ' jobe' : ''), ucfirst($grade->value)),
				B::dd(
					B::text(
						B::strong(B::number($range->min, width: 4)),
						'-',
						B::strong(B::number($range->max, width: 4))
					),
					note: $jobe ? 'tradeskill for Jobe' : 'NP',
					emphasised: false,
				),
			);
		}
		return $list;
	}
}
