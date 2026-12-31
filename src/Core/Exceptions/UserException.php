<?php declare(strict_types=1);

namespace Nadybot\Core\Exceptions;

use AO\Markup\{Build as B, Content};
use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\PlainExporter;
use Exception;
use Throwable;

/**
 * An exception that is to be shown to the user
 *
 * The message is plain text or markup: a string is text, never BBML, so
 * values like user input can be put in it as they are. Build markup with
 * B::format(). Reply with `$markup` to show it to the user; getMessage() is
 * its plain text, e.g. for the logs and the API.
 */
class UserException extends Exception {
	/** The message to show to the user */
	public readonly Content $markup;

	public function __construct(string|Content $message='', int $code=0, ?Throwable $previous=null) {
		$this->markup = is_string($message) ? B::text($message) : $message;
		parent::__construct(is_string($message) ? $message : self::plainText($message), $code, $previous);
	}

	/** The text of the markup, without any formatting */
	private static function plainText(Content $message): string {
		return trim((new PlainExporter())->export(
			B::document($message),
			new RenderContext(new ArrayPlaceholderProvider([])),
		));
	}
}
