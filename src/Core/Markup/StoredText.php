<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\{AoXmlSerializer, BbmlExporter, PlainExporter};
use AO\Markup\Import\BbmlImporter;
use AO\Markup\Parser\AoXmlParser;
use Nadybot\Core\{DB, Markup, QueryBuilder};

/**
 * Text that users typed and the bot stores as AoXML
 *
 * Raid descriptions, points log reasons, auctioned items and comments about
 * players are text, often with pasted item links. They are stored as AoXML,
 * and exported to other bots as BBML.
 */
final class StoredText {
	/**
	 * Text the game client sent, as AoXML to store
	 *
	 * The client escapes "<", ">" and "&" as entities, the only tags in it
	 * are the links of pasted items.
	 */
	public static function fromAoml(string $aoml): string {
		return self::serialize((new BbmlImporter(literal: true))->import($aoml));
	}

	/** BBML that older versions stored or other bots exported, as AoXML to store */
	public static function fromBbml(string $bbml): string {
		return self::serialize((new BbmlImporter())->import($bbml));
	}

	/** Stored AoXML as BBML, to export it to other bots */
	public static function toBbml(string $aoxml): string {
		$document = (new AoXmlParser())->parse($aoxml);
		return trim((new BbmlExporter())->export($document, self::context()));
	}

	/** Stored AoXML on one line, as text if it is more than that */
	public static function display(Markup $markup, string $aoxml): InlineContent {
		return $markup->inlineAoXml($aoxml)
			?? B::text(html_entity_decode(strip_tags($aoxml), \ENT_QUOTES | \ENT_XML1, 'UTF-8'));
	}

	/** Stored AoXML as plain text, e.g. for titles and labels: an item by its name */
	public static function plain(string $aoxml): string {
		$document = (new AoXmlParser())->parse($aoxml);
		return trim((new PlainExporter())->export($document, self::context()));
	}

	/**
	 * Convert the stored BBML of a column to AoXML, for migrations
	 *
	 * Only values with markup or entities in them are converted, every
	 * distinct value once.
	 */
	public static function migrateColumn(DB $db, string $table, string $column): void {
		$values = $db->table($table)
			->where(static function (QueryBuilder $query) use ($column): void {
				$query->where($column, 'like', '%<%')
					->orWhere($column, 'like', '%>%')
					->orWhere($column, 'like', '%&%');
			})
			->select($column)
			->distinct()
			->pluckStrings($column)
			->toList();
		foreach ($values as $value) {
			$converted = self::fromBbml($value);
			if ($converted !== $value) {
				$db->table($table)->where($column, $value)->update([$column => $converted]);
			}
		}
	}

	private static function serialize(Document $document): string {
		return trim((new AoXmlSerializer())->export($document, self::context()));
	}

	private static function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider([]));
	}
}
