<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use AO\Markup\{Build as B, Content, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\{AoXmlSerializer, BbmlExporter, PlainExporter};
use AO\Markup\Import\BbmlImporter;
use AO\Markup\Parser\AoXmlParser;
use Closure;
use Nadybot\Core\DB\DBType;
use Nadybot\Core\{DB, Markup, QueryBuilder, Safe};

/**
 * Text that users typed and the bot stores as AoXML
 *
 * Raid descriptions, points log reasons, auctioned items and comments about
 * players are text, often with pasted item links. They are stored as AoXML,
 * and exported to other bots as BBML.
 */
final class StoredText {
	/**
	 * Text of the game client in which players may use tags like <red>, as AoXML to store
	 *
	 * The client escapes these tags, so they are unescaped first. This is only
	 * for what older versions and other bots stored or exported, commands use
	 * fromContentWithTags().
	 */
	public static function fromAomlWithTags(string $aoml): string {
		return self::fromBbml(Safe::pregReplace('/&lt;(\/?[a-z]+)&gt;/', '<$1>', $aoml));
	}

	/**
	 * Something typed in a command, as AoXML to store, in which players may use tags like <red>
	 *
	 * Only tags without attributes are read as tags, so nobody can type a link.
	 * Colours can end with `</red>` or, as in BBML, with `<end>`.
	 */
	public static function fromContentWithTags(InlineContent $content): string {
		$bbml = Safe::pregReplaceCallback(
			'/&lt;(\/?)(?!a&gt;)(\w+)&gt;/i',
			/** @param array<array-key,string> $match */
			static fn (array $match): string => match (true) {
				$match[1] === '' => "<{$match[2]}>",
				in_array(strtolower($match[2]), ['i', 'u', 'b', 'center'], true) => "</{$match[2]}>",
				default => '<end>',
			},
			self::toBbml(self::fromContent($content))
		);
		return self::fromBbml($bbml);
	}

	/** BBML that older versions stored or other bots exported, as AoXML to store */
	public static function fromBbml(string $bbml): string {
		return self::serialize((new BbmlImporter())->import($bbml));
	}

	/** Something the bot built itself, or an argument of a command, as AoXML to store */
	public static function fromContent(Content $content): string {
		return self::serialize(B::document($content));
	}

	/** Stored AoXML as BBML, to export it to other bots */
	public static function toBbml(string $aoxml): string {
		$document = (new AoXmlParser())->parse($aoxml);
		return trim((new BbmlExporter())->export($document, self::context()));
	}

	/** Stored AoXML as inline content, as plain text if it is more than one paragraph */
	public static function display(Markup $markup, string $aoxml): InlineContent {
		return $markup->inlineAoXml($aoxml) ?? B::text(self::plain($aoxml));
	}

	/** Stored AoXML as plain text, e.g. for titles and labels: an item by its name, a popup by its link */
	public static function plain(string $aoxml): string {
		$document = (new PopupRemover())->transform((new AoXmlParser())->parse($aoxml), self::context());
		return trim((new PlainExporter())->export($document, self::context()));
	}

	/**
	 * Convert the stored BBML of a column to AoXML, for migrations
	 *
	 * Only values with markup or entities in them are converted, every
	 * distinct value once. Values with an `<item>` are AoXML already.
	 *
	 * @param array<string,string>        $where   Convert only rows with these values, e.g. one setting
	 * @param null|Closure(string):string $convert What makes AoXML of a value, by default fromBbml()
	 */
	public static function migrateColumn(DB $db, string $table, string $column, array $where=[], ?Closure $convert=null): void {
		$convert ??= self::fromBbml(...);

		// No distinct(): for MySQL, "Raid" and "raid" are the same
		$values = $db->table($table)
			->where($where)
			->where(static function (QueryBuilder $query) use ($column): void {
				$query->where($column, 'like', '%<%')
					->orWhere($column, 'like', '%>%')
					->orWhere($column, 'like', '%&%');
			})
			->pluckStrings($column)
			->unique()
			->toList();

		/** @var array<string,string> The new values by the old ones */
		$pending = [];
		foreach ($values as $value) {
			if (str_contains($value, '<item id=')) {
				continue;
			}
			$converted = $convert($value);
			if ($converted !== $value) {
				$pending[$value] = $converted;
			}
		}
		foreach (self::inSafeOrder($pending) as [$value, $converted]) {
			$query = $db->table($table)->where($where);
			if ($db->getType() === DBType::MySQL) {
				$name = $query->getGrammar()->wrap($column);
				$query->whereRaw("BINARY CONVERT({$name} USING utf8mb4) = ?", [$value]);
			} else {
				$query->where($column, $value);
			}
			$query->update([$column => $converted]);
		}
	}

	/**
	 * Order replacements, so that no result of one is replaced again by a later one
	 *
	 * With "&amp;lt;" → "&lt;" and "&lt;" → "<", the second one must come first.
	 *
	 * @param array<string,string> $replacements The new values by the old ones
	 *
	 * @return list<array{string,string}> The old and the new values
	 */
	private static function inSafeOrder(array $replacements): array {
		$result = [];
		while (count($replacements) > 0) {
			$safe = array_filter(
				$replacements,
				static fn (string $new): bool => !array_key_exists($new, $replacements)
			);
			// Values that become each other have no safe order
			foreach (count($safe) > 0 ? $safe : $replacements as $old => $new) {
				$result []= [$old, $new];
				unset($replacements[$old]);
			}
		}
		return $result;
	}

	private static function serialize(Document $document): string {
		return trim((new AoXmlSerializer())->export($document, self::context()));
	}

	private static function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider([]));
	}
}
