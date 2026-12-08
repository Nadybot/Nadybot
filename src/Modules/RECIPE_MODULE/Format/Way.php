<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/** One way to do a step: combine source with target */
final class Way {
	/**
	 * @param ?list<SkillRequirement> $skills null if the skills are unknown, an empty list if none are needed
	 * @param ?string                 $notes  AoXML
	 */
	public function __construct(
		public readonly ItemUse $source,
		public readonly ItemUse $target,
		public readonly ?array $skills=null,
		public readonly ?string $notes=null,
	) {
	}

	public function use(Side $side): ItemUse {
		return match ($side) {
			Side::Source => $this->source,
			Side::Target => $this->target,
		};
	}
}
