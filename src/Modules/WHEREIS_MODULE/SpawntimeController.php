<?php declare(strict_types=1);

namespace Nadybot\Modules\WHEREIS_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'spawntime',
		accessLevel: AccessLevel::Guest,
		description: 'Show (re)spawntimers',
		alias: 'spawn',
	)
]
class SpawntimeController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private WhereisController $whereisController;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/spawntime.csv');
	}

	/** A link to a window with every place the mob spawns at */
	public function getLocationsLink(Spawntime $spawntime): InlineContent {
		$title = 'locations (' . $spawntime->coordinates->count() . ')';
		$window = B::window($title);
		foreach ($spawntime->coordinates as $row) {
			$window->add($this->whereisController->renderNpc($row));
		}
		return $window->link($title);
	}

	/** List all spawn times */
	#[NCA\HandlesCommand('spawntime')]
	public function spawntimeListCommand(CmdContext $context): void {
		$spawnTimes = $this->db->table(Spawntime::getTable())->asObj(Spawntime::class);
		if ($spawnTimes->isEmpty()) {
			$context->reply(B::text('There are currently no spawntimes in the database.'));
			return;
		}
		$window = B::window('All known spawntimes')->add($this->spawntimesToList($spawnTimes));
		$context->reply($window->asDocument());
	}

	/** Search for spawn times */
	#[NCA\HandlesCommand('spawntime')]
	public function spawntimeSearchCommand(CmdContext $context, string $search): void {
		$tokens = explode(' ', $search);
		$query = $this->db->table(Spawntime::getTable());
		$this->db->addWhereFromParams($query, $tokens, 'mob');
		$this->db->addWhereFromParams($query, $tokens, 'placeholder', 'or');
		$this->db->addWhereFromParams($query, $tokens, 'alias', 'or');
		$spawnTimes = $query->asObj(Spawntime::class);
		$count = $spawnTimes->count();
		if ($count === 0) {
			$context->reply(B::formatError('No spawntime matching <kbd>{search}</kbd>.', search: $search));
			return;
		}
		$list = $this->spawntimesToList($spawnTimes);
		if ($count === 1) {
			$msg = B::p($this->getMobLine($spawnTimes->firstOrFail(), true));
		} elseif ($count < 4) {
			$msg = B::document(B::format('Spawntimes matching <kbd>{search}</kbd>:', search: $search), $list);
		} else {
			$msg = B::window("Spawntimes for \"{$search}\" ({$count})")->add($list)->asDocument();
		}
		$context->reply($msg);
	}

	/**
	 * The spawn time as hours, minutes and seconds, without the units that are 0
	 *
	 * 9000 is "2h30m", 300 is "5m", 3605 is "1h05s"
	 */
	public static function spawnTime(int $seconds): string {
		$units = ['h' => intdiv($seconds, 3_600), 'm' => intdiv($seconds % 3_600, 60), 's' => $seconds % 60];
		$result = '';
		foreach ($units as $unit => $value) {
			if ($value > 0) {
				$result .= ($result === '' ? (string)$value : sprintf('%02d', $value)) . $unit;
			}
		}
		return $result === '' ? '0s' : $result;
	}

	/** Return the formatted entry for one mob */
	protected function getMobLine(Spawntime $row, bool $displayDirectly): InlineContent {
		$parts = [
			"{$row->mob}: ",
			B::orange(isset($row->spawntime) ? self::spawnTime($row->spawntime) : '<unknown>'),
		];

		/** @var list<string> */
		$flags = [];
		if ($row->can_skip_spawn) {
			$flags []= 'can skip spawn';
		}
		if (isset($row->placeholder) && strlen($row->placeholder)) {
			$flags []= 'placeholder: ' . $row->placeholder;
		}
		if (count($flags)) {
			$parts []= B::text(' (', B::strong(implode(', ', $flags)), ')');
		}
		$numLocations = $row->coordinates->count();
		if ($displayDirectly === true && $numLocations > 0) {
			$parts []= B::text(' [', $this->getLocationsLink($row), ']');
		} elseif ($numLocations > 1) {
			$parts []= B::text(' [', B::cmd("whereis {$row->mob}", "locations ({$numLocations})"), ']');
		} elseif ($numLocations === 1) {
			$coords = $row->coordinates->firstOrFail();
			if ($coords->hasLocation()) {
				$parts []= B::text(' [', $coords->toWaypoint(), ']');
			}
		}
		return B::text(...$parts);
	}

	/** @param Collection<int,Spawntime> $spawnTimes */
	protected function spawntimesToList(Collection $spawnTimes): Content {
		$mobs = $this->whereisController->getAll();
		$spawnTimes->each(static function (Spawntime $spawn) use ($mobs): void {
			$spawn->coordinates = $mobs->filter(
				static function (Whereis $row) use ($spawn): bool {
					return strncasecmp($row->name, $spawn->mob, strlen($spawn->mob)) === 0;
				}
			)->values();
		});
		$displayDirectly = $spawnTimes->count() < 4;
		$list = B::ul();
		foreach ($spawnTimes as $spawn) {
			$list->addItem($this->getMobLine($spawn, $displayDirectly));
		}
		return $list;
	}
}
