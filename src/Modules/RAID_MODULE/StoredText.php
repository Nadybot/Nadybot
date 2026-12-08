<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Document;
use AO\Markup\Export\{AoXmlSerializer, BbmlExporter};
use AO\Markup\Import\BbmlImporter;
use AO\Markup\Parser\AoXmlParser;
use Nadybot\Core\Markup;

/**
 * The texts the raid module stores as AoXML
 *
 * Raid descriptions and points log reasons are what raid leaders typed, and
 * the auctioned items what auctioneers typed: text, usually with pasted item
 * links. They are stored as AoXML, and exported to other bots as BBML.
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

	private static function serialize(Document $document): string {
		return trim((new AoXmlSerializer())->export($document, self::context()));
	}

	private static function context(): RenderContext {
		return new RenderContext(new ArrayPlaceholderProvider([]));
	}
}
