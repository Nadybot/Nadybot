<?php declare(strict_types=1);

namespace Nadybot\Core\Types;

/** The markup a template setting is written in */
enum TemplateFormat {
	/** Inline AoXml */
	case AoXml;

	/** Plain text without any markup, e.g. a URL */
	case Text;
}
