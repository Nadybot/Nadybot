<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\SYSTEM;

use Nadybot\Core\DB\DBType;

/** Basic information about the bot, like OS, architecture, bot name, workers, and org */
class BasicSystemInformation {
	/**
	 * @param string        $bot_name    Name of the bot character in AO
	 * @param string[]      $workers     Name(s) of the worker characters in AO
	 * @param string[]      $superadmins Name(s) of the character(s) running the bot, empty if not set
	 * @param ?string       $org         Name of the org this bot is in or null if not in an org
	 * @param ?int          $org_id      ID of the org this bot is in or null if not in an org
	 * @param string        $bot_version Which Nadybot version are we running?
	 * @param string        $php_version Which PHP version are we running?
	 * @param string        $event_loop  Which event loop driver are we running?
	 * @param string        $fs          Which file system driver are we running?
	 * @param string        $os          Which operating system/kernel are we running?
	 * @param DBType        $db_type     Which database type (mysql/sqlite) are we using?
	 * @param Endianness    $endianness  Which endianness (little-endian, big-endian) are we running on?
	 * @param ?string       $web_symbol  The symbol in front of commands in the web chat, or null if it takes no commands
	 * @param StyleColors   $colors      The configured colors of styles in messages
	 * @param LinkTemplates $links       The configured websites of items and icons
	 *
	 * @psalm-param list<string> $superadmins
	 * @psalm-param list<string> $workers
	 */
	public function __construct(
		public string $bot_name,
		public array $workers,
		public array $superadmins,
		public ?string $org,
		public ?int $org_id,
		public string $bot_version,
		public string $php_version,
		public string $event_loop,
		public string $fs,
		public string $os,
		public DBType $db_type,
		public Endianness $endianness,
		public ?string $web_symbol,
		public StyleColors $colors,
		public LinkTemplates $links,
	) {
	}
}
