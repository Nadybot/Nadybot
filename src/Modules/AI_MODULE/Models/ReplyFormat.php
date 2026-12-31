<?php declare(strict_types=1);

namespace Nadybot\Modules\AI_MODULE\Models;

/**
 * Represents the formatting of a sendCommand result
 */
enum ReplyFormat: string {
	/** The content is raw Markdown from the LLM and needs bot-formatting */
	case MARKDOWN = 'markdown';

	/** The content is BBML that the LLM copied from the output of a command */
	case BBML = 'bbml';

	/** The content is the result of a tool, and must be shown as it is */
	case TEXT = 'text';
}
