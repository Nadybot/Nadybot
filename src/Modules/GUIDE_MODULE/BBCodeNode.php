<?php declare(strict_types=1);

namespace Nadybot\Modules\GUIDE_MODULE;

/** A tag of a BBCode text with everything in it */
class BBCodeNode {
	/**
	 * @param string                  $name     The name of the tag in lower case
	 * @param string                  $param    Everything after the name: "18" of [size=18]
	 * @param list<string|BBCodeNode> $children Texts and tags
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $param='',
		public array $children=[],
	) {
	}

	/** All the text in this tag, without any tags */
	public function text(): string {
		$text = '';
		foreach ($this->children as $child) {
			$text .= is_string($child) ? $child : $child->text();
		}
		return $text;
	}

	/** Is one of these tags anywhere in this one? */
	public function contains(string ...$names): bool {
		foreach ($this->children as $child) {
			if ($child instanceof self && (in_array($child->name, $names, true) || $child->contains(...$names))) {
				return true;
			}
		}
		return false;
	}

	/**
	 * All the tags with this name that are directly in this one
	 *
	 * @return list<BBCodeNode>
	 */
	public function tags(string $name): array {
		$result = [];
		foreach ($this->children as $child) {
			if ($child instanceof self && $child->name === $name) {
				$result []= $child;
			}
		}
		return $result;
	}
}
