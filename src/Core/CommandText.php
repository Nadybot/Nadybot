<?php declare(strict_types=1);

namespace Nadybot\Core;

use AO\Markup\{Build as B, InlineContent};

/**
 * The text of a command, as the game client sends it
 *
 * "&", "<" and ">" are escaped as entities, the only tags in it are the links
 * of pasted items. This is the format of `CmdContext::$message`, whatever the
 * command came from: aliases and parameters are matched against it.
 *
 * Commands do not read it themselves. `CommandArguments` gives them readable
 * text for a `string`, and text with items for an `InlineContent`.
 */
final class CommandText {
	/** An item link, the client omits the quotes when an item is part of a command link */
	private const string ITEM = '~<a\s+href=(["\']?)itemref://(\d+)/(\d+)/(\d+)\1\s*>(.*?)</a>~is';

	/** Plain text, e.g. from the console or Discord, as the text of a command */
	public static function fromPlain(string $text): string {
		return htmlspecialchars($text, \ENT_NOQUOTES | \ENT_SUBSTITUTE, 'UTF-8');
	}

	/** Plain text from the web UI, which makes `itemref://` links of the items in it */
	public static function fromPlainWithItems(string $text): string {
		$command = '';
		$offset = 0;
		while (count($match = Safe::pregMatch(self::ITEM, substr($text, $offset))) > 0) {
			$start = strpos($text, $match[0], $offset);
			if ($start === false) {
				break;
			}
			$command .= self::fromPlain(substr($text, $offset, $start - $offset))
				. self::item((int)$match[2], (int)$match[3], (int)$match[4], self::decode($match[5]));
			$offset = $start + strlen($match[0]);
		}
		return $command . self::fromPlain(substr($text, $offset));
	}

	/**
	 * The text of a command with real quotes
	 *
	 * The client also escapes quotes when a command comes from a link, but not
	 * when it was typed.
	 */
	public static function unescapeQuotes(string $command): string {
		return str_replace(['&#39;', '&quot;'], ["'", '"'], $command);
	}

	/** Readable text: without entities, and with the names of items instead of their links */
	public static function toPlain(string $command): string {
		$command = Safe::pregReplace(self::ITEM, '$5', $command);
		return self::decode($command);
	}

	/** Text with the pasted items in it, everything else is text, also what looks like a tag */
	public static function toContent(string $command): InlineContent {
		$parts = [];
		$offset = 0;
		foreach (self::items($command) as [$start, $length, $item]) {
			$parts []= self::lines(substr($command, $offset, $start - $offset));
			$parts []= $item;
			$offset = $start + $length;
		}
		$parts []= self::lines(substr($command, $offset));
		return B::text(...$parts);
	}

	/** An AoXML template as an administrator typed it: its tags are tags, pasted items are `<item>`s */
	public static function toTemplate(string $command): string {
		$command = Safe::pregReplaceCallback(
			self::ITEM,
			/** @param array<array-key,string> $match */
			static fn (array $match): string => self::fromPlain(
				"<item id=\"{$match[2]}/{$match[3]}\" ql=\"{$match[4]}\">" . self::fromPlain(self::decode($match[5])) . '</item>'
			),
			$command
		);
		return self::decode($command);
	}

	/**
	 * An item link for the text of a command, to build a command for `CmdContext::$message`
	 *
	 * @param int $low  The low ID of the item
	 * @param int $high The high ID of the item
	 */
	public static function item(int $low, int $high, int $ql, string $name): string {
		return "<a href=\"itemref://{$low}/{$high}/{$ql}\">" . self::fromPlain($name) . '</a>';
	}

	/** @return list<array{int,int,InlineContent}> Position, length and link of every item */
	private static function items(string $command): array {
		$items = [];
		$offset = 0;
		while (count($match = Safe::pregMatch(self::ITEM, substr($command, $offset))) > 0) {
			$start = strpos($command, $match[0], $offset);
			if ($start === false) {
				break;
			}
			$length = strlen($match[0]);
			$items []= [
				$start,
				$length,
				B::item((int)$match[2], (int)$match[3], (int)$match[4], self::decode($match[5])),
			];
			$offset = $start + $length;
		}
		return $items;
	}

	private static function lines(string $text): InlineContent {
		$lines = Safe::pregSplit('/\r?\n/', $text);
		return B::join(array_map(self::decode(...), $lines), separator: B::br());
	}

	private static function decode(string $text): string {
		return html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
	}
}
