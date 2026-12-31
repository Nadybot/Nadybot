<?php declare(strict_types=1);

namespace Nadybot\Core\Markup;

use Amp\File\FilesystemException;
use AO\Markup\Document;
use Nadybot\Core\{Attributes as NCA, Filesystem, Markup};

/**
 * Reads the text files of an admin, e.g. the rules
 *
 * Their extension tells what they are written in: `.aoxml` files are AoXML,
 * `.txt` files are BBML.
 */
#[NCA\Instance]
final class DocumentFiles {
	/** The supported extensions, the preferred one first */
	public const array EXTENSIONS = ['aoxml', 'txt'];

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private Markup $markup;

	/**
	 * Find the file for a path without extension
	 *
	 * @return ?string The path with extension, or null if there is no such file.
	 *                 If there is an AoXML and a text file, the AoXML file is used
	 *
	 * @throws FilesystemException
	 */
	public function find(string $path): ?string {
		foreach (self::EXTENSIONS as $extension) {
			if ($this->fs->exists("{$path}.{$extension}")) {
				return "{$path}.{$extension}";
			}
		}
		return null;
	}

	/**
	 * Read a file and parse it as what its extension says
	 *
	 * @throws FilesystemException
	 */
	public function load(string $file): Document {
		$content = $this->fs->read($file);
		return self::isAoXml($file) ? $this->markup->parse($content) : $this->markup->importBbml($content);
	}

	/** Whether a file is written in AoXML */
	public static function isAoXml(string $file): bool {
		return str_ends_with($file, '.aoxml');
	}

	/**
	 * The names of all supported files, without their extensions
	 *
	 * @param iterable<string> $files Names of files of one directory
	 *
	 * @return list<string> Every name once, in natural order
	 */
	public static function names(iterable $files): array {
		$names = [];
		foreach ($files as $file) {
			if (in_array(pathinfo($file, \PATHINFO_EXTENSION), self::EXTENSIONS, true)) {
				$names []= pathinfo($file, \PATHINFO_FILENAME);
			}
		}
		$names = array_unique($names);
		natcasesort($names);
		return array_values($names);
	}
}
