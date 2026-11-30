<?php declare(strict_types=1);

namespace Nadybot\Core\Testing;

use AO\Markup\{Content};
use Nadybot\Core\{Markup, Registry, Types\CommandReply};

class MockCommandReply implements CommandReply {
	/** @var list<string> */
	private array $output = [];

	/** @param string|Content|list<string|Content> $msg */
	public function reply(string|array|Content $msg): void {
		$markup = Registry::getInstance(Markup::class);
		foreach (is_array($msg) ? $msg : [$msg] as $result) {
			if ($result instanceof Content) {
				$result = $markup->bbml($result)[0];
			}
			$this->output []= $result;
		}
	}

	public function getOutput(): string {
		return implode('', $this->output);
	}
}
