<?php declare(strict_types=1);

namespace Nadybot\Modules\TRACKER_MODULE\Migrations;

use Nadybot\Core\{Attributes as NCA, DB, Safe, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Setting;
use Nadybot\Core\Migrations\ConvertTemplatesToAoXml;
use Psr\Log\LoggerInterface;

/**
 * The formats of the logon and logoff messages are AoXml templates now
 *
 * They were BBML with placeholders of their own. A format that cannot be
 * converted is removed, so the setting gets its default.
 */
#[NCA\Migration(order: 2026_12_29_20_00_00)]
class MigrateTrackerFormatToAoXml implements SchemaMigration {
	/** Former placeholders, and their replacements in the order they are applied */
	private const array REPLACE = [
		'<{faction}>{name}<end>' => '{c-name}',
		'<{faction}>{org}<end>' => '{c-org}',
		'<{faction}>{faction}<end>' => '{c-faction}',
		'<{faction}>{Faction}<end>' => '{c-faction}',
		'<{faction}>{FACTION}<end>' => '{c-faction}',
		'{Faction}' => '{faction}',
		'{FACTION}' => '{faction}',
		'{Gender}' => '{gender}',
		'{prof}' => '{short-prof}',
		'{org_rank}' => '{org-rank}',
		'{level}' => '{c-level}/{c-ai-level}',
	];

	/** Parts that are only shown if the bot knows the data for them */
	private const array OPTIONAL = [
		'/, TL<highlight>\{tl\}<end> \{short-prof\}/' => '{?tl:$0}',
		'/ \([^(){}]*\{c-level\}(?:[^(){}]|\{[a-z-]+\})*\)/' => '{?level:$0}',
		// The former format removed these, including the text in front of them
		'/(?: of|,)?\s+(?:<[a-z]+>\{org\}<end>|\{(?:c-)?org\})/' => '{?org:$0}',
		'/\s+\{org-rank\}/' => '{?org:$0}',
	];

	public function migrate(LoggerInterface $logger, DB $db): void {
		$settings = $db->table(Setting::getTable())
			->whereIn('name', ['tracker_logon', 'tracker_logoff'])
			->asObj(Setting::class);
		foreach ($settings as $setting) {
			if (!isset($setting->value)) {
				continue;
			}
			$value = self::convert($setting->value);
			$query = $db->table(Setting::getTable())->where('name', $setting->name);
			if (isset($value)) {
				$query->update(['value' => $value]);
				continue;
			}
			$logger->warning(
				'The setting {name} could not be converted to AoXml and is reset '.
				'to its default. Its old value was: {value}',
				['name' => $setting->name, 'value' => $setting->value]
			);
			$query->delete();
		}
	}

	/** A former format as AoXml template, or null if there is no equivalent */
	public static function convert(string $format): ?string {
		$format = str_replace(array_keys(self::REPLACE), array_values(self::REPLACE), $format);
		// The faction as name of a tag only works for the texts above
		if (str_contains($format, '<{')) {
			return null;
		}
		foreach (self::OPTIONAL as $pattern => $replacement) {
			$format = Safe::pregReplace($pattern, $replacement, $format);
		}
		return ConvertTemplatesToAoXml::toAoXml($format);
	}
}
