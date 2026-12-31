<?php declare(strict_types=1);

namespace Nadybot\Core\Migrations;

use AO\Markup\Context\{ArrayPlaceholderProvider, RenderContext};
use AO\Markup\Export\AoXmlSerializer;
use AO\Markup\Import\{BbmlImporter, Fidelity};
use AO\Markup\Node\Paragraph;
use AO\Markup\Parser\AoXmlParser;
use AO\Markup\Widget\WidgetRegistry;
use Closure;
use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Setting;
use Psr\Log\{AbstractLogger, LoggerInterface};
use Stringable;

/**
 * Convert the stored values of template settings from BBML to AoXml
 *
 * The templates themselves are AoXml now (or plain text for URLs), so values
 * that an admin saved in BBML are imported and written as AoXml. A value that
 * cannot be converted to one line of inline AoXml is removed, so the setting
 * gets its new default.
 */
#[NCA\Migration(order: 2026_12_01_18_00_00)]
class ConvertTemplatesToAoXml implements SchemaMigration {
	/** Templates that are AoXml now */
	private const array AOXML = [
		'nick_format',
		'tower_attack_format',
		'tower_victory_format',
		'site_abandoned_format',
		'own_tower_hit_format',
		'own_shield_disabled_format',
		'gas_change_format',
		'site_goes_cold_format',
		'site_goes_hot_format',
		'site_planted_format',
		'site_destroyed_format',
		'site_tower_change_format',
		'unauctioned_item_message',
		'priv_join_message',
		'priv_leave_message',
		'leader_echo_format',
		'death_counter_display',
		'will_spawn_text',
		'should_spawn_text',
		'has_spawned_text',
		'should_vulnerable_text',
		'is_vulnerable_text',
		'gauntlet_expiry_warning',
		'gauntlet_expired_notification',
		'gauntlet_set_notification',
		'org_logoff_message',
		'org_logon_message',
	];

	/** Templates that are plain text now, e.g. URLs */
	private const array TEXT = [
		'item_website',
		'console_item_display',
		'routed_sender_format',
	];

	/** Parts of former options that have no AoXml form, and what replaces them */
	private const array REPLACE = [
		// A tag named after a placeholder; the attacker's name is in their faction's colour now
		'{?att-faction:<{att-faction}>{att-name}<end>}{!att-faction:<highlight>{c-att-name}<end>}' => '{c-att-name}',
		// Templates are one line of inline content, so a tab cannot indent
		"\n<tab>" => "\n",
	];

	public function migrate(LoggerInterface $logger, DB $db): void {
		$settings = $db->table(Setting::getTable())
			->whereIn('name', [...self::AOXML, ...self::TEXT])
			->asObj(Setting::class);
		foreach ($settings as $setting) {
			if (!isset($setting->value)) {
				continue;
			}
			$value = in_array($setting->name, self::TEXT, true)
				? html_entity_decode($setting->value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8')
				: self::toAoXml($setting->value);
			if (!isset($value)) {
				$logger->warning(
					'The template setting {name} could not be converted to AoXml and is reset '.
					'to its default. Its old value was: {value}',
					['name' => $setting->name, 'value' => $setting->value]
				);
				$db->table(Setting::getTable())->where('name', $setting->name)->delete();
				continue;
			}
			if ($value === $setting->value) {
				continue;
			}
			$db->table(Setting::getTable())
				->where('name', $setting->name)
				->update(['value' => $value]);
		}
	}

	/**
	 * Convert the stored value of one more setting that is an AoXml template now
	 *
	 * @param null|Closure(string):?string $convert What converts the value, by default toAoXml().
	 *                                              If it returns null, the setting gets its default
	 */
	public static function convertSetting(LoggerInterface $logger, DB $db, string $name, ?Closure $convert=null): void {
		$convert ??= self::toAoXml(...);
		$old = $db->table(Setting::getTable())
			->where('name', $name)
			->whereNotNull('value')
			->pluckStrings('value')
			->first();
		if (!isset($old)) {
			return;
		}
		$value = $convert($old);
		$query = $db->table(Setting::getTable())->where('name', $name);
		if (isset($value)) {
			$query->update(['value' => $value]);
			return;
		}
		$logger->warning(
			'The template setting {name} could not be converted to AoXml and is reset '.
			'to its default. Its old value was: {value}',
			['name' => $name, 'value' => $old]
		);
		$query->delete();
	}

	/** A BBML template as AoXml, or null if it is not one line of inline content */
	public static function toAoXml(string $bbml): ?string {
		$bbml = str_replace(array_keys(self::REPLACE), array_values(self::REPLACE), $bbml);
		$context = new RenderContext(new ArrayPlaceholderProvider([]));
		$document = (new BbmlImporter(fidelity: Fidelity::Structured))->import($bbml);
		// A ">" needs no escaping in AoXml, and options write "->" as it is
		$aoxml = str_replace('&gt;', '>', trim((new AoXmlSerializer())->export($document, $context)));

		$warnings = new class () extends AbstractLogger {
			public int $count = 0;

			/** @param array<mixed> $context */
			public function log(mixed $level, string|Stringable $message, array $context=[]): void {
				$this->count++;
			}
		};
		$parsed = (new AoXmlParser(WidgetRegistry::withBuiltins(), $warnings))->parse($aoxml);
		if ($warnings->count > 0
			|| count($parsed->windows) > 0
			|| count($parsed->body->children) > 1
			|| (count($parsed->body->children) === 1 && !($parsed->body->children[0] instanceof Paragraph))
		) {
			return null;
		}
		return $aoxml;
	}
}
