<?php declare(strict_types=1);

namespace Nadybot\Core\Exceptions;

use RuntimeException;

/** A data export, or a file next to it, could not be read, downloaded or verified */
class ExportDownloadException extends RuntimeException {
}
