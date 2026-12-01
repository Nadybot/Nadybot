<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	Safe,
	Text,
	Types\AccessLevel,
	Types\ImplantSlot,
};
use Nadybot\Modules\ITEMS_MODULE\ItemsController;

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Pocketboss'),
	NCA\DefineCommand(
		command: 'pocketboss',
		accessLevel: AccessLevel::Guest,
		description: 'Shows what symbiants a pocketboss drops',
		alias: 'pb'
	),
	NCA\DefineCommand(
		command: 'symbiant',
		accessLevel: AccessLevel::Guest,
		description: 'Shows which pocketbosses drop a symbiant',
		alias: 'symb'
	)
]
class PocketbossController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private ItemsController $itemsController;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/pocketboss.csv');
	}

	/** Show a list of Symbiants that a Pocketboss drops */
	#[NCA\HandlesCommand('pocketboss')]
	public function pocketbossCommand(CmdContext $context, string $search): void {
		$data = $this->pbSearchResults($search);
		$numrows = count($data);
		$blob = '';
		if ($numrows === 0) {
			$msg = 'Could not find any pocket bosses that matched your search criteria.';
		} elseif ($numrows === 1) {
			$name = $data[0]->pb;
			$blob .= $this->singlePbBlob($name);
			$msg = Text::makeBlob("Remains of {$name}", $blob);
		} else {
			$blob = '';
			foreach ($data as $row) {
				$pbLink = Text::makeChatcmd($row->pb, "/tell <myname> pocketboss {$row->pb}");
				$blob .= $pbLink . "\n";
			}
			$msg = Text::makeBlob("Search results for {$search} ({$numrows})", $blob);
		}
		$context->reply($msg);
	}

	public function singlePbBlob(string $name): string {
		$data = $this->db->table(Pocketboss::getTable())
			->where('pb', $name)
			->orderBy('ql')
			->asObj(Pocketboss::class);
		if ($data->isEmpty()) {
			return '';
		}
		$symbs = '';

		/** @var ?Pocketboss */
		$lastSymb = null;
		foreach ($data as $symb) {
			if ($symb->type === 'Special') {
				$name = $this->itemsController->findById($symb->itemid)?->getName() ?? 'Unknown';
			} elseif (in_array($symb->line, ['Alpha', 'Beta'], true)) {
				$name = "Xan {$symb->slot} Symbiant, {$symb->type} Unit {$symb->line}";
			} else {
				$name = "{$symb->line} {$symb->slot} Symbiant, {$symb->type} Unit Aban";
			}
			$symbs .= '<tab>* ' . Text::makeItem($symb->itemid, $symb->itemid, $symb->ql, $name);
			if ($symb->ql !== 1) {
				$symbs .= " ({$symb->ql})";
			}
			$symbs .= "\n";
			$lastSymb = $symb;
		}
		assert(isset($lastSymb));

		$blob = "<header2>Basic info<end>\n";
		$blob .= "<tab>Location: <highlight>{$lastSymb->pb_location}<end>";
		if ($lastSymb->bp_location !== $lastSymb->pb_location) {
			$blob .= ", <highlight>{$lastSymb->bp_location}<end>";
		}
		$blob .= "\n<tab>Found on: <highlight>{$lastSymb->bp_mob}<end>, Level <highlight>{$lastSymb->bp_lvl}<end>\n\n";
		$blob .= "<header2>Symbiants<end>\n".
			$symbs;

		return $blob;
	}

	/** @return list<Pocketboss> */
	public function pbSearchResults(string $search): array {
		if ($search === 'tnh') {
			$search = 'The Night Heart';
		}
		$row = $this->db->table(Pocketboss::getTable())
			->whereIlike('pb', $search)
			->orderBy('pb')
			->firstObj(Pocketboss::class);
		if ($row !== null) {
			return [$row];
		}

		$query = $this->db->table(Pocketboss::getTable())
			->orderBy('pb');
		$tmp = explode(' ', $search);
		$this->db->addWhereFromParams($query, $tmp, 'pb');

		return $query->asObj(Pocketboss::class)
			->groupByString('pb')
			->map(
				/** @param Collection<int,Pocketboss> $col */
				static fn (Collection $col, string $pb): Pocketboss => $col->firstOrFail()
			)
			->values()
			->toList();
	}

	/**
	 * Show a list of symbiants and which pocketboss drops it
	 *
	 * The arguments are either a slot name (rhand), a type (artillery) or a line (living).
	 * You can use 1, 2 or 3 of these arguments or their abbreviations in any order to search.
	 */
	#[NCA\HandlesCommand('symbiant')]
	#[NCA\Help\Example('symbiant brain alpha arti')]
	#[NCA\Help\Example('symbiant alpha rhand')]
	#[NCA\Help\Example('symbiant inf')]
	#[NCA\Help\Example('symbiant inf living')]
	#[NCA\Help\Example('symbiant beta control')]
	#[NCA\Help\Epilogue(
		'<section title="Slot names"><ul>'.
		'<li>eye</li>'.
		'<li>head</li>'.
		'<li>ear</li>'.
		'<li>rarm</li>'.
		'<li>chest</li>'.
		'<li>larm</li>'.
		'<li>rwrist</li>'.
		'<li>waist</li>'.
		'<li>lwrist</li>'.
		'<li>rhand</li>'.
		'<li>legs</li>'.
		'<li>lhand</li>'.
		'<li>feet</li>'.
		'</ul></section>'.
		'<section title="Types"><ul>'.
		'<li>support</li>'.
		'<li>control</li>'.
		'<li>infantry</li>'.
		'<li>artillery</li>'.
		'<li>extermination</li>'.
		'</ul></section>'.
		'<section title="Lines"><ul>'.
		'<li>Alert</li>'.
		'<li>Cognizant</li>'.
		'<li>Vital</li>'.
		'<li>Excited</li>'.
		'<li>Effective</li>'.
		'<li>Vigorous</li>'.
		'<li>Persisting</li>'.
		'<li>Living</li>'.
		'<li>Growing</li>'.
		'<li>Enduring</li>'.
		'<li>Awakened</li>'.
		'<li>Active</li>'.
		'<li>Working</li>'.
		'<li>Surviving</li>'.
		'<li>Running</li>'.
		'<li>Residing</li>'.
		'<li>Prevailing</li>'.
		'<li>Operative</li>'.
		'<li>Breathing</li>'.
		'<li>Vibrating</li>'.
		'<li>Moving</li>'.
		'<li>Animated</li>'.
		'<li>Lulled</li>'.
		'<li>Sluggish</li>'.
		'<li>Sleeping</li>'.
		'<li>Neglectful</li>'.
		'<li>Lethargic</li>'.
		'</ul></section>'
	)]
	public function symbiantCommand(
		CmdContext $context,
		#[NCA\Parameter\WordStr] string $arg1,
		#[NCA\Parameter\WordStr] ?string $arg2,
		#[NCA\Parameter\WordStr] ?string $arg3
	): void {
		$args = $context->args;

		/** @var list<string> */
		$args = Safe::removeNull([$args[1], $args[2]??null, $args[3]??null]);
		$paramCount = count($args);

		$slot = '%';
		$symbtype = '%';
		$line = '%';

		$lines = $this->db->table(Pocketboss::getTable())->select('line')->distinct()
			->pluckStrings('line');

		$impDesignSlot = null;
		for ($i = 0; $i < $paramCount; $i++) {
			try {
				$impSlot = ImplantSlot::fromName($args[$i]);
				$impDesignSlot = $impSlot->designSlotName();
				$slot = $impSlot->longName();
				continue;
			} catch (\Throwable) {
			}
			// check if it's a line
			foreach ($lines as $l) {
				if (strtolower($l) === strtolower($args[$i])) {
					$line = $l;
					continue 2;
				}
			}

			try {
				$symbtype = SymbiantType::fromName($args[$i])->name;
				continue;
			} catch (\Throwable) {
			}

			// check if it's a line, but be less strict this time
			$matchingLines = $lines->filter(
				static function (string $line) use ($args, $i): bool {
					return strncasecmp($line, $args[$i], strlen($args[$i])) === 0;
				}
			);
			if (count($matchingLines) === 1) {
				$line = $matchingLines->firstOrFail();
				break;
			}
			$context->reply(
				"I cannot find any symbiant line, location or type '<highlight>{$args[$i]}<end>'."
			);
			return;
		}

		$query = $this->db->table(Pocketboss::getTable())
			->whereIlike('slot', $slot)
			->whereIlike('type', $symbtype)
			->whereIlike('line', $line)
			->orderByDesc('ql');
		$query->orderByRaw($query->grammar->wrap('line') . ' = ? desc')
			->addBinding('Alpha')
			->orderByRaw($query->grammar->wrap('line') . ' = ? desc')
			->addBinding('Beta')
			->orderBy('type');

		$data = $query->asObj(Pocketboss::class);
		$numrows = count($data);
		if ($numrows === 0) {
			$msg = 'Could not find any symbiants that matched your search criteria.';
			$context->reply($msg);
			return;
		}
		$implantDesignerLink = Text::makeChatcmd('implant designer', '/tell <myname> implantdesigner');
		$blob = "Click '[add]' to add symbiant to {$implantDesignerLink}.\n\n";

		/** @var Collection<int,Collection<int,Pocketboss>> */
		$groupedData = $data->groupByInt('itemid');

		/** @param Collection<int,Pocketboss> $rows */
		$blob = $groupedData->map(function (Collection $rows, int $itemid) use (&$impDesignSlot): string {
			/** @var Pocketboss */
			$symbiant = $rows->firstOrFail();
			if ($symbiant->type === 'Special') {
				$name = $this->itemsController->findById($symbiant->itemid)?->getName() ?? 'Unknown';
			} elseif (in_array($symbiant->line, ['Alpha', 'Beta'], true)) {
				$name = "Xan {$symbiant->slot} Symbiant, {$symbiant->type} Unit {$symbiant->line}";
			} else {
				$name = "{$symbiant->line} {$symbiant->slot} Symbiant, {$symbiant->type} Unit Aban";
			}
			$blob = '<pagebreak>' . Text::makeItem($symbiant->itemid, $symbiant->itemid, $symbiant->ql, $name);
			if ($symbiant->ql !== 1) {
				$blob .= " ({$symbiant->ql})";
			}
			if (isset($impDesignSlot)) {
				$impDesignerAddLink = Text::makeChatcmd('add', "/tell <myname> implantdesigner {$impDesignSlot} symb {$name}");
				$blob .= " [{$impDesignerAddLink}]";
			}
			$blob .= "\n";
			$blob .= 'Found on '.
				$rows->map(static function (Pocketboss $boss): string {
					return Text::makeChatcmd($boss->pb, "/tell <myname> pb {$boss->pb}");
				})->join(', ', ', and ');
			return $blob;
		})->join("\n\n");
		$msg = Text::makeBlob("Symbiant Search Results ({$numrows})", $blob);
		$context->reply($msg);
	}
}
