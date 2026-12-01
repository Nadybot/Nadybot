<?php declare(strict_types=1);

namespace Nadybot\Modules\TRICKLE_MODULE;

use AO\Markup\{Build as B, Content, Document};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	Safe,
	Types\Ability,
	Types\AccessLevel,
	Types\Skill,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'trickle',
		accessLevel: AccessLevel::Guest,
		description: 'Shows how much skills you will gain by increasing an ability',
	)
]
class TrickleController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/trickle.csv');
	}

	/** Show which and how much your skills will increase by increasing all abilities by &lt;amount&gt; */
	#[NCA\HandlesCommand('trickle')]
	#[NCA\Help\Example('<symbol>trickle all 12')]
	public function trickleAllSkillsCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('all')] string $attributes,
		int $amount,
	): void {
		$this->trickle1Command(
			$context,
			"str {$amount}",
			"sta {$amount}",
			"agi {$amount}",
			"sen {$amount}",
			"int {$amount}",
			"psy {$amount}",
		);
	}

	/**
	 * Show which and how much your skills will increase by increasing an ability:
	 *
	 * Valid abilities are: agi, int, psy, sta, str, sen
	 */
	#[NCA\HandlesCommand('trickle')]
	#[NCA\Help\Example('<symbol>trickle agi 4 str 4')]
	public function trickle1Command(
		CmdContext $context,
		#[NCA\Parameter\Regexp("\w+\s+\d+", example: '&lt;ability&gt; &lt;amount&gt;')] string ...$pairs
	): bool {
		if (str_starts_with($pairs[0], 'all')) {
			return false;
		}
		$abilities = new AbilityConfig();

		foreach ($pairs as $pair) {
			[$abilityName, $amount] = Safe::pregSplit("/\s+/", $pair);
			$ability = Ability::tryFromShort($abilityName);
			if ($ability === null) {
				$context->reply(B::error(B::format(
					'Unknown ability <kbd>{ability}</kbd>.',
					ability: $abilityName,
				)));
				return true;
			}

			$abilities->add($ability, (int)$amount);
		}

		$msg = $this->processAbilities($abilities);
		$context->reply($msg);
		return true;
	}

	/**
	 * Show which and how much your skills will increase by increasing an ability:
	 *
	 * Valid abilities are: agi, int, psy, sta, str, sen
	 */
	#[NCA\HandlesCommand('trickle')]
	#[NCA\Help\Example('<symbol>trickle 5 str 10 sen')]
	public function trickle2Command(
		CmdContext $context,
		#[NCA\Parameter\Regexp("\d+\s+\w+", '&lt;amount&gt; &lt;ability&gt;')] string ...$pairs
	): void {
		$abilities = new AbilityConfig();

		foreach ($pairs as $pair) {
			[$amount, $abilityName] = Safe::pregSplit("/\s+/", $pair);
			$ability = Ability::tryFromShort($abilityName);
			if ($ability === null) {
				$context->reply(B::error(B::format(
					'Unknown ability <kbd>{ability}</kbd>.',
					ability: $abilityName,
				)));
				return;
			}

			$abilities->add($ability, (int)$amount);
		}

		$msg = $this->processAbilities($abilities);
		$context->reply($msg);
	}

	/** See how much of each ability is needed to trickle a skill by 1 point */
	#[NCA\HandlesCommand('trickle')]
	#[NCA\Help\Example('<symbol>trickle treatment')]
	public function trickleSkillCommand(CmdContext $context, string $skill): void {
		$skills = Skill::getMatching($skill);
		$data = $this->db->table(Trickle::getTable())
			->whereIn('skill_id', array_column($skills, 'value'))
			->asObj(Trickle::class);
		$count = $data->count();
		if ($count === 0) {
			$context->reply(B::format(
				'Could not find any skills for search <kbd>{search}</kbd>',
				search: $skill,
			));
			return;
		}
		if ($count === 1) {
			$context->reply(B::format(
				'To trickle 1 skill point into <strong>{skill}</strong>, you need {amounts}',
				skill: $data[0]->skill->fullName(),
				amounts: $this->getTrickleAmounts($data[0]),
			));
			return;
		}
		$amounts = B::dl();
		foreach ($data as $row) {
			$amounts->addField($row->skill->fullName(), $this->getTrickleAmounts($row));
		}
		$context->reply(
			B::window("Trickle Info: {$skill}")
				->add(B::section('Required to increase skill by 1')->add($amounts))
				->asDocument()
		);
	}

	public function getTrickleAmounts(Trickle $row): string {
		$reqs = [];
		foreach (Ability::cases() as $ability) {
			$amount = $row->get($ability);
			if ($amount <= 0) {
				continue;
			}
			$value = round(4 / $amount, 2);
			$reqs []= "{$value} {$ability->name}";
		}
		$msg = (new Collection($reqs))->join(', ', ' or ');
		return $msg;
	}

	/** @return Collection<int,Trickle> */
	public function getTrickleResults(AbilityConfig $abilities): Collection {
		return $this->db->table(Trickle::getTable())
			->orderBy('id')
			->select('*')
			->asObj(Trickle::class)
			->filter(static function (Trickle $row) use ($abilities): bool {
				$row->amount = $row->amountAgi * $abilities->agi
					+ $row->amountInt * $abilities->int
					+ $row->amountPsy * $abilities->psy
					+ $row->amountSen * $abilities->sen
					+ $row->amountSta * $abilities->sta
					+ $row->amountStr * $abilities->str;
				return $row->amount > 0;
			});
	}

	/**
	 * One section per skill group, with how much each skill increases
	 *
	 * The amounts come first, aligned, followed by the skill.
	 *
	 * @param iterable<Trickle> $results
	 *
	 * @return list<Content>
	 */
	public function formatOutput(iterable $results): array {
		/** @var array<string,\AO\Markup\Builder\DlBuilder> */
		$groups = [];
		foreach ($results as $result) {
			$groups[$result->groupName] ??= B::dl()->ddFirst();
			$groups[$result->groupName]->addField(
				B::skill($result->skill->value, $result->skill->inGame()),
				number_format(($result->amount ?? 0) / 4, 2),
			);
		}

		$sections = [];
		foreach ($groups as $groupName => $skills) {
			$sections []= B::section($groupName)->add($skills);
		}
		return $sections;
	}

	private function processAbilities(AbilityConfig $abilities): Document {
		$msgParts = [];

		/** @var array<string,int> */
		$vars = get_object_vars($abilities);
		foreach ($vars as $short => $bonus) {
			if ($bonus > 0) {
				$abiLong = Ability::tryFromShort($short)->name ?? 'Unknown ability';
				$msgParts []= "{$abiLong}: {$bonus}";
			}
		}
		$title = 'Trickle Results for ' . implode(', ', $msgParts);

		return B::window($title)
			->add(...$this->formatOutput($this->getTrickleResults($abilities)))
			->add(B::footer('By Tyrence (RK2), inspired by the Bebot command of the same name'))
			->asDocument();
	}
}
