<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\PREFERENCES\Migrations;

use Nadybot\Core\Attributes as NCA;
use Nadybot\Core\{DB, Types\SchemaMigration};
use Nadybot\Core\DBSchema\Preferences;
use Psr\Log\LoggerInterface;

/** Preferences are named in kebab-case */
#[NCA\Migration(order: 2026_12_16_18_00_00)]
class RenameToKebabCase implements SchemaMigration {
	private const array RENAMES = [
		'help_legend' => 'help-legend',
		'logoff_msg' => 'logoff-msg',
		'logon_msg' => 'logon-msg',
		'reminder_format' => 'reminder-format',
	];

	public function migrate(LoggerInterface $logger, DB $db): void {
		$table = Preferences::getTable();
		foreach (self::RENAMES as $old => $new) {
			$db->table($table)->where('name', $old)->update(['name' => $new]);
		}
	}
}
