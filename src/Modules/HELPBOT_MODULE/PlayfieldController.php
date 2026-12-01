<?php declare(strict_types=1);

namespace Nadybot\Modules\HELPBOT_MODULE;

use AO\Markup\{Build as B, Document};
use AO\Markup\Node\Align;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	Safe,
	Types\AccessLevel,
	Types\Playfield as CorePlayfield,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Playfields'),
	NCA\DefineCommand(
		command: 'playfields',
		accessLevel: AccessLevel::Guest,
		description: 'Show playfield ids, long names, and short names',
		alias: 'playfield'
	),
	NCA\DefineCommand(
		command: 'waypoint',
		accessLevel: AccessLevel::Guest,
		description: 'Create a waypoint link',
	)
]
class PlayfieldController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/playfields.csv');
	}

	/** Show a list of playfields, including their id, short name, and long name */
	#[NCA\HandlesCommand('playfields')]
	public function playfieldListCommand(CmdContext $context): void {
		$table = B::table()->addHeaderRow(B::th('Id', align: Align::Right), 'Long name', 'Short name');
		foreach ($this->db->table(Playfield::getTable())->orderBy('long_name')->asObj(Playfield::class) as $row) {
			$table->addRow(B::strong((string)$row->id), $row->long_name, $row->short_name);
		}

		$context->reply(B::window('Playfields')->add($table)->asDocument());
	}

	/** Search for a playfields by its short or long name */
	#[NCA\HandlesCommand('playfields')]
	public function playfieldShowCommand(CmdContext $context, string $search): void {
		$search = strtolower($search);
		$query = $this->db->table(Playfield::getTable());
		$this->db->addWhereFromParams($query, explode(' ', $search), 'long_name');
		$this->db->addWhereFromParams($query, explode(' ', $search), 'short_name', 'or');

		$data = $query->asObjArr(Playfield::class);

		$count = count($data);

		if ($count > 1) {
			$table = B::table()->addHeaderRow('Id', 'Long name');
			foreach ($data as $row) {
				$table->addRow((string)$row->id, $row->long_name);
			}
			$msg = B::window("Playfields ({$count})")
				->add(B::format(
					'Result of Playfield Search for <kbd>{search}</kbd>',
					search: $search,
				), $table)
				->asDocument();
		} elseif ($count === 1) {
			$row = $data[0];
			$msg = B::document('[', B::strong((string)$row->id), '] ', $row->long_name);
		} else {
			$msg = B::format('There were no matches for your search.');
		}
		$context->reply($msg);
	}

	/** Create a waypoint link in the chat */
	#[NCA\HandlesCommand('waypoint')]
	#[NCA\Help\Example('<symbol>waypoint Pos: 17.5, 28.1, 100.2, Area: Perpetual Wastelands')]
	public function waypoint1Command(
		CmdContext $context,
		#[NCA\Parameter\Str('Pos:')] string $action,
		string $posString
	): void {
		if (!count($args = Safe::pregMatch('/^([0-9\\.]+), ([0-9\\.]+), ([0-9\\.]+), Area: ([a-zA-Z ]+)$/i', $posString))) {
			$context->reply(B::error(B::format('Wrong waypoint format.')));
			return;
		}
		// Pos: ([0-9\\.]+), ([0-9\\.]+), ([0-9\\.]+), Area: (.+)
		$xCoords = $args[1];
		$yCoords = $args[2];

		$playfieldName = $args[4];

		$playfield = CorePlayfield::tryFromName($playfieldName);
		if ($playfield === null) {
			$context->reply(B::error(B::format(
				'Could not find playfield <kbd>{playfield}</kbd>.',
				playfield: $playfieldName,
			)));
			return;
		}
		$context->reply($this->processWaypointCommand($xCoords, $yCoords, $playfield->short(), $playfield->value));
	}

	/** Create a waypoint link in the chat */
	#[NCA\HandlesCommand('waypoint')]
	#[NCA\Help\Example('<symbol>waypoint 17 28 100 PW')]
	#[NCA\Help\Example('<symbol>waypoint (10.9 30.0 y 20.1 550)')]
	public function waypoint2Command(CmdContext $context, string $pasteFromF9): void {
		$playfieldId = null;
		$playfieldName = null;
		if (count($args = Safe::pregMatch("/^\(?([0-9.]+) ([0-9.]+) y ([0-9.]+) ([0-9]+)\)?$/i", $pasteFromF9))) {
			$xCoords = $args[1];
			$yCoords = $args[2];
			$playfieldId = (int)$args[4];
		} elseif (count($args = Safe::pregMatch('/^([0-9.]+)([x,. ]+)([0-9.]+)([x,. ]+)([0-9]+)$/i', $pasteFromF9))) {
			$xCoords = $args[1];
			$yCoords = $args[3];
			$playfieldId = (int)$args[5];
		} elseif (count($args = Safe::pregMatch('/^([0-9\\.]+)([x,. ]+)([0-9\\.]+)([x,. ]+)(.+)$/i', $pasteFromF9))) {
			$xCoords = $args[1];
			$yCoords = $args[3];
			$playfieldName = $args[5];
		} else {
			$context->reply(B::error(B::format('Wrong waypoint format.')));
			return;
		}

		if (isset($playfieldId)) {
			$playfieldName = (string)$playfieldId;

			$playfield = CorePlayfield::tryFrom($playfieldId);
			if (isset($playfield)) {
				$playfieldName = $playfield->short();
			}
		// @phpstan-ignore isset.variable
		} elseif (isset($playfieldName)) {
			$playfield = CorePlayfield::tryFromName($playfieldName);
			if (!isset($playfield)) {
				$context->reply(B::error(B::format(
					'Unknown playfield <kbd>{playfield}</kbd>',
					playfield: $playfieldName,
				)));
				return;
			}
			$playfieldId = $playfield->value;
			$playfieldName = $playfield->short();
		} else {
			$context->reply(B::error(B::format('Wrong waypoint format.')));
			return;
		}

		$reply = $this->processWaypointCommand($xCoords, $yCoords, $playfieldName, $playfieldId);
		$context->reply($reply);
	}

	/** @return Collection<int,Playfield> */
	public function searchPlayfieldsByName(string $playfieldName): Collection {
		return $this->db->table(Playfield::getTable())
			->whereIlike('long_name', $playfieldName)
			->orWhereIlike('short_name', $playfieldName)
			->asObj(Playfield::class);
	}

	private function processWaypointCommand(string $xCoords, string $yCoords, string $playfieldName, int $playfieldId): Document {
		return B::window("waypoint: {$xCoords}x{$yCoords} {$playfieldName}")
			->add(B::text(
				'Click here to use waypoint: ',
				B::client(
					"/waypoint {$xCoords} {$yCoords} {$playfieldId}",
					"waypoint: {$xCoords}x{$yCoords} {$playfieldName}",
				),
			))
			->asDocument();
	}
}
