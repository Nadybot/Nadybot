<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content};
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Markup,
	ModuleInstance,
	Safe,
};
use Nadybot\Core\Types\AccessLevel;
use Nadybot\Modules\ITEMS_MODULE\{
	AODBEntry,
	ItemWithBuffs,
	ItemsController,
};
use Nadybot\Modules\RECIPE_MODULE\ArulSaba\{ArulSabaRecipe, BraceletSide};
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, RecipeDefinition};

/**
 * The Bracelets of Arul Saba: their kinds, and how to build one (docs/RecipeDisplay.md, section 8)
 *
 * @author Nadyita
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/ArulSaba'),
	NCA\DefineCommand(
		command: 'arulsaba',
		accessLevel: AccessLevel::Guest,
		description: 'Get recipe for Arul Saba bracers',
		alias: 'aruls'
	)
]
class ArulSabaController extends ModuleInstance {
	/** The recipe that tells about the bracelets; the window of a bracelet is built like a recipe of it */
	public const int RECIPE = 25;

	/** The grades of the gems, in the order they are added */
	/** @var list<string> */
	public const array GEM_GRADES = ['Arbiter Gem', 'Monarch Gem', 'Emperor Gem', 'Stellar Jewel', 'Galactic Jewel'];

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private RecipeConfigController $recipeConfigController;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/arulsaba.csv');
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/arulsaba_buffs.csv');
	}

	/** Get a list of all Arul Saba bracelets */
	#[NCA\HandlesCommand('arulsaba')]
	public function arulSabaListCommand(CmdContext $context): void {
		$list = B::ul();
		foreach ($this->db->table(ArulSaba::getTable())->asObj(ArulSaba::class) as $type) {
			$list->addItem(B::text(
				'[',
				B::cmd("arulsaba {$type->name}", 'Choose QL'),
				"] {$type->lesser_prefix}/{$type->regular_prefix} {$type->name}: ",
				B::strong($type->buffs),
			));
		}
		$context->reply(
			B::window('Arul Saba - Choose type')
				->add(B::section('Choose the type of bracer')->add($list))
				->asDocument()
		);
	}

	/** See the different types of a specific Arul Saba bracelet */
	#[NCA\HandlesCommand('arulsaba')]
	#[NCA\Help\Example('arulsaba desert')]
	public function arulSabaChooseQLCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $name
	): void {
		$aruls = $this->db->table(ArulSabaBuffs::getTable())
			->where('name', ucfirst(strtolower($name)))
			->orderBy('min_level')
			->asObj(ArulSabaBuffs::class);
		if ($aruls->isEmpty()) {
			$context->reply(B::formatError('No Bracelet of Arul Saba (<kbd>{name}</kbd>) found.', name: $name));
			return;
		}
		$window = B::window("Types of a Arul Saba {$aruls[0]->name} bracelet");
		$gems = 0;
		foreach ($aruls as $arul) {
			$item = $this->itemsController->findById($arul->left_aoid);
			if (!isset($item)) {
				$context->reply(B::formatError("Cannot find item <strong>#{id}</strong> in the bot's item database.", id: $arul->left_aoid));
				return;
			}

			/** @var ItemWithBuffs */
			$item = $this->itemsController->addBuffs($item)->firstOrFail();
			$lines = [B::text('Min level: ', B::strong((string)$arul->min_level))];
			foreach ($item->buffs as $buff) {
				$lines[] = B::text("{$buff->skill->fullName()}: ", B::strong("+{$buff->amount}{$buff->skill->unit()}"));
			}
			$lines[] = B::text(
				'Recipe: [',
				B::cmd("arulsaba {$arul->name} {$gems} left", 'Left'),
				'] [',
				B::cmd("arulsaba {$arul->name} {$gems} right", 'Right'),
				']',
			);
			$window->add(B::section(Safe::pregReplace("/^.*\((.+?) - Left\)$/", '$1', $item->name))->add(B::p(B::join($lines, B::br()))));
			$gems++;
		}
		$context->reply($window->asDocument());
	}

	/** See the recipe for a specific Arul Saba bracelet */
	#[NCA\HandlesCommand('arulsaba')]
	#[NCA\Help\Example('arulsaba desert 5 left')]
	public function arulSabaRecipeCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $type,
		int $numGems,
		#[NCA\Parameter\StrChoice('left', 'right')] string $side
	): void {
		$recipe = $this->recipe($type, $numGems, BraceletSide::from(strtolower($side)));
		if (!($recipe instanceof RecipeDefinition)) {
			$context->reply($recipe);
			return;
		}
		$renderer = new RecipeRenderer(
			lookup: new CachingRecipeLookup(new DbRecipeLookup($this->db, $this->itemsController)),
			parseNotes: $this->markup->parse(...),
			parseInline: $this->markup->inlineAoXml(...),
			display: $this->recipeConfigController->display($context->char->name),
		);
		$context->reply($renderer->render(self::RECIPE, $recipe, header: false));
	}

	/** The recipe of a bracelet, or why there is none (A3) */
	private function recipe(string $type, int $gems, BraceletSide $side): RecipeDefinition|Content {
		$type = ucfirst(strtolower($type));
		$arul = $this->db->table(ArulSaba::getTable())
			->where('name', $type)
			->firstObj(ArulSaba::class);
		if (!isset($arul) || $gems < 0 || $gems > ArulSabaRecipe::MAX_GEMS) {
			return B::formatError(
				'No Bracelet of Arul Saba (<kbd>{type}</kbd> - <strong>{gems}/{gems}</strong>) found.',
				type: $type,
				gems: $gems,
			);
		}
		$count = max(1, $gems);
		$prefix = ($gems === 0) ? $arul->lesser_prefix : $arul->regular_prefix;
		$gemItems = [];
		$results = [];
		foreach (array_slice(self::GEM_GRADES, 0, $count) as $i => $grade) {
			$gem = $this->single(
				$this->db->table(AODBEntry::getTable())
					->whereIlike('name', "{$grade} %{$prefix} {$arul->name}")
					->orderBy('lowid')
					->asObjArr(AODBEntry::class)
			);
			$resultName = "Bracelet of Arul Saba ({$prefix} {$arul->name} - " . ($i + 1) . "/{$count} - {$side->label()})";
			$result = $this->single(
				$this->db->table(AODBEntry::getTable())
					->where('name', $resultName)
					->asObjArr(AODBEntry::class)
			);
			if (!isset($gem, $result)) {
				return B::formatError("Your bot's item database is missing the gems or bracelets of this bracelet.");
			}
			$gemItems[] = $gem;
			$results[] = $result;
		}
		try {
			return ArulSabaRecipe::of(
				name: "Bracelet of Arul Saba ({$prefix} {$arul->name} - {$count}/{$count} - {$side->label()})",
				gems: $gems,
				side: $side,
				gemItems: $gemItems,
				results: $results,
			);
		} catch (InvalidArgumentException $e) {
			return B::formatError('The bracelet cannot be built: {error}', error: $e->getMessage());
		}
	}

	/**
	 * The first of the found items, in its lowest QL
	 *
	 * @param list<AODBEntry> $rows
	 */
	private function single(array $rows): ?ItemRef {
		if (!count($rows)) {
			return null;
		}
		return new ItemRef($rows[0]->lowid, $rows[0]->highid, ql: $rows[0]->lowql);
	}
}
