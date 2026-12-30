<?php declare(strict_types=1);

namespace Nadybot\Core\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{CommandText, DB, Markup\StoredText, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Setting;
use Psr\Log\LoggerInterface;

/**
 * Text settings are stored as readable text, not escaped like the game client sends them
 *
 * Settings nobody can edit, e.g. the topic, are AoXml, and the two error
 * messages are still read as BBML, so these keep their entities.
 */
#[NCA\Migration(order: 2026_12_30_20_00_05)]
class UnescapeTextSettings implements SchemaMigration {
	private const array MARKUP = ['no_member_error_msg', 'access_denied_error_msg'];

	public function migrate(LoggerInterface $logger, DB $db): void {
		$names = $db->table(Setting::getTable())
			->where('type', 'text')
			->where('mode', 'edit')
			->whereNotIn('name', self::MARKUP)
			->pluckStrings('name');
		foreach ($names as $name) {
			StoredText::migrateColumn(
				$db,
				Setting::getTable(),
				'value',
				where: ['name' => $name],
				convert: CommandText::toPlain(...)
			);
		}
	}
}
