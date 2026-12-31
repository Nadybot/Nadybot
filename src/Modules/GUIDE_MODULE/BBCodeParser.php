<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

/**
 * Reads the BBCode of AO-Universe into a tree
 *
 * The syntax is documented on <https://www.ao-universe.com/mobile/parser.php?bot=nadybot>.
 * Tables and lists only have separators there, here they get real rows, cells and items:
 * "ct" has "cttr"s, these have "cttd"s, and "list" has "*"s.
 *
 * Tags that are not closed or were never opened are ignored, like on the website. If
 * something in brackets is not a tag ("press [H]"), it stays text.
 */
class BBCodeParser {
	/** Tags without a closing tag */
	private const array VOID = ['br', 'anchor', 'ts_ts', 'ts_ts2'];

	/** Tags that separate the content of the tag they are in */
	private const array SEPARATORS = ['cttd' => 'ct', 'cttr' => 'ct', '*' => 'list'];

	/** Tags that only change what text looks like, so they may overlap with others */
	private const array STYLES = ['b', 'i', 'u', 'color', 'size'];

	/** Tags that nothing in them can close, except for their own closing tag */
	private const array CONTAINERS = ['ct', 'list', 'quote', 'spoiler'];

	/** Tags that can be closed by the closing tag of another one */
	private const array SAME = [
		'localurl' => 'url',
		'itemname' => 'item',
		'itemicon' => 'item',
	];

	/** A tag; its parameter can have tags, too: [spoiler=[b]Title[/b]] */
	private const string TAG = '~\[(/?)([a-z_0-9]+|\*)(?::[a-z0-9]+)?(?:[ =]((?:[^\[\]]|\[[^\[\]]*\])*))?\]~i';

	/** @return list<string|BBCodeNode> */
	public function parse(string $bbcode): array {
		$matches = [];
		\Safe\preg_match_all(self::TAG, $bbcode, $matches, \PREG_SET_ORDER|\PREG_OFFSET_CAPTURE);

		/** @var list<array{0: array{string,int<-1,max>}, 1: array{string,int<-1,max>}, 2: array{non-empty-string,int<-1,max>}, 3?: array{string,int<-1,max>}}> $matches */

		// What is still to be closed, so we know which tags are never closed
		$closing = [];
		foreach ($matches as $match) {
			if ($match[1][0] !== '') {
				$name = $this->group($match[2][0]);
				$closing[$name] = ($closing[$name] ?? 0) + 1;
			}
		}

		$root = new BBCodeNode('');
		$stack = [$root];
		$pos = 0;
		foreach ($matches as $match) {
			[$raw, $offset] = $match[0];
			$name = strtolower($match[2][0]);
			$isClosing = $match[1][0] !== '';
			$group = $this->group($name);
			$isTag = $isClosing
				|| isset(self::SEPARATORS[$name])
				|| in_array($name, self::VOID, true)
				|| ($closing[$group] ?? 0) > 0
				|| in_array($name, [...self::STYLES, ...self::CONTAINERS], true);
			if (!$isTag) {
				continue;
			}
			$this->append($stack, substr($bbcode, $pos, $offset - $pos));
			$pos = $offset + strlen($raw);
			if ($isClosing) {
				$closing[$group]--;
				$this->close($stack, $group);
				continue;
			}
			$node = new BBCodeNode($name, trim($match[3][0] ?? ''));
			if (isset(self::SEPARATORS[$name])) {
				$this->separate($stack, $node);
			} elseif (in_array($name, self::VOID, true)) {
				$this->append($stack, $node);
			} elseif (($closing[$group] ?? 0) > 0) {
				$this->open($stack, $node);
			}
		}
		$this->append($stack, substr($bbcode, $pos));
		return $root->children;
	}

	/** The name that the opening and the closing tag have in common */
	private function group(string $name): string {
		$name = strtolower($name);
		return self::SAME[$name] ?? $name;
	}

	/** @param list<BBCodeNode> $stack */
	private function append(array $stack, string|BBCodeNode $child): void {
		$last = array_key_last($stack);
		if ($last !== null && $child !== '') {
			$stack[$last]->children []= $child;
		}
	}

	/** @param list<BBCodeNode> $stack */
	private function open(array &$stack, BBCodeNode $node): void {
		$this->append($stack, $node);
		$stack []= $node;
		if ($node->name === 'ct') {
			$this->open($stack, new BBCodeNode('cttr'));
			// The first cell has no tag of its own, its alignment is in the one of the table
			$this->open($stack, new BBCodeNode('cttd', $node->param));
		}
	}

	/**
	 * Close the innermost tag of this group and everything in it
	 *
	 * @param list<BBCodeNode> $stack
	 */
	private function close(array &$stack, string $group): void {
		$index = $this->find($stack, $group);
		if ($index === null) {
			return;
		}
		$inner = array_slice($stack, $index + 1);
		$stack = array_slice($stack, 0, $index);
		if (in_array($group, self::CONTAINERS, true)) {
			return;
		}
		// [b][i]…[/b]…[/i]: what was not closed goes on behind it
		foreach ($inner as $node) {
			if (in_array($node->name, self::STYLES, true)) {
				$this->open($stack, new BBCodeNode($node->name, $node->param));
			}
		}
	}

	/**
	 * Start the next row, cell or item
	 *
	 * @param list<BBCodeNode> $stack
	 */
	private function separate(array &$stack, BBCodeNode $node): void {
		$index = $this->find($stack, self::SEPARATORS[$node->name]);
		if ($index === null) {
			$this->append($stack, $node);
			return;
		}
		// The cell stays in the row, everything else is directly in the container
		array_splice($stack, $index + ($node->name === 'cttd' ? 2 : 1));
		if ($node->name === 'cttr') {
			$this->open($stack, new BBCodeNode('cttr'));
			$node = new BBCodeNode('cttd', $node->param);
		}
		$this->open($stack, $node);
	}

	/**
	 * The position of the innermost open tag of this group, or null
	 *
	 * @param list<BBCodeNode> $stack
	 */
	private function find(array $stack, string $group): ?int {
		for ($i = count($stack) - 1; $i > 0; $i--) {
			if ($this->group($stack[$i]->name) === $group) {
				return $i;
			}
			if (in_array($stack[$i]->name, self::CONTAINERS, true)) {
				return null;
			}
		}
		return null;
	}
}
