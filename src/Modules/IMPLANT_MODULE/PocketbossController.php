<?php declare(strict_types=1);

namespace Nadybot\Modules\IMPLANT_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	ModuleInstance,
	Safe,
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
		if ($numrows === 0) {
			$context->reply('Could not find any pocket bosses that matched your search criteria.');
			return;
		}
		if ($numrows === 1) {
			$name = $data[0]->pb;
			$context->reply(
				B::window("Remains of {$name}")
					->add(...$this->singlePbBlocks($name))
					->asDocument()
			);
			return;
		}
		$window = B::window("Search results for {$search} ({$numrows})")
			->add(B::ul()->add(
				...array_map(
					static fn (Pocketboss $row): mixed => B::li(
						B::cmd("pocketboss {$row->pb}", $row->pb)
					),
					$data
				)
			));
		$context->reply($window->asDocument());
	}

	/**
	 * The blocks of the "Remains of {$name}" window
	 *
	 * @return list<\AO\Markup\Content>
	 */
	public function singlePbBlocks(string $name): array {
		$data = $this->db->table(Pocketboss::getTable())
			->where('pb', $name)
			->orderBy('ql')
			->asObj(Pocketboss::class);
		if ($data->isEmpty()) {
			return [];
		}

		$symbiants = B::ul();
		foreach ($data as $symb) {
			$symbiants->addItem(B::text(
				B::item($symb->itemid, $symb->itemid, $symb->ql, $this->symbiantName($symb)),
				$symb->ql !== 1 ? " ({$symb->ql})" : ''
			));
		}

		/** @var ?Pocketboss $lastSymb */
		$lastSymb = $data->last();
		assert(isset($lastSymb));
		$location = B::text(B::strong($lastSymb->pb_location));
		if ($lastSymb->bp_location !== $lastSymb->pb_location) {
			$location->add(', ', B::strong($lastSymb->bp_location));
		}

		return [
			B::section('Basic info')->add(
				B::dl()
					->addField('Location', $location)
					->addField('Found on', B::text(
						B::strong($lastSymb->bp_mob),
						', Level ',
						B::strong($lastSymb->bp_lvl),
					))
			),
			B::section('Symbiants')->add($symbiants),
		];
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
			$context->reply(B::formatError(
				'I cannot find any symbiant line, location or type <kbd>{typed}</kbd>.',
				typed: $args[$i],
			));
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
			$context->reply('Could not find any symbiants that matched your search criteria.');
			return;
		}

		/** @var Collection<int,Collection<int,Pocketboss>> */
		$groupedData = $data->groupByInt('itemid');

		$window = B::window("Symbiant Search Results ({$numrows})")
			->add(B::p('Click [add] to add a symbiant to ', B::cmd('implantdesigner', 'implant designer'), '.'));
		foreach ($groupedData as $rows) {
			$symbiant = $rows->firstOrFail();
			$name = $this->symbiantName($symbiant);
			$addContent = [B::item($symbiant->itemid, $symbiant->itemid, $symbiant->ql, $name)];
			if (isset($impDesignSlot)) {
				$addContent []= ' ';
				$addContent []= B::cmd("implantdesigner {$impDesignSlot} symb {$name}", 'add');
			}
			if ($symbiant->ql !== 1) {
				$addContent = array_merge([" ({$symbiant->ql})"], $addContent);
			}
			$addContent []= B::br();
			$addContent []= 'Found on ';
			$addContent []= B::join($rows->map(
				static fn (Pocketboss $boss): mixed => B::cmd("pocketboss {$boss->pb}", $boss->pb)
			), last: ', and ');
			$window->add(
				B::pagebreak(),
				B::p(...$addContent)
			);
		}
		$context->reply($window->asDocument());
	}

	/** The display name of a symbiant item row */
	private function symbiantName(Pocketboss $symbiant): string {
		if ($symbiant->type === 'Special') {
			return $this->itemsController->findById($symbiant->itemid)?->getName() ?? 'Unknown';
		}
		if (in_array($symbiant->line, ['Alpha', 'Beta'], true)) {
			return "Xan {$symbiant->slot} Symbiant, {$symbiant->type} Unit {$symbiant->line}";
		}
		return "{$symbiant->line} {$symbiant->slot} Symbiant, {$symbiant->type} Unit Aban";
	}
}
