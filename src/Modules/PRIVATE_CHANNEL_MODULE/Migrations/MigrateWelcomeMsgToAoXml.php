<?php declare(strict_types=1);

namespace Nadybot\Modules\PRIVATE_CHANNEL_MODULE\Migrations;

use Nadybot\Core\{Attributes as NCA, DB};
use Nadybot\Core\Migrations\ConvertTemplatesToAoXml;
use Nadybot\Core\Types\SchemaMigration;
use Psr\Log\LoggerInterface;

/** The welcome message is an AoXml template now */
#[NCA\Migration(order: 2026_12_30_14_00_00)]
class MigrateWelcomeMsgToAoXml implements SchemaMigration {
	public function migrate(LoggerInterface $logger, DB $db): void {
		ConvertTemplatesToAoXml::convertSetting($logger, $db, 'welcome_msg_string', self::convert(...));
	}

	/** A former welcome message as AoXml template, or null if it cannot be converted */
	public static function convert(string $message): ?string {
		// <link> is neither BBML nor AoXml, so hide it from the importer
		$tags = ["\u{E000}" => '<link>', "\u{E001}" => '</link>'];
		$template = ConvertTemplatesToAoXml::toAoXml(str_replace(array_values($tags), array_keys($tags), $message));
		return isset($template) ? strtr($template, $tags) : null;
	}
}
