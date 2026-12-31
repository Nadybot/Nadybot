<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	Attributes\Parameter\WordStr,
	CmdContext,
	ModuleInstance,
	Modules\PREFERENCES\Preferences,
	Types\AccessLevel,
};
use Nadybot\Modules\RECIPE_MODULE\Display\{ItemDisplay, MarkStyle, RecipeDisplay, SkillsDisplay, StepLayout};

/**
 * How each player wants recipes to be shown: the recipe-* preferences, whose
 * settings are the bot's defaults, and !recipecfg to set them
 * (docs/RecipeDisplay.md, "Preferences" and section 7)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'recipecfg',
		accessLevel: AccessLevel::Guest,
		description: 'Tailor the display of recipes to your needs',
	)
]
class RecipeConfigController extends ModuleInstance {
	/** How the ways of a step are laid out: on one line, or one line per item */
	#[
		NCA\Setting\Options(options: ['horizontal', 'vertical']),
		NCA\Preference(name: RecipeDisplay::LAYOUT, perCharacter: false),
	]
	public string $recipeLayout = 'horizontal';

	/** How items are shown in the steps of a recipe */
	#[
		NCA\Setting\Options(options: ['text-only', 'icon-left', 'icon-above', 'icon-only']),
		NCA\Preference(name: RecipeDisplay::STEPS, perCharacter: false),
	]
	public string $recipeSteps = 'icon-above';

	/** How items are shown in the ingredients of a recipe */
	#[
		NCA\Setting\Options(options: ['text-only', 'icon-left', 'icon-above', 'icon-only']),
		NCA\Preference(name: RecipeDisplay::INGREDIENTS, perCharacter: false),
	]
	public string $recipeIngredients = 'text-only';

	/** Whether the rules of relative QL limits are shown */
	#[
		NCA\Setting\Options(options: ['show', 'hide']),
		NCA\Preference(name: RecipeDisplay::LIMITS, perCharacter: false),
	]
	public string $recipeLimits = 'show';

	/** How the skills of a way are shown: in detail, or abbreviated on one line */
	#[
		NCA\Setting\Options(options: ['detailed', 'one-line']),
		NCA\Preference(name: RecipeDisplay::SKILLS, perCharacter: false),
	]
	public string $recipeSkills = 'detailed';

	/** How an ingredient that is used up is marked, if at all */
	#[
		NCA\Setting\Options(options: ['none', 'suffix-text', 'parentheses', 'prefix-symbol', 'suffix-symbol']),
		NCA\Preference(name: RecipeDisplay::CONSUMED_STYLE, perCharacter: false),
	]
	public string $recipeConsumedStyle = 'none';

	/** How an ingredient that is not used up is marked, if at all */
	#[
		NCA\Setting\Options(options: ['none', 'suffix-text', 'parentheses', 'prefix-symbol', 'suffix-symbol']),
		NCA\Preference(name: RecipeDisplay::NOT_CONSUMED_STYLE, perCharacter: false),
	]
	public string $recipeNotConsumedStyle = 'suffix-text';

	/** Whether the hits of a recipe search link the result of each recipe */
	#[
		NCA\Setting\Options(options: ['hide', 'show']),
		NCA\Preference(name: RecipeDisplay::SEARCH_RESULTS, perCharacter: false),
	]
	public string $recipeSearchResults = 'hide';

	#[NCA\Inject]
	private Preferences $preferences;

	/** How the player of a character wants recipes to be shown (P1) */
	public function display(string $character): RecipeDisplay {
		return RecipeDisplay::from(fn (string $name): ?string => $this->preferences->get($character, $name));
	}

	/** Show how recipes are shown to you, and change it */
	#[NCA\HandlesCommand('recipecfg')]
	public function recipeCfgCommand(CmdContext $context): void {
		$window = B::window('Recipe display');
		foreach (RecipeDisplay::PREFERENCES as $name) {
			$current = $this->preferences->get($context->char->name, $name);
			$choice = B::choice("recipecfg {$name}", inline: true);
			foreach (self::values($name) as $value) {
				$choice->addOption($value, $value, selected: $value === $current);
			}
			$window->add(B::section($name)->add($choice));
		}
		$window->add(B::p('[', B::cmd('recipecfg reset', 'Reset to bot default'), ']'));
		$context->reply($window->asDocument());
	}

	/** Use the bot's defaults again for how recipes are shown to you */
	#[NCA\HandlesCommand('recipecfg')]
	public function recipeCfgResetCommand(CmdContext $context, #[Str('reset')] string $action): void {
		foreach (RecipeDisplay::PREFERENCES as $name) {
			$this->preferences->delete($context->char->name, $name);
		}
		$context->reply(B::formatSuccess("Your recipe display uses the bot's defaults again."));
	}

	/** Change how recipes are shown to you */
	#[NCA\HandlesCommand('recipecfg')]
	#[NCA\Help\Example('recipecfg recipe-layout vertical')]
	public function recipeCfgSetCommand(CmdContext $context, #[WordStr] string $preference, #[WordStr] string $value): void {
		$preference = strtolower($preference);
		$value = strtolower($value);
		if (!in_array($preference, RecipeDisplay::PREFERENCES, true)) {
			$context->reply(B::formatError(
				'There is no recipe display preference <kbd>{preference}</kbd>.',
				preference: $preference,
			));
			return;
		}
		$values = self::values($preference);
		if (!in_array($value, $values, true)) {
			$context->reply(B::formatError(
				'Valid values for <strong>{preference}</strong> are {values}.',
				preference: $preference,
				values: B::join(array_map(B::strong(...), $values), ', ', ' and '),
			));
			return;
		}
		$this->preferences->save($context->char->name, $preference, $value);
		$context->reply(B::formatSuccess(
			'Your recipe display now uses <strong>{value}</strong> for <strong>{preference}</strong>.',
			value: $value,
			preference: $preference,
		));
	}

	/**
	 * The values of a preference, in the order of the spec
	 *
	 * @return list<string>
	 */
	private static function values(string $preference): array {
		$cases = match ($preference) {
			RecipeDisplay::LIMITS => [RecipeDisplay::SHOW, RecipeDisplay::HIDE],
			RecipeDisplay::SEARCH_RESULTS => [RecipeDisplay::HIDE, RecipeDisplay::SHOW],
			RecipeDisplay::LAYOUT => StepLayout::cases(),
			RecipeDisplay::STEPS, RecipeDisplay::INGREDIENTS => ItemDisplay::cases(),
			RecipeDisplay::SKILLS => SkillsDisplay::cases(),
			default => MarkStyle::cases(),
		};
		return array_map(static fn (string|StepLayout|ItemDisplay|SkillsDisplay|MarkStyle $case): string => is_string($case) ? $case : $case->value, $cases);
	}
}
