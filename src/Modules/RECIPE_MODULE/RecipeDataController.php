<?php declare(strict_types=1);

namespace Nadybot\Modules\RECIPE_MODULE;

use function Amp\Future\await;

use Amp\DeferredFuture;
use Amp\Http\Client\HttpClientBuilder;
use AO\Markup\Build as B;
use Closure;
use Nadybot\Core\{
	Attributes as NCA,
	BotRunner,
	CmdContext,
	DB,
	Exceptions\ExportDownloadException,
	ExportDownloader,
	Filesystem,
	ModuleInstance,
	SettingManager,
	Types\AccessLevel,
	Types\SettingMode,
	Types\Status,
};
use Nadybot\Modules\ITEMS_MODULE\ItemsController;
use Nadybot\Modules\RECIPE_MODULE\Exceptions\RecipeImportException;
use Nadybot\Modules\RECIPE_MODULE\Import\RecipeImporter;
use Psr\Log\LoggerInterface;

/**
 * Keeps the recipe tables up to date with the recipe data of the bot's dimension
 *
 * The data is one complete export per server. It is imported when the bot
 * connects and has no recipes yet (after the item data, see
 * RecipeController), then checked periodically.
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'recipeupdate',
		accessLevel: AccessLevel::Admin,
		description: 'Check for new recipe data and import it',
	),
]
class RecipeDataController extends ModuleInstance {
	/** Maximum size of a recipe export */
	public const int MAX_SIZE = 256 * 1_024 * 1_024;

	/** Placeholder in the URL setting for the bot's dimension */
	public const string DIMENSION_PLACEHOLDER = '{dimension}';

	/** Default of the recipe data URL, the {dimension} is the bot's dimension */
	public const string DEFAULT_RECIPE_DATA_URL = 'https://nadybot.github.io/Recipes/rk{dimension}-recipes.json';

	/** Where the recipe data comes from in a test run, ignoring the setting */
	private const string TEST_DATA_VARIABLE = 'NADYBOT_RECIPE_DATA';

	/** URL of the recipe export */
	#[NCA\Setting\Text(accessLevel: AccessLevel::Admin)]
	public string $recipeDataUrl = self::DEFAULT_RECIPE_DATA_URL;

	/** Version of the imported recipe data */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $recipeDataVersion = '';

	/** URL the imported recipe data was loaded from */
	#[NCA\Setting\Text(mode: SettingMode::NoEdit)]
	public string $recipeDataSource = '';

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private HttpClientBuilder $builder;

	#[NCA\Inject]
	private SettingManager $settingManager;

	#[NCA\Inject]
	private ItemsController $itemsController;

	/**
	 * The update that is running, completed when it is over
	 *
	 * @var ?DeferredFuture<null>
	 */
	private ?DeferredFuture $running = null;

	/** The downloader of the running update, fresh for every one */
	private ?ExportDownloader $downloader = null;

	/** Import the recipe data if none is stored yet; a failure is logged, there are no recipes then */
	public function importIfEmpty(): void {
		if ($this->db->table(Recipe::getTable())->exists()) {
			return;
		}
		try {
			$this->logger->notice('{message}', ['message' => $this->update(false)]);
		} catch (RecipeImportException $e) {
			$this->logger->error('Unable to import the recipe data, there are no recipes: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		}
	}

	/** Check for new recipe data */
	#[NCA\Timer(interval: '24h', defaultStatus: Status::Enabled)]
	public function checkForRecipeData(): void {
		try {
			$message = $this->update(false);
			$this->logger->notice('{message}', ['message' => $message]);
		} catch (RecipeImportException $e) {
			$this->logger->warning('Unable to update the recipe data: {error}', [
				'error' => $e->getMessage(),
				'exception' => $e,
			]);
		}
	}

	/** Check for new recipe data and import it, or re-import it with 'force' */
	#[NCA\HandlesCommand('recipeupdate')]
	#[NCA\Help\Example('recipeupdate')]
	#[NCA\Help\Example('recipeupdate force', 'Import the recipe data, even if it is up to date')]
	public function recipeUpdateCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('force')] ?string $force,
	): void {
		try {
			$message = B::text($this->update(isset($force), static fn (string $progress) => $context->reply(B::text($progress))));
		} catch (RecipeImportException $e) {
			$message = B::error('Unable to update the recipe data: ' . $e->getMessage());
		}
		$context->reply($message);
	}

	/**
	 * Where the recipe data comes from: the URL of the bot's dimension, or a local export
	 *
	 * In a test run, the environment variable NADYBOT_RECIPE_DATA names the export the tests
	 * run against, so they need no network.
	 *
	 * @throws RecipeImportException if no location is configured
	 */
	public function location(): ?string {
		if (BotRunner::getArguments()->testRun) {
			$testData = getenv(self::TEST_DATA_VARIABLE);
			if (is_string($testData) && $testData !== '') {
				return $testData;
			}
		}
		$location = trim($this->recipeDataUrl);
		if ($location === '' || strtolower($location) === 'none') {
			return null;
		}
		return str_replace(self::DIMENSION_PLACEHOLDER, (string)$this->db->getDim(), $location);
	}

	/**
	 * Check for new recipe data and import it
	 *
	 * While another update is running, e.g. the first import when the bot
	 * connects, this waits for it to be over and then runs.
	 *
	 * @param bool                   $force    Import the data, even if the version is unchanged
	 * @param ?Closure(string):mixed $progress Called with a message before the import starts
	 *
	 * @return string A message describing the outcome
	 *
	 * @throws RecipeImportException if the data could not be updated, the old data is kept
	 */
	public function update(bool $force, ?Closure $progress=null): string {
		while (isset($this->running)) {
			await([$this->running->getFuture()]);
		}

		/** @var DeferredFuture<null> $running */
		$running = new DeferredFuture();
		$this->running = $running;
		try {
			return $this->runUpdate($force, $progress);
		} finally {
			$this->running = null;
			$running->complete();
		}
	}

	private function runUpdate(bool $force, ?Closure $progress): string {
		$this->downloader = null;
		$location = $this->location();
		if ($location === null) {
			throw new RecipeImportException('No URL for the recipe data configured.');
		}
		$installed = $location === $this->recipeDataSource ? $this->recipeDataVersion : '';
		try {
			$version = $this->downloader()->version($location);
		} catch (ExportDownloadException $e) {
			if (!$force) {
				throw new RecipeImportException($e->getMessage(), 0, $e);
			}
			$version = null;
		}
		if (!$force && $installed !== '' && $version === $installed) {
			return "The recipe data is up to date (version {$version}).";
		}

		if (isset($progress)) {
			$progress((($version !== null && $version === $installed) ? 'Re-importing' : 'Importing') . ' recipe data' . (isset($version) ? " {$version}" : '') . '...');
		}

		$downloadStart = microtime(true);
		try {
			[$body, $encoding] = $this->downloader()->read($location, self::MAX_SIZE);
			$downloadSeconds = microtime(true) - $downloadStart;
			$deflateStart = microtime(true);
			$this->downloader()->verifyDecodedChecksum($location, $body, $encoding);
			$deflateSeconds = microtime(true) - $deflateStart;
		} catch (ExportDownloadException $e) {
			throw new RecipeImportException($e->getMessage(), 0, $e);
		}
		$importer = new RecipeImporter($this->db, $this->itemsController, $this->logger);
		$memoryBefore = memory_get_usage(true);
		$run = $importer->import($body, $encoding);
		$result = $run->result;
		$memory = (memory_get_usage(true) - $memoryBefore) / 1_048_576;
		$memoryPeak = memory_get_peak_usage(true) / 1_048_576;

		$this->settingManager->save('recipe_data_version', $result->version);
		$this->settingManager->save('recipe_data_source', $location);

		$message = "Imported recipe data {$result->version}: {$result->stored()} recipes ({$result->metaRecipes} meta), ".
			"{$result->itemSources} items with sources. ".
			sprintf(
				'Downloaded %.1f MB in %.1fs, deflate %.1fs, parse %.1fs, insert %.1fs, memory %.1f MB (peak %.1f MB).',
				strlen($body) / 1_048_576,
				$downloadSeconds,
				$deflateSeconds,
				$run->parseSeconds,
				$run->storeSeconds,
				$memory,
				$memoryPeak,
			);
		if (count($result->unreadable)) {
			$message .= ' Could not be read: ' . implode('; ', $result->unreadable) . '.';
		}
		return $message;
	}

	private function downloader(): ExportDownloader {
		return $this->downloader ??= new ExportDownloader($this->builder, $this->fs, $this->logger);
	}
}
