<?php declare(strict_types=1);

namespace Nadybot\Core\ParamClass;

use Nadybot\Core\CommandText;

/**
 * This allows a command to be given as parameter, to run or to store it
 *
 * It keeps the text as it came in, so items in it survive. A `string` would be
 * readable text, in which they are only names.
 */
class PCommandLine extends Base {
	protected static string $regExp = '.+';

	public function __construct(protected string $value) {
	}

	/** The command for `CmdContext::$message`, never show this to anyone */
	public function __invoke(): string {
		return $this->value;
	}

	/** The command as readable text */
	public function __toString(): string {
		return CommandText::toPlain($this->value);
	}
}
