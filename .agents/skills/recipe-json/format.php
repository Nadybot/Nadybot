<?php declare(strict_types=1);

/**
 * Lay out recipe files with Nadybot\Modules\RECIPE_MODULE\Format\CompactJson
 *
 * php .agents/skills/recipe-json/format.php [--check] [file.json ...]
 *
 * Without files, all recipes in src/Modules/RECIPE_MODULE/recipes/ and the
 * module's item_sources.json are laid out.
 * With --check, nothing is written: the files that are not laid out are listed
 * and the exit code is 1 if there are any.
 */

use Nadybot\Modules\RECIPE_MODULE\Format\CompactJson;

$root = dirname(__DIR__, 3);
require "{$root}/vendor/autoload.php";

$args = array_slice($argv, 1);
$check = in_array('--check', $args, true);
$files = array_values(array_filter($args, static fn (string $arg): bool => $arg !== '--check'));
if (!count($files)) {
	$files = [
		...(glob("{$root}/src/Modules/RECIPE_MODULE/recipes/*.json") ?: []),
		"{$root}/src/Modules/RECIPE_MODULE/item_sources.json",
	];
}

$changed = 0;
$failed = 0;
foreach ($files as $file) {
	$json = file_get_contents($file);
	if ($json === false) {
		fwrite(\STDERR, "{$file}: cannot be read\n");
		$failed++;
		continue;
	}
	try {
		$laidOut = CompactJson::format($json);
	} catch (JsonException $e) {
		fwrite(\STDERR, "{$file}: {$e->getMessage()}\n");
		$failed++;
		continue;
	}
	if ($laidOut === $json) {
		continue;
	}
	$changed++;
	if ($check) {
		echo "{$file}\n";
	} elseif (file_put_contents($file, $laidOut) === false) {
		fwrite(\STDERR, "{$file}: cannot be written\n");
		$failed++;
	}
}
if (!$check) {
	echo "{$changed} of " . count($files) . " files laid out\n";
}
exit(($failed || ($check && $changed)) ? 1 : 0);
