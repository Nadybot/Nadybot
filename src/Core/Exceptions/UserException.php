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
 * The message can be a BBML string or markup. Reply with `$markup` to show it
 * to the user; getMessage() is its plain text, e.g. for the logs.
 */
class UserException extends Exception {
	/** The message to show to the user, as BBML or markup */
	public readonly string|Content $markup;

	public function __construct(string|Content $message='', int $code=0, ?Throwable $previous=null) {
		$this->markup = $message;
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
