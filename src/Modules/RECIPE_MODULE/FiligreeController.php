<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Builder\WindowBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Markup,
	ModuleInstance,
	ParamClass\PItem,
	Types\AccessLevel,
};
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, ItemsController};
use Nadybot\Modules\RECIPE_MODULE\Filigree\{Filigree, FiligreeMetal, FiligreeRecipe};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, QlResolver, RecipeDefinition, ResolvedQls};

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

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private RecipeConfigController $recipeConfigController;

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

	/** Show how to make the Filigree Ring of a dragged ring or gem, optionally for a QL of the ring */
	#[NCA\HandlesCommand('filigree')]
	public function filigreeItemCommand(CmdContext $context, PItem $item, ?int $ql): void {
		[$gem, $isRing] = Filigree::gemOf($item->name);
		$this->showFiligree($context, $gem, $ql ?? ($isRing ? $item->ql : null));
	}

	/** Show how to make a Filigree Ring set with a gem, optionally for a QL of the ring */
	#[NCA\HandlesCommand('filigree')]
	#[NCA\Help\Example('filigree almandine')]
	#[NCA\Help\Example('filigree black opal 250')]
	public function filigreeCommand(
		CmdContext $context,
		#[NCA\Parameter\NonGreedy] string $gem,
		?int $ql,
	): void {
		$this->showFiligree($context, $gem, $ql);
	}

	/** Show how to make the ring of a gem, or let the user choose the gem */
	private function showFiligree(CmdContext $context, string $gem, ?int $ql): void {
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
		$context->reply($this->recipe($matches[0], $ql, $context->char->name)->asDocument());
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

	/** G3: the window of a gem, with a given QL or without one */
	private function recipe(string $gem, ?int $ql, string $character): WindowBuilder {
		$stone = $this->ref($this->rows($gem));
		$cut = $this->ref($this->rows("Perfectly Cut {$gem}"));

		/** @var array<string,RecipeDefinition> the recipe of each metal there is a ring with the gem for, by metal */
		$recipes = [];

		/** @var array<string,?ResolvedQls> the QLs of each recipe for the given QL, by metal */
		$qls = [];
		foreach (FiligreeMetal::cases() as $metal) {
			$result = $this->ref($this->rows($metal->value . self::SET_WITH . $gem));
			if (!isset($stone, $cut, $result)) {
				continue;
			}
			$recipes[$metal->value] = FiligreeRecipe::of($metal, $gem, $stone, $cut, $result);
			$qls[$metal->value] = isset($ql) ? QlResolver::resolve($recipes[$metal->value], $ql) : null;
		}

		/** @var array<int,list<string>> the metals needing each QL of the Perfectly Cut gem, by QL (G3.9) */
		$byGemQl = [];
		foreach ($qls as $metal => $resolved) {
			$byGemQl[$resolved?->of(FiligreeRecipe::CUT_GEM) ?? 0][] = $metal;
		}
		ksort($byGemQl);

		$renderer = new RecipeRenderer(
			lookup: new CachingRecipeLookup(new DbRecipeLookup($this->db, $this->itemsController)),
			parseNotes: $this->markup->parse(...),
			parseInline: $this->markup->inlineAoXml(...),
			display: $this->recipeConfigController->display($character),
		);

		/** @var array<string,list<list<Content>>> the blocks of the steps of each recipe, by metal */
		$steps = [];
		foreach ($recipes as $metal => $recipe) {
			$after = [];
			if (count($byGemQl) > 1) {
				$gemQl = $qls[$metal]?->of(FiligreeRecipe::CUT_GEM) ?? 0;
				$after[FiligreeRecipe::CUT] = ' for ' . implode(' and ', $byGemQl[$gemQl]);
			}
			$steps[$metal] = $renderer->renderSteps($recipe, $qls[$metal], $after);
		}

		$title = "Recipe for Filigree Ring set with a Perfectly Cut {$gem}" . (isset($ql) ? " (QL {$ql})" : '');
		$window = B::window($title);
		if (!isset($ql)) {
			$window->add(B::p(
				'Use ',
				B::syntax("filigree {$gem} <ql>"),
				' to get the requirements for one QL of the ring ([',
				B::cmd("filigree {$gem} " . Filigree::MAX_QL, 'show'),
				'] for QL ' . Filigree::MAX_QL . ').',
			));
		}
		$window->add(B::p(
			'The ring has the QL of the liquid metal. The Perfectly Cut gem has to be at least ',
			B::strong('80%'),
			' of the QL of the ring, ',
			B::strong('85%'),
			' for Platinum.',
		));
		if (!count($steps)) {
			return $window->add(RecipeRenderer::footer());
		}
		$cutSection = B::section('Cut the gem');
		foreach ($byGemQl as $metals) {
			$cutSection->add(...$steps[$metals[0]][FiligreeRecipe::CUT]);
		}
		$window->add(B::pagebreak(), $cutSection);
		foreach ($steps as $metal => $blocks) {
			$list = B::ol();
			foreach ([FiligreeRecipe::WIRE, FiligreeRecipe::RING, FiligreeRecipe::SET] as $i) {
				$list->add(B::li()->add(...$blocks[$i]));
			}
			$window->add(B::pagebreak(), B::section($metal)->add($list));
		}
		return $window->add(RecipeRenderer::footer());
	}

	/**
	 * An item with the QL range of the id-pairs of $rows, linked by the first one
	 *
	 * @param list<AODBEntry> $rows
	 */
	private function ref(array $rows): ?ItemRef {
		if (!count($rows)) {
			return null;
		}
		return new ItemRef(
			lowId: $rows[0]->lowid,
			highId: $rows[0]->highid,
			minQl: min(array_map(static fn (AODBEntry $row): int => $row->lowql, $rows)),
			maxQl: max(array_map(static fn (AODBEntry $row): int => $row->highql, $rows)),
		);
	}

	/** @return list<AODBEntry> The items called $name, lowest QL first */
	private function rows(string $name): array {
		return $this->db->table(AODBEntry::getTable())
			->where('name', $name)
			->orderBy('lowql')
			->asObjArr(AODBEntry::class);
	}
}
