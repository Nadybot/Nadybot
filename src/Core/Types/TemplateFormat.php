<?php declare(strict_types=1);

namespace Nadybot\Core\Types;

/**
 * The markup a template setting is written in
 *
 * Bbml only exists until all templates are converted: the bot uses AoXml internally.
 */
enum TemplateFormat {
	/** Budabot markup (<highlight>, <end>, …), imported when the template is shown */
	case Bbml;

	/** Inline AoXml */
	case AoXml;
}
