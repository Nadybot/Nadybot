<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Builder\{SectionBuilder, WindowBuilder};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	ParamClass\PItem,
	Types\AccessLevel,
};
use Nadybot\Core\Markup\Widgets\Warning;
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, ItemsController};
use Nadybot\Modules\RECIPE_MODULE\Filigree\{Filigree, FiligreeMetal};
use Nadybot\Modules\RECIPE_MODULE\Format\ItemFamily;

/**
 * Filigree Rings set with a Perfectly Cut gem: cutting the gem, drawing the
 * wire, making the ring and setting the gem, for all three metals
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'filigree',
		accessLevel: AccessLevel::Guest,
		description: 'How to make a Filigree Ring set with a Perfectly Cut gem',
	)
]
class FiligreeController extends ModuleInstance {
	private const string SET_WITH = ' Filigree Ring set with a Perfectly Cut ';

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	/** List the gems a Filigree Ring can be set with */
	#[NCA\HandlesCommand('filigree')]
	public function filigreeListCommand(CmdContext $context): void {
		$gems = $this->gems();
		$buffs = $this->gemBuffs();
		$window = B::window('Filigree Rings');
		$window->add(B::p('Choose the gem; add a QL to get the skills for a ring of that QL.'));
		foreach (['Shadowlands' => true, 'Rubi-Ka' => false] as $title => $shadowlands) {
			$list = B::ul();
			foreach ($gems as $gem) {
				if (Filigree::isShadowlands($gem) === $shadowlands) {
					$list->addItem(B::text(
						B::cmd("filigree {$gem}", $gem),
						isset($buffs[$gem]) ? ' (' . implode('/', $buffs[$gem]) . ')' : null,
					));
				}
			}
			$window->add(B::section($title)->add($list));
		}
		$context->reply($window->asDocument());
	}

	/**
	 * Show how to make a Filigree Ring set with a gem, optionally for a QL of
	 * the ring; the gem can also be a dragged ring or gem
	 */
	#[NCA\HandlesCommand('filigree')]
	#[NCA\Help\Example('filigree almandine')]
	#[NCA\Help\Example('filigree black opal 250')]
	public function filigreeCommand(
		CmdContext $context,
		#[NCA\Parameter\NonGreedy] string $gem,
		?int $ql,
	): void {
		if (PItem::matches($gem)) {
			$item = new PItem($gem);
			[$gem, $isRing] = Filigree::gemOf($item->name);
			$ql ??= $isRing ? $item->ql : null;
		}
		if (isset($ql) && ($ql < 1 || $ql > Filigree::MAX_QL)) {
			$context->reply(B::format(
				'Filigree Rings can be made in QL <strong>1</strong>-<strong>{max}</strong>, not in QL <strong>{ql}</strong>.',
				max: Filigree::MAX_QL,
				ql: $ql,
			));
			return;
		}
		$matches = $this->findGems($gem);
		if (count($matches) === 0) {
			$context->reply(B::format('There is no Filigree Ring with a gem matching <kbd>{gem}</kbd>.', gem: $gem));
			return;
		}
		if (count($matches) > 1) {
			$list = B::ul();
			foreach ($matches as $match) {
				$list->addItem(B::cmd(isset($ql) ? "filigree {$match} {$ql}" : "filigree {$match}", $match));
			}
			$context->reply(B::window('Filigree Rings - choose the gem')->add($list)->asDocument());
			return;
		}
		$context->reply($this->recipe($matches[0], $ql)->asDocument());
	}

	/**
	 * What the gems buff, as the short names of the skills of the Platinum
	 * Filigree Ring set with them, e.g. "STR/AGI"; gems that buff nothing are left out
	 *
	 * @return array<string,non-empty-list<string>>
	 */
	private function gemBuffs(): array {
		$rings = $this->db->table(AODBEntry::getTable())
			->where('name', 'like', FiligreeMetal::Platinum->value . self::SET_WITH . '%')
			->asObjArr(AODBEntry::class);
		$buffs = [];
		foreach ($this->itemsController->addBuffs(...$rings) as $ring) {
			$skills = [];
			foreach ($ring->buffs as $buff) {
				$skills[$buff->skill->value] = $buff->skill->abbreviation();
			}
			// The database returns the buffs in no defined order
			ksort($skills);
			$names = array_values(array_unique($skills));
			if ($names !== []) {
				$buffs[Filigree::gemOf($ring->name)[0]] = $names;
			}
		}
		return $buffs;
	}

	/** @return list<string> The gems there is a Filigree Ring with, by name */
	private function gems(): array {
		$gems = [];
		foreach (FiligreeMetal::cases() as $metal) {
			$rows = $this->db->table(AODBEntry::getTable())
				->where('name', 'like', $metal->value . self::SET_WITH . '%')
				->pluckStrings('name');
			foreach ($rows as $name) {
				$gems[Filigree::gemOf($name)[0]] = true;
			}
		}
		$gems = array_keys($gems);
		natcasesort($gems);
		return array_values($gems);
	}

	/**
	 * The gems whose name is $search, or else contains all its words
	 *
	 * @return list<string>
	 */
	private function findGems(string $search): array {
		$gems = $this->gems();
		foreach ($gems as $gem) {
			if (strcasecmp($gem, trim($search)) === 0) {
				return [$gem];
			}
		}
		$words = array_filter(explode(' ', strtolower($search)), static fn (string $word): bool => $word !== '');
		return array_values(array_filter(
			$gems,
			static function (string $gem) use ($words): bool {
				foreach ($words as $word) {
					if (!str_contains(strtolower($gem), $word)) {
						return false;
					}
				}
				return true;
			},
		));
	}

	private function recipe(string $gem, ?int $ql): WindowBuilder {
		$cut = $this->rows("Perfectly Cut {$gem}");
		$metals = array_values(array_filter(
			FiligreeMetal::cases(),
			fn (FiligreeMetal $metal): bool => count($this->rows($metal->value . self::SET_WITH . $gem)) > 0,
		));
		$title = "Filigree Ring set with a Perfectly Cut {$gem}" . (isset($ql) ? " (QL {$ql})" : '');
		$window = B::window($title)->add(B::p(
			'The ring has the QL of the liquid metal. The Perfectly Cut gem has to be at least ',
			B::strong('80%'),
			' of the QL of the ring, ',
			B::strong('85%'),
			' for Platinum.',
		));
		$window->add($this->cutSection($gem, $cut, $metals, $ql));
		foreach ($metals as $metal) {
			$window->add(B::pagebreak(), $this->metalSection($metal, $gem, $cut, $ql));
		}
		return $window;
	}

	/**
	 * Cutting the gem, once for each QL of the gem the metals need
	 *
	 * @param list<AODBEntry>     $cut
	 * @param list<FiligreeMetal> $metals
	 */
	private function cutSection(string $gem, array $cut, array $metals, ?int $ql): SectionBuilder {
		$section = B::section('Cut the gem');
		$cutter = $this->item(Filigree::GEM_CUTTER);
		$stone = $this->rows($gem);
		if (!isset($ql)) {
			return $section->add(...$this->combine(
				[B::text($cutter, B::strong(' + '), $this->link($stone, null, $gem), B::strong(' = '), $this->link($cut, null, "Perfectly Cut {$gem}"))],
				[
					'Mechanical Engineering' => Filigree::CUT_ME . ' × QL of the gem',
					'Agility' => Filigree::CUT_AGI . ' × QL of the gem',
				],
			));
		}
		$byQl = [];
		foreach ($metals as $metal) {
			$byQl[Filigree::gemQl($metal, $ql)][] = $metal->value;
		}
		foreach ($byQl as $gemQl => $forMetals) {
			$lines = [B::text(
				$cutter,
				B::strong(' + '),
				$this->link($stone, $gemQl, $gem),
				" (QL {$gemQl}+)",
				B::strong(' = '),
				$this->link($cut, $gemQl, "Perfectly Cut {$gem}"),
				" (QL {$gemQl}+)",
				count($byQl) > 1 ? ' for ' . implode(' and ', $forMetals) : null,
			)];
			if (count($cut) && $gemQl > max(array_map(static fn (AODBEntry $row): int => $row->highql, $cut))) {
				$lines[] = Warning::of("Perfectly Cut {$gem} does not exist in QL {$gemQl}.");
			}
			$section->add(...$this->combine(
				$lines,
				[
					'Mechanical Engineering' => (string)Filigree::atLeast(Filigree::CUT_ME, $gemQl),
					'Agility' => (string)Filigree::atLeast(Filigree::CUT_AGI, $gemQl),
				],
			));
		}
		return $section;
	}

	/** @param list<AODBEntry> $cut */
	private function metalSection(FiligreeMetal $metal, string $gem, array $cut, ?int $ql): SectionBuilder {
		$liquid = $this->item($metal->liquid()[0], $ql);
		$wire = $this->item($metal->wire()[0], $ql);
		$ring = $this->item($metal->ring()[0], $ql);
		$result = $this->link($this->rows($metal->value . self::SET_WITH . $gem), $ql ?? Filigree::MAX_QL, $metal->value . self::SET_WITH . $gem);
		$qlOf = static fn (?int $at): ?string => isset($at) ? " (QL {$at})" : null;

		/** @return array<string,string> */
		$skills = static function (float $me, ?float $agi, string $of) use ($ql): array {
			$value = static fn (float $factor): string => isset($ql) ? (string)Filigree::atLeast($factor, $ql) : "{$factor} × QL of the {$of}";
			return ['Mechanical Engineering' => $value($me)] + (isset($agi) ? ['Agility' => $value($agi)] : []);
		};
		$machineQl = isset($ql) ? Filigree::atLeast(Filigree::MACHINE_SHARE, $ql) : null;
		$gemQl = isset($ql) ? Filigree::gemQl($metal, $ql) : null;
		$steps = B::ol();
		$steps->add(B::li()->add(...$this->combine(
			[B::text(
				$this->item(Filigree::WIRE_MACHINE[0], $machineQl ?? 1),
				isset($machineQl) ? " (QL {$machineQl}+)" : ' (QL at least 30% of the liquid metal)',
				B::strong(' + '),
				$liquid,
				$qlOf($ql),
				B::strong(' = '),
				$wire,
				$qlOf($ql),
			)],
			$skills($metal->wireMe(), null, 'liquid metal'),
		)));
		$steps->add(B::li()->add(...$this->combine(
			[B::text(
				$this->item(Filigree::RING_TEMPLATE),
				B::strong(' + '),
				$wire,
				$qlOf($ql),
				B::strong(' = '),
				$ring,
				$qlOf($ql),
			)],
			$skills($metal->ringMe(), $metal->ringAgi(), 'wire'),
		)));
		$steps->add(B::li()->add(...$this->combine(
			[B::text(
				$ring,
				$qlOf($ql),
				B::strong(' + '),
				$this->link($cut, $gemQl, "Perfectly Cut {$gem}"),
				isset($gemQl) ? " (QL {$gemQl}+)" : ' (QL at least ' . (int)round($metal->gemShare() * 100) . '% of the ring)',
				B::strong(' = '),
				$result,
				$qlOf($ql),
			)],
			$skills($metal->setMe(), $metal->setAgi(), 'ring'),
		)));
		return B::section($metal->value)->add($steps);
	}

	/** @return list<AODBEntry> The items called $name, lowest QL first */
	private function rows(string $name): array {
		return $this->db->table(AODBEntry::getTable())
			->where('name', $name)
			->orderBy('lowql')
			->asObjArr(AODBEntry::class);
	}

	/**
	 * A link to the item of $rows that has $ql, or its highest QL
	 *
	 * @param list<AODBEntry> $rows
	 */
	private function link(array $rows, ?int $ql, string $name): InlineContent {
		if (!count($rows)) {
			return B::text($name);
		}
		$row = isset($ql) ? ItemFamily::at($rows, $ql) : $rows[count($rows) - 1];
		$ql = isset($ql) ? max($row->lowql, min($row->highql, $ql)) : $row->highql;
		return $row->itemLink($ql);
	}

	/** A link to the item $lowId, in $ql or its highest QL */
	private function item(int $lowId, ?int $ql=null): InlineContent {
		$row = $this->itemsController->findById($lowId);
		if ($row === null) {
			return B::text("Item {$lowId}");
		}
		$ql = isset($ql) ? max($row->lowql, min($row->highql, $ql)) : $row->highql;
		return $row->itemLink($ql);
	}

	/**
	 * A combine: its lines, then its skills, on the same line if there is one,
	 * else listed below each other
	 *
	 * @param non-empty-list<InlineContent> $lines
	 * @param array<string,string>          $skills value by skill name
	 *
	 * @return list<Content>
	 */
	private function combine(array $lines, array $skills): array {
		$values = [];
		foreach ($skills as $name => $value) {
			$values[] = B::text("{$name} ", B::strong($value));
		}
		if (count($values) === 1) {
			return [B::p(B::join([...$lines, B::text('Skills: ', $values[0])], B::br()))];
		}
		$list = B::ul();
		foreach ($values as $value) {
			$list->addItem($value);
		}
		return [B::p(B::join([...$lines, B::text('Skills:')], B::br())), B::indent($list)];
	}
}
