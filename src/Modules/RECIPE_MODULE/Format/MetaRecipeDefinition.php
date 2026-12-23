<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

/**
 * A recipe that only groups other recipes: its parts name it in their partOf
 *
 * It has no steps of its own; it can be a part of another meta recipe. Its items
 * are what the group is about, for search, e.g. when another command shows the
 * process and the meta recipe points to it.
 */
final class MetaRecipeDefinition {
	/**
	 * @param array<string,ItemRef|WorldObjectRef|NpcRef> $items  by alias
	 * @param ?string                                     $author null if unknown
	 * @param ?string                                     $notes  AoXML
	 * @param ?int                                        $partOf The ID of the meta recipe this one belongs to
	 */
	public function __construct(
		public readonly string $name,
		public readonly array $items=[],
		public readonly ?string $author=null,
		public readonly ?string $notes=null,
		public readonly ?int $partOf=null,
	) {
	}
}
