<?php declare(strict_types=1);

namespace Nadybot\Modules\AI_MODULE;

use AO\Markup\Content;
use Nadybot\Core\{Markup, Types\CommandReply};

/**
 * Collects the replies of a command that an AI runs
 *
 * The AI reads them as text, but what is shown to the user are the replies themselves.
 */
final class CommandOutput implements CommandReply {
	/** @var list<string|Content> */
	private array $replies = [];

	/** {@inheritDoc} */
	public function reply(string|array|Content $msg): void {
		array_push($this->replies, ...(is_array($msg) ? $msg : [$msg]));
	}

	/** @return list<string|Content> */
	public function getReplies(): array {
		return $this->replies;
	}

	/**
	 * The replies as the AI sees them
	 *
	 * This is BBML, because the AI repeats links from it in its Markdown answer,
	 * and AOMarkup's MarkdownImporter only understands them as BBML.
	 */
	public function forModel(Markup $markup): string {
		$text = '';
		foreach ($this->replies as $reply) {
			$text .= implode("\n", $markup->bbml($reply)) . "\n";
		}
		return $text;
	}
}
