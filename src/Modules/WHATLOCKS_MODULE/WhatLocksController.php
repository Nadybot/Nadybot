<?php declare(strict_types=1);

namespace Nadybot\Modules\WHATLOCKS_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Node\Align;
use DateTimeZone;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
	Types\Skill,
};
use Nadybot\Core\Exceptions\UserException;
use Nadybot\Modules\ITEMS_MODULE\ItemsController;

use Safe\DateTimeImmutable;
use Throwable;

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'whatlocks',
		accessLevel: AccessLevel::Guest,
		description: 'List skills locked by using items',
	)
]
class WhatLocksController extends ModuleInstance {
	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/what_locks.csv');
	}

	/** Search for a list of skills that can be locked and how many items lock it */
	#[NCA\HandlesCommand('whatlocks')]
	public function whatLocksCommand(CmdContext $context): void {
		$query = $this->db->table(WhatLocks::getTable())->groupBy('skill_id');

		try {
			$counts = $query->select(
				['skill_id AS skill', $query->raw($query->rawFunc('COUNT', '*', 'amount'))]
			)->whereNotNull('skill_id')
			->asObj(SkillCount::class)
			->sortUsing(static fn (SkillCount $s): string => $s->skill->fullName());
		} catch (Throwable $e) {
			throw new UserException(message: 'Unknown skill found', previous: $e);
		}
		$table = B::table();
		foreach ($counts as $row) {
			$table->addRow(
				B::td($row->amount, align: Align::Right),
				B::cmd("whatlocks {$row->skill->fullName()}", $row->skill->fullName()),
			);
		}
		$title = $counts->count() . ' skills that can be locked by items';
		$window = B::window($title)->add(B::section('Choose a skill to see which items lock it', $table));
		$context->reply(B::format('{skills} found.', skills: $window->link($title)));
	}

	/**
	 * Get a dialog to choose which skill to search for locks
	 *
	 * @param Skill $skills A list of skills to choose from
	 *
	 * @return Content The complete dialogue
	 */
	public function getSkillChoiceDialog(Skill ...$skills): Content {
		usort($skills, static function (Skill $a, Skill $b): int {
			return strnatcmp($a->fullName(), $b->fullName());
		});
		$list = B::ul();
		foreach ($skills as $skill) {
			$list->addItem(B::cmd("whatlocks {$skill->fullName()}", $skill->fullName()));
		}
		return B::window('WhatLocks - Choose Skill')->add($list)->asDocument();
	}

	/** Search for a list of items that lock a specific skill */
	#[NCA\HandlesCommand('whatlocks')]
	public function whatLocksSkillCommand(CmdContext $context, string $skill): void {
		$skills = Skill::getMatching($skill);
		if (!count($skills)) {
			$context->reply(B::formatError('Could not find any skills matching <kbd>{skill}</kbd>.', skill: $skill));
			return;
		} elseif (count($skills) > 1) {
			$context->reply($this->getSkillChoiceDialog(...$skills));
			return;
		}

		$items = $this->db->table(WhatLocks::getTable())
			->where('skill_id', $skills[0]->value)
			->orderBy('duration')
			->asObj(WhatLocks::class);
		if ($items->isEmpty()) {
			$context->reply(B::formatError(
				'There is currently no item in the game locking <strong>{skill}</strong>.',
				skill: $skills[0]->fullName(),
			));
			return;
		}

		$itemIds = $items->whereNotNull('item_id')->pluckInts('item_id')->toList();
		$itemsById = $this->itemsController->getByIDs(...$itemIds)
			->keyByInt('lowid');
		$items->each(static function (WhatLocks $item) use ($itemsById): void {
			$item->item = $itemsById->get($item->item_id);
		});
		$table = B::table();
		foreach ($items as $item) {
			if (isset($item->item)) {
				$table->addRow(
					B::td(self::shortDuration($item->duration), align: Align::Right),
					$item->item->itemLink($item->item->lowql),
				);
			}
		}
		$window = B::window('The following ' . $items->count() . ' items lock ' . $skills[0]->fullName())
			->add($table);
		$context->reply(B::format(
			'{items} found that lock <strong>{skill}</strong>.',
			items: $window->link($items->count() . ' items'),
			skill: $skills[0]->fullName(),
		));
	}

	/**
	 * A short duration like "2h 05m 00s", without the leading units that are 0
	 *
	 * @param int $duration The duration in seconds
	 */
	public static function shortDuration(int $duration): string {
		$short = (new DateTimeImmutable(timezone: new DateTimeZone('UTC')))
			->setTimestamp($duration)
			->format('j\\d, H\\h i\\m s\\s');
		// Decrease days by 1, because the first day of the year is 1, but for
		// duration reasons, it must be 0
		$short = Safe::pregReplaceCallback(
			"/^(\d+)/",
			static function (array $match): string {
				return (string)((int)$match[1] - 1);
			},
			$short
		);
		$superfluous = strlen(Safe::pregReplace('/^([0, dhm]*).*/', '$1', $short));
		return substr($short, $superfluous);
	}
}
