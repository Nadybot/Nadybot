<?php declare(strict_types=1);

namespace Nadybot\Tests\Modules\RECIPE_MODULE;

use PHPUnit\Framework\TestCase;

/**
 * The recipe data of the repository Nadybot/Recipes, which this bot imports
 *
 * It is not part of the bot: a test that needs recipe content takes it from
 * the repository checked out next to the bot (../Recipes), or from the
 * directory the environment variable NADYBOT_RECIPES_DIR names. Without it,
 * such a test is skipped.
 */
final class RecipeFiles {
	public const string ENVIRONMENT_VARIABLE = 'NADYBOT_RECIPES_DIR';

	/** The directory of the recipe data, null if there is none and the tests needing it are skipped */
	public static function dir(): ?string {
		$dir = getenv(self::ENVIRONMENT_VARIABLE) ?: dirname(__DIR__, 3) . '/../Recipes';
		return is_dir("{$dir}/recipes") ? $dir : null;
	}

	/** The path of the recipe with this ID, null if there is no recipe data */
	public static function recipe(int $id): ?string {
		$dir = self::dir();
		return $dir === null ? null : "{$dir}/recipes/{$id}.json";
	}

	/** @return array<string,string> The recipe files of the data, by file name; empty if there is none */
	public static function recipes(): array {
		$files = [];
		$dir = self::dir();
		foreach ($dir === null ? [] : (glob("{$dir}/recipes/*.json") ?: []) as $file) {
			$files[basename($file)] = $file;
		}
		return $files;
	}

	/** The path of one of the schema files of the recipe data */
	public static function schema(string $file): string {
		return self::dir() . "/{$file}";
	}

	/** Skip the test when the recipe data is not checked out next to the bot */
	public static function require(): void {
		if (self::dir() === null) {
			TestCase::markTestSkipped('The recipe data is not checked out next to the bot (../Recipes), see RECIPE_MODULE/docs/RecipeData.md.');
		}
	}
}
