<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * One way to do a step: combine source with target, or use (right-click) one item
 *
 * A way that only uses an item has that item as $source and no $target.
 */
final class Way {
	/**
	 * @param ItemUse                 $source The item that is used
	 * @param ?ItemUse                $target The item it is used on, null if it is used on its own
	 * @param ?list<SkillRequirement> $skills null if the skills are unknown, an empty list if none are needed
	 * @param ?string                 $notes  AoXML
	 */
	public function __construct(
		public readonly ItemUse $source,
		public readonly ?ItemUse $target,
		public readonly ?array $skills=null,
		public readonly ?string $notes=null,
	) {
	}

	/** Whether the way uses one item on its own instead of combining two */
	public function isUse(): bool {
		return $this->target === null;
	}

	/** The use of a side, null for the target of a way that uses one item */
	public function use(Side $side): ?ItemUse {
		return match ($side) {
			Side::Source => $this->source,
			Side::Target => $this->target,
		};
	}
}
