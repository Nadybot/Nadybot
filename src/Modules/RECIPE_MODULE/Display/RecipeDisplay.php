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
	public const string CONSUMED_MARK = 'recipe-consumed-mark';
	public const string CONSUMED_STYLE = 'recipe-consumed-style';
	public const string NOT_CONSUMED_STYLE = 'recipe-not-consumed-style';

	/** The names of the preferences, in the order of the spec */
	public const array PREFERENCES = [
		self::LAYOUT,
		self::STEPS,
		self::INGREDIENTS,
		self::LIMITS,
		self::SKILLS,
		self::CONSUMED_MARK,
		self::CONSUMED_STYLE,
		self::NOT_CONSUMED_STYLE,
	];

	/** The values of recipe-limits */
	public const string SHOW = 'show';
	public const string HIDE = 'hide';

	public function __construct(
		public StepLayout $layout=StepLayout::Horizontal,
		public ItemDisplay $steps=ItemDisplay::TextOnly,
		public ItemDisplay $ingredients=ItemDisplay::TextOnly,
		public bool $limits=true,
		public SkillsDisplay $skills=SkillsDisplay::Detailed,
		public ConsumedMark $consumedMark=ConsumedMark::NotConsumed,
		public MarkStyle $consumedStyle=MarkStyle::SuffixText,
		public MarkStyle $notConsumedStyle=MarkStyle::SuffixText,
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
			consumedMark: ConsumedMark::tryFrom($value(self::CONSUMED_MARK) ?? '') ?? $default->consumedMark,
			consumedStyle: MarkStyle::tryFrom($value(self::CONSUMED_STYLE) ?? '') ?? $default->consumedStyle,
			notConsumedStyle: MarkStyle::tryFrom($value(self::NOT_CONSUMED_STYLE) ?? '') ?? $default->notConsumedStyle,
		);
	}

	/** The style of the mark of an ingredient that is used up or not */
	public function style(bool $consumed): MarkStyle {
		return $consumed ? $this->consumedStyle : $this->notConsumedStyle;
	}

	/** Whether both kinds are marked in the same style, so nobody could tell them apart (C9) */
	public function marksAmbiguously(): bool {
		return $this->consumedMark === ConsumedMark::Both && $this->consumedStyle === $this->notConsumedStyle;
	}
}
