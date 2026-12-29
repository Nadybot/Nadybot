<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use Psr\Log\AbstractLogger;
use Stringable;

/** Collects what the AoXML parser complains about, to find out if markup is valid */
final class ParserWarnings extends AbstractLogger {
	/** @var list<string> */
	public array $warnings = [];

	/** @param array<mixed> $context */
	public function log(mixed $level, string|Stringable $message, array $context=[]): void {
		$this->warnings []= (string)$message;
	}
}
