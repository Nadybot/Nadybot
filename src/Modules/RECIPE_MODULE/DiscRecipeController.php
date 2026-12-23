<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\{Build as B, Content};
use AO\Markup\Builder\WindowBuilder;
use InvalidArgumentException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Markup,
	ModuleInstance,
	ParamClass\PItem,
	Types\AccessLevel,
};
use Nadybot\Modules\DISC_MODULE\{Disc, DiscController};
use Nadybot\Modules\ITEMS_MODULE\{AODBEntry, ItemsController};
use Nadybot\Modules\RECIPE_MODULE\Disc\DiscRecipe;
use Nadybot\Modules\RECIPE_MODULE\Format\{ItemRef, RecipeDefinition};

/** How to build the Nano Crystal of an Instruction Disc */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'discrecipe',
		accessLevel: AccessLevel::Guest,
		description: 'How to build the nano of an Instruction Disc',
	)
]
class DiscRecipeController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private DiscController $discController;

	#[NCA\Inject]
	private RecipeController $recipeController;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private RecipeConfigController $recipeConfigController;

	/** Show how to build the nano of a dragged Instruction Disc */
	#[NCA\HandlesCommand('discrecipe')]
	#[NCA\Help\Example("discrecipe <a href=itemref://147348/147348/179>Instruction Disc (A Maker's Touch)</a>")]
	public function discRecipeByItemCommand(CmdContext $context, PItem $item): void {
		$disc = $this->discController->getDiscById($item->lowID);
		if (!isset($disc)) {
			$context->reply(B::formatError(
				'Either {disc} is not an instruction disc, or it cannot be turned into a nano anymore.',
				disc: $item->itemLink(),
			));
			return;
		}
		$this->show($context, $disc);
	}

	/** Show how to build the nano of an Instruction Disc, searched by its name */
	#[NCA\HandlesCommand('discrecipe')]
	#[NCA\Help\Example('discrecipe makers touch')]
	public function discRecipeByNameCommand(CmdContext $context, string $search): void {
		$discs = $this->discController->getDiscsByName($search);
		if (!count($discs)) {
			$context->reply(B::formatError(
				'Either <kbd>{search}</kbd> was mistyped or it cannot be turned into a nano anymore.',
				search: $search,
			));
			return;
		}
		if (count($discs) > 1) {
			$context->reply($this->discController->getDiscChoiceDialogue($discs, 'discrecipe'));
			return;
		}
		$this->show($context, $discs[0]);
	}

	/** The window with the recipe of a disc as $character wants it, null if there is none or it cannot be built */
	public function window(Disc $disc, string $character): ?WindowBuilder {
		$recipe = $this->recipe($disc);
		return ($recipe instanceof RecipeDefinition) ? $this->renderer($character)->renderWindow(DiscRecipe::TEMPLATE, $recipe, header: false) : null;
	}

	private function show(CmdContext $context, Disc $disc): void {
		$recipe = $this->recipe($disc);
		if (!($recipe instanceof RecipeDefinition)) {
			$context->reply($recipe);
			return;
		}
		$context->reply($this->renderer($context->char->name)->render(DiscRecipe::TEMPLATE, $recipe, header: false));
	}

	/** The recipe of a disc, or why there is none */
	private function recipe(Disc $disc): RecipeDefinition|Content {
		$alternative = !isset($disc->compiled_id, $disc->programmed_id);
		$id = $alternative ? DiscRecipe::ALTERNATIVE_TEMPLATE : DiscRecipe::TEMPLATE;
		$template = $this->recipeController->definition($id);
		if (!($template instanceof RecipeDefinition)) {
			return B::formatError('The template recipe <strong>{id}</strong> cannot be read.', id: $id);
		}
		$items = [
			'disc' => new ItemRef($disc->disc_id, $disc->disc_id, ql: $disc->disc_ql),
			'nano-crystal' => new ItemRef($disc->crystal_id, $disc->crystal_id, ql: $disc->crystal_ql),
		];
		if (!isset($disc->compiled_id, $disc->programmed_id)) {
			$prepared = $this->family('Prepared Program Crystal');
			if (!isset($prepared)) {
				return B::formatError('There is no <strong>Prepared Program Crystal</strong> in the item database.');
			}
			$items['prepared-crystal'] = $prepared;
		} else {
			$library = isset($disc->school) ? $this->family("Symbol Library - {$disc->school}") : null;
			$pattern = isset($disc->school) ? $this->family("Crystal Reflection Pattern - {$disc->school}") : null;
			$prepared = isset($disc->school) ? $this->family("Prepared Program Crystal - {$disc->school}") : null;
			if (!isset($library, $pattern, $prepared)) {
				return B::formatError('There are no items for the nano school <strong>{school}</strong>.', school: $disc->school ?? 'none');
			}
			$items += [
				'library' => $library,
				'algorithm' => $this->single($disc->compiled_id, $disc->disc_ql),
				'programmed-emitter' => $this->single($disc->programmed_id, $disc->disc_ql),
				'pattern' => $pattern,
				'prepared-crystal' => $prepared,
			];
		}
		try {
			return DiscRecipe::of(
				template: $template,
				name: $disc->crystal_name,
				items: $items,
				notes: isset($disc->comment) && $disc->comment !== '' ? htmlspecialchars($disc->comment) : null,
				aliases: $alternative ? DiscRecipe::ALTERNATIVE_ALIASES : DiscRecipe::ALIASES,
			);
		} catch (InvalidArgumentException $e) {
			return B::formatError('The template recipe does not fit: {error}', error: $e->getMessage());
		}
	}

	/** The renderer for recipes as $character wants them */
	private function renderer(string $character): RecipeRenderer {
		return new RecipeRenderer(
			lookup: new CachingRecipeLookup(new DbRecipeLookup($this->db, $this->itemsController)),
			parseNotes: $this->markup->parse(...),
			parseInline: $this->markup->inlineAoXml(...),
			display: $this->recipeConfigController->display($character),
		);
	}

	/** An item that exists in one QL only, in its QL, or in $ql if it is not in the item database */
	private function single(int $id, int $ql): ItemRef {
		$entry = $this->itemsController->findById($id);
		return new ItemRef($id, $id, ql: $entry->lowql ?? $ql);
	}

	/** The items called $name in all their QLs, linked by the lowest one */
	private function family(string $name): ?ItemRef {
		$rows = $this->db->table(AODBEntry::getTable())
			->where('name', $name)
			->orderBy('lowql')
			->asObjArr(AODBEntry::class);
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
}
