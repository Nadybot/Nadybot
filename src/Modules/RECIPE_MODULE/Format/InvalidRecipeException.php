<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE\Format;

use Exception;
use Throwable;

/** A recipe file that does not follow the format, the message names the path of the error */
final class InvalidRecipeException extends Exception {
	public static function at(string $path, string $problem, ?Throwable $previous=null): self {
		return new self(($path === '') ? $problem : "{$path}: {$problem}", 0, $previous);
	}
}
