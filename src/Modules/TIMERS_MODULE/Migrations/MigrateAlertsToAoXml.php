<?php declare(strict_types=1);

namespace Nadybot\Modules\TIMERS_MODULE\Migrations;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Import\BbmlImporter;
use Closure;
use Nadybot\Core\{
	Attributes as NCA,
	Config\BotConfig,
	DB,
	Safe,
	Types\SchemaMigration,
};
use Nadybot\Modules\TIMERS_MODULE\Timer;
use Nadylib\Type;
use Psr\Log\LoggerInterface;
use Safe\Exceptions\JsonException;

/** Timer alerts store their message as AoXML instead of BBML */
#[NCA\Migration(order: 2026_12_07_12_00_00)]
class MigrateAlertsToAoXml implements SchemaMigration {
	#[NCA\Inject]
	private BotConfig $config;

	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = Timer::getTable();
		// Settings are not loaded while migrating, so this cannot use the Markup service
		$importer = new BbmlImporter(logger: $logger, botName: $this->config->main->character);
		$serializer = new AoXmlSerializer();
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$toAoXml = static fn (string $bbml): string => trim($serializer->export($importer->import($bbml), $context));

		/** @var iterable<object{id:string,alerts:?string}> */
		$timers = $db->table($table)->select(['id', 'alerts'])->get();
		foreach ($timers as $timer) {
			$alerts = self::convertAlerts($timer->alerts, $toAoXml);
			if ($alerts === $timer->alerts) {
				continue;
			}
			$db->table($table)->where('id', $timer->id)->update(['alerts' => $alerts]);
		}
	}

	/**
	 * Convert the messages in a timer's JSON-encoded alerts
	 *
	 * Everything else in the alerts stays as it is. Alerts that cannot be
	 * decoded are left alone; they are dropped when the timer is read.
	 *
	 * @param ?string                $alerts  The JSON-encoded alerts of one timer
	 * @param Closure(string):string $convert Converts one BBML message to AoXML
	 */
	public static function convertAlerts(?string $alerts, Closure $convert): ?string {
		if (!isset($alerts)) {
			return null;
		}
		try {
			$decoded = Safe::jsonDecode($alerts, Type\vec(Type\mixedDict()));
		} catch (JsonException) {
			return $alerts;
		}
		foreach ($decoded as $i => $alert) {
			$message = $alert['message'] ?? null;
			if (is_string($message)) {
				$decoded[$i]['message'] = $convert($message);
			}
		}
		return \Safe\json_encode($decoded);
	}
}
