<?php declare(strict_types=1);

namespace Nadybot\Core\Types;

/**
 * The markup a template setting is written in
 *
 * Bbml only exists for templates of modules that are not converted yet:
 * the bot uses AoXml internally.
 */
enum TemplateFormat {
	/** Budabot markup (<highlight>, <end>, …), imported when the template is rendered */
	case Bbml;

	/** Inline AoXml */
	case AoXml;

	/** Plain text without any markup, e.g. a URL */
	case Text;
}
