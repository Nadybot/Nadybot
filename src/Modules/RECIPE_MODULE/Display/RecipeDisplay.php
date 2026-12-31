<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Display;

use Closure;

/**
 * How one player wants recipes to be shown: the values of the recipe-*
 * preferences, see docs/RecipeDisplay.md, "Preferences"
 *
 * The defaults give the display without any preference.
 */
final readonly class RecipeDisplay {
	public const string LAYOUT = 'recipe-layout';
	public const string STEPS = 'recipe-steps';
	public const string INGREDIENTS = 'recipe-ingredients';
	public const string LIMITS = 'recipe-limits';
	public const string SKILLS = 'recipe-skills';
	public const string CONSUMED_STYLE = 'recipe-consumed-style';
	public const string NOT_CONSUMED_STYLE = 'recipe-not-consumed-style';
	public const string SEARCH_RESULTS = 'recipe-search-results';

	/** The names of the preferences, in the order of the spec */
	public const array PREFERENCES = [
		self::LAYOUT,
		self::STEPS,
		self::INGREDIENTS,
		self::LIMITS,
		self::SKILLS,
		self::CONSUMED_STYLE,
		self::NOT_CONSUMED_STYLE,
		self::SEARCH_RESULTS,
	];

	/** The values of recipe-limits and recipe-search-results */
	public const string SHOW = 'show';
	public const string HIDE = 'hide';

	public function __construct(
		public StepLayout $layout=StepLayout::Horizontal,
		public ItemDisplay $steps=ItemDisplay::IconAbove,
		public ItemDisplay $ingredients=ItemDisplay::TextOnly,
		public bool $limits=true,
		public SkillsDisplay $skills=SkillsDisplay::Detailed,
		public MarkStyle $consumedStyle=MarkStyle::None,
		public MarkStyle $notConsumedStyle=MarkStyle::SuffixText,
		public bool $searchResults=false,
	) {
	}

	/**
	 * The display from the values of the preferences; a missing or invalid value
	 * keeps the default
	 *
	 * @param Closure(string):?string $value The value of a preference by its name
	 */
	public static function from(Closure $value): self {
		$default = new self();
		return new self(
			layout: StepLayout::tryFrom($value(self::LAYOUT) ?? '') ?? $default->layout,
			steps: ItemDisplay::tryFrom($value(self::STEPS) ?? '') ?? $default->steps,
			ingredients: ItemDisplay::tryFrom($value(self::INGREDIENTS) ?? '') ?? $default->ingredients,
			limits: ($value(self::LIMITS) ?? self::SHOW) !== self::HIDE,
			skills: SkillsDisplay::tryFrom($value(self::SKILLS) ?? '') ?? $default->skills,
			consumedStyle: MarkStyle::tryFrom($value(self::CONSUMED_STYLE) ?? '') ?? $default->consumedStyle,
			notConsumedStyle: MarkStyle::tryFrom($value(self::NOT_CONSUMED_STYLE) ?? '') ?? $default->notConsumedStyle,
			searchResults: ($value(self::SEARCH_RESULTS) ?? self::HIDE) === self::SHOW,
		);
	}

	/** The style of the mark of an ingredient that is used up or not */
	public function style(bool $consumed): MarkStyle {
		return $consumed ? $this->consumedStyle : $this->notConsumedStyle;
	}
}
