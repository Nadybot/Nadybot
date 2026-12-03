<?php declare(strict_types=1);

namespace Nadybot\Modules\ITEMS_MODULE;

use AO\Markup\{Build as B, Content, Document, InlineContent};
use AO\Markup\Builder\CellBuilder;
use AO\Markup\Node\Align;
use Closure;
use Generator;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	CommandManager,
	DB,
	ModuleInstance,
	QueryBuilder,
	Safe,
	Types\CommandReply,
	Types\Profession,
	Util,
};
use Nadybot\Core\Types\{AccessLevel, CarrySlot, EnumBitfield, ItemFlag, Skill, WearSlot};
use Nadybot\Modules\SKILLS_MODULE\{
	BuffPerksController,
	Perk,
	SkillsController,
};

#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Buff'),
	NCA\DefineCommand(
		command: 'whatbuffs',
		accessLevel: AccessLevel::Guest,
		description: 'Find items or nanos that buff an ability or skill',
	),
	NCA\DefineCommand(
		command: 'whatbuffsfroob',
		accessLevel: AccessLevel::Guest,
		description: 'Find froob-friendly items or nanos that buff an ability or skill',
		alias: 'wbf'
	),
]
class WhatBuffsController extends ModuleInstance {
	private const string CREDITS = 'Item Extraction Info provided by AOIA+';

	/** How to mark if an item can only be equipped left or right */
	#[NCA\Setting\Options(options: [
		'Do not mark' => 0,
		'L/R' => 1,
		'L-Wrist/R-Wrist' => 2,
	])]
	public int $whatbuffsDisplay = 2;

	/** How to mark unique items */
	#[NCA\Setting\Options(options: [
		'Do not mark' => 0,
		'U' => 1,
		'Unique' => 2,
	])]
	public int $whatbuffsShowUnique = 2;

	/** How to mark nodrop items */
	#[NCA\Setting\Options(options: [
		'Do not mark' => 0,
		'ND' => 1,
		'Nodrop' => 2,
	])]
	public int $whatbuffsShowNodrop = 0;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private CommandManager $commandManager;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private BuffPerksController $buffPerksController;

	#[NCA\Inject]
	private SkillsController $skillsController;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/buffs.csv');
	}

	/** Show a list of attributes and skills that are being buffed */
	#[NCA\HandlesCommand('whatbuffs')]
	#[NCA\HandlesCommand('whatbuffsfroob')]
	public function whatbuffsCommand(CmdContext $context): void {
		$command = explode(' ', $context->message)[0];
		$froobFriendly = strtolower($command) === 'whatbuffsfroob';
		$this->showSkillChoice($context, $froobFriendly);
	}

	public function showSkillChoice(CommandReply $sendto, bool $froobFriendly): void {
		$command = 'whatbuffs' . ($froobFriendly ? 'froob' : '');
		$suffix = $froobFriendly ? 'Froob' : '';

		$skills = $this->db->table(ItemBuff::getTable())
			->select('attribute_id')
			->distinct()
			->pluckInts('attribute_id')
			->map(Skill::tryFrom(...))
			->keepOnly(Skill::class);
		$skills = $skills->sortUsing(static fn (Skill $s1): string => $s1->fullName());
		$links = $skills->map(static fn (Skill $skill): InlineContent => B::cmd("{$command} {$skill->value}", $skill->fullName()))->toList();
		$sendto->reply($this->choiceWindow("WhatBuffs{$suffix} - Choose Skill", 'Choose a skill', $links));
	}

	/** Search for buff items for a slot or skill/attribute */
	#[
		NCA\HandlesCommand('whatbuffs'),
		NCA\HandlesCommand('whatbuffsfroob')
	]
	public function whatbuffsOneWordCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $search
	): void {
		$command = explode(' ', $context->message)[0];
		$froobFriendly = strtolower($command) === 'whatbuffsfroob';
		$type = ucfirst(strtolower($this->resolveLocationAlias($search)));

		if ($this->verifySlot($type)) {
			$this->showSkillsBuffingType($type, $froobFriendly, $command, $context);
			return;
		}
		$this->handleOtherComandline($froobFriendly, $context, $search);
	}

	public function showSkillsBuffingType(string $type, bool $froobFriendly, string $command, CommandReply $sendto): void {
		if (!$this->verifySlot($type)) {
			$sendto->reply(B::formatError('Could not find any items of type <kbd>{type}</kbd>.', type: $type));
			return;
		}
		if ($type === 'Nanoprogram') {
			$query = $this->db->table(Buff::getTable(), 'b');
			$query
				->join(ItemBuff::getTable(as: 'ib'), 'ib.item_id', '=', 'b.id')
				->where(static function (QueryBuilder $query): void {
					$query->whereIn(
						'ib.attribute_id',
						[
							Skill::SkillLockModifier->value,
							Skill::AddNanoCost->value,
						]
					)->orWhere('ib.amount', '>', 0);
				})
				->groupBy('ib.attribute_id')
				->havingRaw($query->rawFunc('COUNT', 1) . ' > 0')
				->select([
					'ib.attribute_id AS skill',
					$query->raw($query->rawFunc('COUNT', 1, 'num')),
				]);
			if ($froobFriendly) {
				$query->where('b.froob_friendly', '=', true);
			}

			$data = $query->asObj(SkillBuffItemCount::class);
		} elseif ($type === 'Perk') {
			if ($froobFriendly) {
				$sendto->reply(B::error("Froobs don't have perks."));
				return;
			}

			/** @var Collection<int,int> */
			$perkBuffs = $this->buffPerksController->perks->reduce(
				/** @param Collection<int,int> $result */
				static function (Collection $result, Perk $perk): Collection {
					$skills = [];
					foreach ($perk->levels as $perkLevel) {
						foreach ($perkLevel->buffs as $skillId => $amount) {
							$negativeIsGood = Skill::tryFrom($skillId)?->negativeIsGood() ?? false;
							if ($negativeIsGood ? $amount < 0 : $amount > 0) {
								$skills[$skillId] = true;
							}
						}
					}
					foreach ($skills as $skillId => $true) {
						// @phpstan-ignore-next-line
						$result->put($skillId, $result->get($skillId, 0)+1);
					}
					return $result;
				},
				new Collection()
			);

			$data = $perkBuffs->map(static function (int $buff, int $skillId): SkillBuffItemCount {
				return new SkillBuffItemCount(
					skill: Skill::tryFrom($skillId),
					num: $buff,
				);
			});
		} else {
			$query = $this->db->table(AODBEntry::getTable(), 'i');
			$query
				->join(ItemType::getTable(as: 'it'), 'it.item_id', '=', 'i.highid')
				->join(ItemBuff::getTable(as: 'ib'), 'ib.item_id', '=', 'i.highid')
				->where('it.item_type', '=', $type)
				->whereNotIn('i.name', ['Brad Test Nano'])
				->groupBy('ib.attribute_id')
				->havingRaw($query->rawFunc('COUNT', 1) . ' > 0')
				->select([
					'ib.attribute_id AS skill',
					$query->raw($query->rawFunc('COUNT', 1, 'num')),
				]);
			if ($froobFriendly) {
				$query->where('i.froob_friendly', '=', true);
			}
			if ($this->itemsController->onlyItemsInGame) {
				$query->where('i.in_game', '=', true);
			}

			$data = $query->asObj(SkillBuffItemCount::class);
		}

		/** @var Collection<array-key,SkillBuffItemCount> */
		$sorted = $data->sortUsing(static fn (SkillBuffItemCount $b): ?string => $b->skill?->fullName());

		$links = [];
		foreach ($sorted as $row) {
			if (!isset($row->skill)) {
				continue;
			}
			$links []= B::text(B::cmd("{$command} {$type} {$row->skill->value}", $row->skill->fullName()), " ({$row->num})");
		}
		$suffix = $froobFriendly ? 'Froob' : '';
		$sendto->reply($this->choiceWindow("WhatBuffs{$suffix} {$type} - Choose Skill", 'Choose the skill to buff', $links));
	}

	/** Search for a slot and or skill/attribute to buff */
	#[NCA\HandlesCommand('whatbuffs')]
	#[NCA\HandlesCommand('whatbuffsfroob')]
	#[NCA\Help\Example('whatbuffs cl nanoprogram')]
	#[NCA\Help\Example('whatbuffs legs agility')]
	public function whatbuffs5Command(CmdContext $context, string $search): void {
		$command = explode(' ', $context->message)[0];
		$froobFriendly = strtolower($command) === 'whatbuffsfroob';
		$this->handleOtherComandline($froobFriendly, $context, $search);
	}

	/** @return Closure(Perk):bool */
	public function createPerkFilter(Skill $skill): Closure {
		return static function (Perk $perk) use ($skill): bool {
			foreach ($perk->levels as $level => $perkLevel) {
				if (!isset($perkLevel->buffs[$skill->value])) {
					continue;
				}
				$matches = $skill->negativeIsGood()
					? $perkLevel->buffs[$skill->value] < 0
					: $perkLevel->buffs[$skill->value] > 0;
				if ($matches) {
					return true;
				}
			}
			return false;
		};
	}

	public function handleOtherComandline(bool $froobFriendly, CmdContext $context, string $search): void {
		$tokens = explode(' ', $search);
		$skillSearch = Skill::tryFromName($search, true);
		if (isset($skillSearch)) {
			$tokens = [$search];
		}
		$firstType = ucfirst(strtolower($this->resolveLocationAlias($tokens[0])));
		$lastType = ucfirst(strtolower($this->resolveLocationAlias($tokens[count($tokens) - 1])));

		if (
			$this->verifySlot($firstType)
			&& (
				!array_key_exists(1, $tokens)
				|| !Safe::pregMatches("/^smt\.?$/i", $tokens[1])
			)
		) {
			array_shift($tokens);
			$context->reply($this->showSearchResults($firstType, implode(' ', $tokens), $froobFriendly));
			return;
		} elseif ($this->verifySlot($lastType)) {
			array_pop($tokens);
			$context->reply($this->showSearchResults($lastType, implode(' ', $tokens), $froobFriendly));
			return;
		}
		$skill = $search;
		$command = 'whatbuffs' . ($froobFriendly ? 'froob' : '');
		$suffix = $froobFriendly ? 'Froob' : '';

		$skills = Skill::getMatching($skill);
		$count = count($skills);

		if ($count === 0) {
			$context->reply(B::formatError('Could not find skill <kbd>{skill}</kbd>.', skill: $skill));
			return;
		}
		if ($count > 1) {
			$links = array_map(static fn (Skill $row): InlineContent => B::cmd("{$command} {$row->value}", $row->fullName()), $skills);
			$context->reply($this->choiceWindow("WhatBuffs{$suffix} - Choose Skill", 'Choose a skill', $links));
			return;
		}
		$skill = $skills[0];
		$itemQuery = $this->db->table(AODBEntry::getTable(), 'i');
		$itemQuery
			->join(ItemType::getTable(as: 'it'), 'it.item_id', '=', 'i.highid')
			->join(ItemBuff::getTable(as: 'ib'), 'ib.item_id', '=', 'i.highid')
			->where('ib.attribute_id', '=', $skill->value)
			->where('ib.amount', $skill->negativeIsGood() ? '<' : '>', 0)
			->groupBy('i.name', 'it.item_type', 'i.lowql', 'i.highql', 'ib.amount')
			->select('it.item_type');
		$nanoQuery = $this->db->table(Buff::getTable(), 'b');
		$nanoQuery
			->join(ItemBuff::getTable(as: 'ib'), 'ib.item_id', '=', 'b.id')
			->where('ib.attribute_id', '=', $skill->value)
			->where('ib.amount', $skill->negativeIsGood() ? '<' : '>', 0)
			->select(
				$nanoQuery->raw(
					$nanoQuery->grammar->quoteString('Nanoprogram').
					' AS ' . $nanoQuery->grammar->wrap('item_type')
				)
			);
		if ($froobFriendly) {
			$itemQuery->where('i.froob_friendly', '=', true);
			$nanoQuery->where('b.froob_friendly', '=', true);
		}
		if ($this->itemsController->onlyItemsInGame) {
			$itemQuery->where('i.in_game', '=', true);
		}
		$innerQuery = $itemQuery
			->unionAll($nanoQuery);
		$query = $this->db->fromSub($innerQuery, 'foo');
		$query
			->groupBy('foo.item_type')
			->orderBy('foo.item_type')
			->select(['foo.item_type', $query->raw($query->rawFunc('COUNT', '*', 'num'))]);
		$data = $query->asObj(SkillBuffTypeCount::class);
		if (!$froobFriendly) {
			$numPerks = $this->buffPerksController->perks->filter(
				$this->createPerkFilter($skill)
			)->count();
			$perkCount = new SkillBuffTypeCount(
				item_type: 'Perk',
				num: $numPerks,
			);
			$data = $data->push($perkCount)->sortBy('item_type');
		}
		if (count($data) === 0) {
			$context->reply(B::format(
				'There are currently no known items or nanos buffing <strong>{skill}</strong>.',
				skill: $skill->fullName(),
			));
			return;
		}
		$links = $data->map(
			static fn (SkillBuffTypeCount $row): InlineContent => B::text(
				B::cmd("{$command} {$row->item_type} {$skill->value}", ucfirst($row->item_type)),
				" ({$row->num})",
			)
		)->toList();
		$context->reply($this->choiceWindow("WhatBuffs{$suffix} {$skill->fullName()} - Choose Type", 'Choose buff type', $links));
	}

	/** Gives a window with all items buffing $skill in slot $category */
	public function getSearchResults(string $category, Skill $skill, bool $froobFriendly): Content {
		$suffix = $froobFriendly ? 'Froob' : '';
		$addNotInGameNotice = false;
		if ($category === 'Nanoprogram') {
			$query = $this->db->table(Buff::getTable(), 'b');
			$query
				->join(ItemBuff::getTable(as: 'ib'), 'ib.item_id', 'b.id')
				->leftJoin(AODBEntry::getTable(as: 'a'), 'a.lowid', 'b.use_id')
				->where('ib.attribute_id', $skill->value)
				->where(static function (QueryBuilder $query): void {
					$query->whereIn('ib.attribute_id', [
						Skill::SkillLockModifier->value,
						Skill::AddNanoCost->value,
					])
					->orWhere('ib.amount', '>', 0);
				})->whereNotIn('b.name', [
					'Ineptitude Transfer',
					'Accumulated Interest',
					'Unforgiven Debts',
					'Payment Plan',
				])->orderByDesc('ib.amount')
				->orderBy('b.name')
				->select([
					'b.*', 'ib.amount', 'a.lowid', 'a.highid',
					'a.lowql', 'a.name AS use_name',
				]);
			if ($froobFriendly) {
				$query->where('b.froob_friendly', true);
			}

			$data = $query->asObj(NanoBuffSearchResult::class);
			if ($data->isNotEmpty() && $data->lastOrFail()->amount < 0) {
				$data = $data->reverse();
			}
			$result = $this->formatBuffs($data, $skill);
		} elseif ($category === 'Perk') {
			if ($froobFriendly) {
				return B::error("Froobs don't have perks.");
			}

			$perks = $this->buffPerksController->perks->filter(
				$this->createPerkFilter($skill)
			);
			$data = [];
			$perks->each(static function (Perk $perk, string $perkName) use (&$data, $skill): void {
				foreach ($perk->levels as $perkLevel) {
					if (!isset($perkLevel->buffs[$skill->value])) {
						continue;
					}
					$result = new PerkBuffSearchResult(
						name: $perk->name,
						amount: $perkLevel->buffs[$skill->value],
						expansion: $perk->expansion,
						perk_level: $perkLevel->perk_level,
						profs: implode(',', $perkLevel->professions),
					);
					$data []= $result;
				}
			});
			$data = $this->generatePerkBufflist($data);
			$result = $this->formatPerkBuffs($data, $skill);
		} else {
			$query = $this->db->table(AODBEntry::getTable(), 'a');
			$query
				->join(ItemType::getTable(as: 'i'), 'i.item_id', 'a.highid')
				->join(ItemBuff::getTable(as: 'b'), 'b.item_id', 'a.highid')
				->leftJoin(ItemBuff::getTable(as: 'b2'), 'b2.item_id', 'a.lowid')
				->where('b.attribute_id', $skill->value)
				->where('b2.attribute_id', $skill->value)
				->where('i.item_type', $category)
				->where('b.amount', $skill->negativeIsGood() ? '<' : '>', 0)
				->groupBy([
					'a.name', 'a.lowql', 'a.highql', 'b.amount', 'b2.amount', 'a.lowid',
					'a.highid', 'a.icon', 'a.froob_friendly', 'a.slot', 'a.properties', 'a.flags',
					'a.in_game', 'a.type', 'a.high_name', 'a.low_ref_ql', 'a.high_ref_ql',
				])->orderByDesc($query->raw($query->colFunc('ABS', 'b.amount')))
				->orderByDesc('name')
				->select([
					'a.*', 'b.amount', 'b2.amount AS low_amount',
				]);
			if ($froobFriendly) {
				$query->where('a.froob_friendly', true);
			}
			if ($this->itemsController->onlyItemsInGame) {
				$query->where('a.in_game', true);
			}

			$data = $query->asObj(ItemBuffSearchResult::class);
			$specialsById = $this->skillsController->getWeaponAttributes(
				aoid: $data->pluckInts('highid')->toList()
			)->keyByInt('id');
			$data->each(static function (ItemBuffSearchResult $item) use ($specialsById): void {
				if (($specials = $specialsById->get($item->highid)) === null) {
					$item->multi_m = null;
					$item->multi_r = null;
					return;
				}
				$item->multi_m = $specials->multi_m;
				$item->multi_r = $specials->multi_r;
			});
			if ($data->isNotEmpty() && $data->lastOrFail()->amount < 0) {
				$data = $data->reverse();
			}
			$result = $this->formatItems($data, $skill, $category);
			if ($data->first(static fn (ItemBuffSearchResult $i): bool => !$i->in_game)) {
				$addNotInGameNotice = true;
			}
		}

		if ($result->numItems === 0) {
			return B::format(
				'No items found of type <strong>{category}</strong> that buff <strong>{skill}</strong>.',
				category: $category,
				skill: $skill->fullName(),
			);
		}
		$footer = [];
		if ($addNotInGameNotice) {
			$footer []= B::format('<red>(!)</red> means: This item is GM/ARK-only, not in the game, or unavailable');
		}
		$footer []= B::text(self::CREDITS);
		return B::window("WhatBuffs{$suffix} - {$category} {$skill->fullName()} ({$result->numItems})")
			->add($result->content, B::footer(...self::lines($footer)))
			->asDocument();
	}

	/** Check if a slot (fingers, chest) exists */
	public function verifySlot(string $type): bool {
		return $this->db->table(ItemType::getTable())
			->where('item_type', $type)
			->exists() || strtolower($type) === 'perk';
	}

	/**
	 * Format a list of item buff search results
	 *
	 * @param iterable<array-key,ItemBuffSearchResult> $items The items that matched the search
	 */
	public function formatItems(iterable $items, Skill $skill, string $category): RenderedList {
		$showUniques = $this->whatbuffsShowUnique;
		$showNodrops = $this->whatbuffsShowNodrop;
		$table = B::table();

		/** @var array<int,ItemBuffSearchResult> */
		$itemMapping = [];
		$maxQL = [];
		$maxAmount = [];
		$items = new Collection($items);
		foreach ($items as $item) {
			if ($item->amount === $item->low_amount) {
				$item->highql = $item->lowql;
			}
			// Some items are not in game with the maximum possible QL
			// Replace the shown QL with the maximum possible QL
			$maxQL[$item->lowid] = $item->highql;
			$maxAmount[$item->lowid] = $item->amount;
			if (
				$item->highql > 250 && (
					str_contains($item->name, ' Filigree Ring set with a ')
					|| strncmp($item->name, 'Universal Advantage - ', 22) === 0
				)
			) {
				$item->amount = Util::interpolate($item->lowql, $item->highql, $item->low_amount??$item->amount, $item->amount, 250);
				$item->highql = 250;
			}
			if ($item->lowid === $item->highid) {
				$itemMapping[$item->lowid] = $item;
			}
		}
		$multiplier = 1;
		if ($skill->negativeIsGood()) {
			$multiplier = -1;
		}
		$items = $items->uasort(
			static function (ItemBuffSearchResult $a, ItemBuffSearchResult $b) use ($multiplier): int {
				return ($b->amount <=> $a->amount) * $multiplier;
			}
		);
		$ignoreItems = [];
		foreach ($items as $item) {
			$highid = $item->highid;
			if ($highid !== $item->lowid && isset($itemMapping[$highid])) {
				$highid = $itemMapping[$highid]->highid;
				$item->highql = $itemMapping[$highid]->highql;
				$ignoreItems []= $itemMapping[$highid];
			}
		}
		foreach ($items as $item) {
			if (in_array($item, $ignoreItems, true)) {
				continue;
			}
			$sign = ($item->amount > 0) ? '+' : '-';
			$breakpoints = null;
			if ($item->amount > ($item->low_amount??0)) {
				if ($this->commandManager->cmdEnabled('bestql')) {
					$breakpoints = B::cmd(
						B::text(
							"bestql {$item->lowql} {$item->low_amount} {$maxQL[$item->lowid]} {$maxAmount[$item->lowid]} ",
							$item->itemLink(ql: 0),
						),
						'Breakpoints'
					);
				}
			}
			$marks = [];
			if ($item->flags->has(ItemFlag::UNIQUE) && $showUniques) {
				$marks []= $showUniques === 1 ? 'U' : 'Unique';
			}
			if ($item->flags->has(ItemFlag::NO_DROP) && $showNodrops) {
				$marks []= $showNodrops === 1 ? 'ND' : 'Nodrop';
			}
			$table->addRow(
				self::amount($sign . abs($item->amount), $skill),
				B::join([
					B::text($this->getSlotPrefix($item, $category), $item->itemLink($item->highql)),
					$item->in_game ? null : B::red('(!)'),
					($item->amount > ($item->low_amount??0)) ? "({$item->low_amount} - {$item->amount})" : null,
					$breakpoints,
					...$marks,
				], ' '),
			);
		}

		$title = ucfirst($this->locationToItem($category)) . " that buff {$skill->fullName()}";
		return new RenderedList(numItems: count($items), content: B::section($title)->add($table));
	}

	/**
	 * @param iterable<NanoBuffSearchResult> $items
	 *
	 * @return Generator<array-key,NanoBuffSearchResult>
	 */
	public function groupDrainsAndWrangles(iterable $items): Generator {
		$groups = [
			'/(Divest|Deprive) Skills.*Transfer/',
			'/(Ransack|Plunder) Skills.*Transfer/',
			'/^Umbral Wrangler/',
			'/^Team Skill Wrangler/',
			'/^Skill Wrangler/',
		];
		$highestOfGroup = [];
		foreach ($items as $item) {
			$skip = false;
			foreach ($groups as $group) {
				if (Safe::pregMatches($group, $item->name)) {
					if (array_key_exists($group, $highestOfGroup)) {
						$highestOfGroup[$group]->low_ncu = $item->ncu;
						$highestOfGroup[$group]->low_amount = $item->amount;
						$skip = true;
					} else {
						$highestOfGroup[$group] = $item;
					}
				}
			}
			if ($skip === false) {
				yield $item;
			}
		}
	}

	/** @param iterable<PerkBuffSearchResult> $perks */
	public function formatPerkBuffs(iterable $perks, Skill $skill): RenderedList {
		$table = B::table();
		$numPerks = 0;
		foreach ($perks as $perk) {
			$numPerks++;
			$professions = explode(',', $perk->profs);
			$color = $perk->expansion === 'ai' ? B::green(...) : B::strong(...);
			$profs = (count($professions) < 14)
				? B::join(array_map(
					static fn (string $long): InlineContent => $color(Profession::fromName($long)->short()),
					$professions
				))
				: $color('All');
			$sign = ($perk->amount > 0) ? '+' : '-';
			$table->addRow(
				self::amount($sign . abs($perk->amount), $skill),
				B::text($perk->name, ' (', $profs, ')'),
			);
		}

		return new RenderedList(
			numItems: $numPerks,
			content: B::section("Perks that buff {$skill->fullName()}")->add($table),
		);
	}

	/** @param iterable<array-key,NanoBuffSearchResult> $items */
	public function formatBuffs(iterable $items, Skill $skill): RenderedList {
		$items = (new Collection($items))->filter(
			static function (NanoBuffSearchResult $nano): bool {
				return !Safe::pregMatches("/^Composite .+ Expertise \(\d hours\)$/", $nano->name);
			}
		)->values();
		$table = B::table();
		$items = $this->groupDrainsAndWrangles($items);
		$numItems = 0;
		foreach ($items as $item) {
			$numItems++;
			if ($item->ncu === 999) {
				$item->ncu = 0;
			}
			$ncu = (isset($item->low_ncu, $item->low_amount))
				? B::format(
					'({lowNcu} NCU (<strong>{lowAmount}</strong>) - {ncu} NCU (<strong>{amount}</strong>))',
					lowNcu: $item->low_ncu,
					lowAmount: $item->low_amount,
					ncu: $item->ncu,
					amount: $item->amount,
				)
				: "({$item->ncu} NCU)";
			$from = null;
			if (isset($item->lowid) && $item->lowid > 0 && isset($item->lowql)) {
				$from = B::text('(from ', B::item($item->lowid, $item->highid ?? $item->lowid, $item->lowql, $item->use_name ?? ''), ')');
			}
			$table->addRow(
				self::amount((string)$item->amount, $skill),
				B::join([B::nano($item->id, $item->name), $ncu, $from], ' '),
			);
		}

		return new RenderedList(
			numItems: $numItems,
			content: B::section("Nanoprograms that buff {$skill->fullName()}")->add($table),
		);
	}

	/** Show what buffs $skillName in slot $category */
	public function showSearchResults(string $category, string $skillName, bool $froobFriendly): Content {
		$category = ucfirst(strtolower($category));

		$skills = Skill::getMatching($skillName);
		$count = count($skills);

		if ($count === 0) {
			return B::formatError('Could not find any skills matching <kbd>{skill}</kbd>.', skill: $skillName);
		} elseif ($count === 1) {
			return $this->getSearchResults($category, $skills[0], $froobFriendly);
		}
		$command = 'whatbuffs' . ($froobFriendly ? 'froob' : '');
		$suffix = $froobFriendly ? 'Froob' : '';
		$links = array_map(
			static fn (Skill $skill): InlineContent => B::cmd("{$command} {$category} {$skill->value}", $skill->fullName()),
			$skills
		);
		return $this->choiceWindow("WhatBuffs{$suffix} - Choose Skill", 'Choose a skill', $links);
	}

	/**
	 * The amount of a buff in its skill's unit
	 *
	 * The number is the cell's content, so that the table aligns it.
	 */
	private static function amount(string $amount, Skill $skill): CellBuilder {
		return B::td(B::text(B::strong($amount), $skill->unit()), align: Align::Right);
	}

	/**
	 * A window to choose from a list of links, one per line
	 *
	 * @param list<InlineContent> $links
	 */
	private function choiceWindow(string $title, string $heading, array $links): Document {
		return B::window($title)
			->add(B::section($heading)->add(B::p(...self::lines($links))), B::footer(self::CREDITS))
			->asDocument();
	}

	/**
	 * The given lines, with line breaks between them
	 *
	 * @param list<InlineContent> $lines
	 *
	 * @return list<InlineContent>
	 */
	private static function lines(array $lines): array {
		$result = [];
		foreach ($lines as $line) {
			if (count($result) > 0) {
				$result []= B::br();
			}
			$result []= $line;
		}
		return $result;
	}

	/**
	 * @param iterable<PerkBuffSearchResult> $data
	 *
	 * @return Collection<array-key,PerkBuffSearchResult>
	 */
	private function generatePerkBufflist(iterable $data): Collection {
		/** @var array<string,PerkBuffSearchResult> */
		$result = [];
		foreach ($data as $perk) {
			if (!isset($perk->name)) {
				continue;
			}
			if (!isset($result[$perk->name])) {
				$result[$perk->name] = $perk;
			} else {
				$result[$perk->name]->amount += $perk->amount;
			}
			$profs = explode(',', $perk->profs);
			foreach ($profs as $prof) {
				$result[$perk->name]->profMax[$prof] += $perk->amount;
			}
		}

		/** @var Collection<array-key,PerkBuffSearchResult> */
		$newData = new Collection();
		// If a perk has different max levels for profs, we create one entry for each of the
		// buff levels, so 1 perk can appear several times with different max buffs
		foreach ($result as $perk => $perkData) {
			/** @var PerkBuffSearchResult $perkData */
			$diffValues = array_unique(array_values($perkData->profMax));
			foreach ($diffValues as $buffValue) {
				$profs = [];
				foreach ($perkData->profMax as $prof => $profBuff) {
					if ($profBuff === $buffValue) {
						$profs []= $prof;
					}
				}
				$obj = clone $perkData;
				$obj->amount = $buffValue;
				$obj->profs = implode(',', $profs);
				$obj->profMax = [];
				$newData->push($obj);
			}
		}
		return $newData->uasort(
			static function (PerkBuffSearchResult $p1, PerkBuffSearchResult $p2): int {
				if ($p2->amount === $p1->amount) {
					return strcmp($p1->name??'', $p2->name??'');
				}
				return $p2->amount <=> $p1->amount;
			}
		);
	}

	private function getSlotPrefix(ItemBuffSearchResult $item, string $category): string {
		if (!($item->slot instanceof EnumBitfield)) {
			return '';
		}
		$markSetting = $this->whatbuffsDisplay;
		$result = '';
		if ($item->multi_m !== null || $item->multi_r !== null) {
			if ($item->slot->hasAll(CarrySlot::LeftHand, CarrySlot::RightHand)) {
				return '2x ';
			} elseif ($item->slot->has(CarrySlot::LeftHand)) {
				$result = 'L-Hand ';
			} else {
				$result = 'R-Hand ';
			}
		} elseif ($category === 'Arms') {
			if ($item->slot->hasAll(WearSlot::LeftArm, WearSlot::RightArm)) {
			} elseif ($item->slot->has(WearSlot::LeftArm)) {
				$result = 'L-Arm ';
			} elseif ($item->slot->has(WearSlot::RightArm)) {
				$result = 'R-Arm ';
			}
		} elseif ($category === 'Wrists') {
			if ($item->slot->hasAll(WearSlot::LeftWrist, WearSlot::RightWrist)) {
			} elseif ($item->slot->has(WearSlot::LeftWrist)) {
				$result = 'L-Wrist ';
			} elseif ($item->slot->has(WearSlot::RightWrist)) {
				$result = 'R-Wrist ';
			}
		} elseif ($category === 'Fingers') {
			if ($item->slot->hasAll(WearSlot::LeftFinger, WearSlot::RightFinger)) {
			} elseif ($item->slot->has(WearSlot::LeftFinger)) {
				$result = 'L-Finger ';
			} elseif ($item->slot->has(WearSlot::RightFinger)) {
				$result = 'R-Finger ';
			}
		} elseif ($category === 'Shoulders') {
			if ($item->slot->hasAll(WearSlot::LeftShoulder, WearSlot::RightShoulder)) {
			} elseif ($item->slot->has(WearSlot::LeftShoulder)) {
				$result = 'L-Shoulder ';
			} elseif ($item->slot->has(WearSlot::RightShoulder)) {
				$result = 'R-Shoulder ';
			}
		}
		if ($markSetting === 0) {
			return '';
		}
		if ($markSetting === 1 && strlen($result) > 1) {
			return substr($result, 0, 1) . ' ';
		}
		return $result;
	}

	/** Convert a location (arms) to item type (sleeves) */
	private function locationToItem(string $location): string {
		$location = strtolower($location);
		$map = [
			'arms' => 'sleeves',
			'back' => 'back-items',
			'deck' => 'deck-items',
			'feet' => 'boots',
			'fingers' => 'rings',
			'hands' => 'gloves',
			'head' => 'helmets',
			'hud' => 'HUD-items',
			'legs' => 'pants',
			'neck' => 'neck-items',
			'wrists' => 'wrist items',
			'use' => 'usable items',
		];
		if (isset($map[$location])) {
			return $map[$location];
		}
		return rtrim($location, 's') . 's';
	}

	/** Resolve aliases for locations like arms and sleeves  into proper locations */
	private function resolveLocationAlias(string $location): string {
		$location = strtolower($location);
		$map = [
			'arm' => 'arms',
			'sleeve' => 'arms',
			'sleeves' => 'arms',
			'ncu' => 'deck',
			'contracts' => 'contract',
			'belt' => 'deck',
			'boots' => 'feet',
			'foot' => 'feet',
			'ring' => 'fingers',
			'rings' => 'fingers',
			'finger' => 'fingers',
			'gloves' => 'hands',
			'glove' => 'hands',
			'gauntlets' => 'hands',
			'gauntlet' => 'hands',
			'hand' => 'hands',
			'helmets' => 'head',
			'helmet' => 'head',
			'pants' => 'legs',
			'pant' => 'legs',
			'perks' => 'perk',
			'weapons' => 'weapon',
			'shoulder' => 'shoulders',
			'wrist' => 'wrists',
		];
		return $map[$location] ?? $location;
	}
}
