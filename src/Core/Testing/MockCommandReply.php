<?php declare(strict_types=1);

namespace Nadybot\Core\Testing;

use AO\Markup\{Content, Document};
use Nadybot\Core\{Markup, Registry, Types\CommandReply};

class MockCommandReply implements CommandReply {
	/** @var list<string> */
	private array $output = [];

	/** @param string|Content|Document|list<string|Content|Document> $msg */
	public function reply(string|array|Content|Document $msg): void {
		$markup = Registry::getInstance(Markup::class);
		foreach (is_array($msg) ? $msg : [$msg] as $result) {
			if ($result instanceof Content || $result instanceof Document) {
				$result = $markup->bbml($result)[0];
			}
			$this->output []= $result;
		}
	}

	public function getOutput(): string {
		return implode('', $this->output);
	}
}
