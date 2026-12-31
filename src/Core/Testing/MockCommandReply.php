<?php declare(strict_types=1);

namespace Nadybot\Core\Testing;

use AO\Markup\Content;
use Nadybot\Core\{Markup, Registry, Types\CommandReply};

class MockCommandReply implements CommandReply {
	/** @var list<string> */
	private array $output = [];

	public function __construct(
		private readonly TestFormat $format=TestFormat::Bbml,
	) {
	}

	public function reply(string|array|Content $msg): void {
		$markup = Registry::getInstance(Markup::class);
		foreach (is_array($msg) ? $msg : [$msg] as $result) {
			$this->output []= $this->render($markup, $result);
		}
	}

	public function getOutput(): string {
		return implode('', $this->output);
	}

	/** Render one message as BBML, or as AoXML if the collection asks for it */
	private function render(Markup $markup, string|Content $result): string {
		if ($this->format === TestFormat::Aoxml) {
			return $markup->aoxml($result);
		}
		if (is_string($result)) {
			return $result;
		}
		return $markup->bbml($result)[0];
	}
}
