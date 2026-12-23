<?php declare(strict_types=1);

namespace Nadybot\Modules\DISC_MODULE;

use AO\Markup\{Build as B, Document};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	ParamClass\PItem,
	Types\AccessLevel,
};
use Nadybot\Modules\NANO_MODULE\Nano;
use Nadybot\Modules\RECIPE_MODULE\DiscRecipeController;

/**
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\HasMigrations,
	NCA\DefineCommand(
		command: 'disc',
		accessLevel: AccessLevel::Guest,
		description: 'Show which nano a disc will turn into',
	)
]
class DiscController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private DiscRecipeController $discRecipeController;

	#[NCA\Setup]
	public function setup(): void {
		// load database tables from .sql-files
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/discs.csv');
	}

	/**
	 * Get the instruction disc from its name and return an array with results
	 *
	 * @return list<Disc> An array of database entries that matched
	 */
	public function getDiscsByName(string $discName): array {
		$query = $this->db->table(Disc::getTable());
		$this->db->addWhereFromParams($query, explode(' ', $discName), 'disc_name');
		return $query->asObjArr(Disc::class);
	}

	/** Get the instruction disc from its id and return the result or null */
	public function getDiscById(int $discId): ?Disc {
		return $this->db->table(Disc::getTable())
			->where('disc_id', $discId)
			->firstObj(Disc::class);
	}

	/** Show what nano a disc will turn into */
	#[NCA\HandlesCommand('disc')]
	#[NCA\Help\Example('disc <a href=itemref://163410/163410/139>Instruction Disc (Tranquility of the Vale)</a>')]
	public function discByItemCommand(CmdContext $context, PItem $item): void {
		$disc = $this->getDiscById($item->lowID);
		if (!isset($disc)) {
			$context->reply(B::formatError(
				'Either {disc} is not an instruction disc, or it cannot be turned into a nano anymore.',
				disc: $item->itemLink(),
			));
			return;
		}
		$this->discCommand($context, $disc);
	}

	/** Show what nano a disc will turn into */
	#[NCA\HandlesCommand('disc')]
	#[NCA\Help\Example('disc tranquility vale')]
	public function discByNameCommand(CmdContext $context, string $search): void {
		// If only a name was given, lookup the disc's ID
		$discs = $this->getDiscsByName($search);
		// Not found? Cannot be made into a nano anymore or simply mistyped
		if (!count($discs)) {
			$context->reply(B::formatError(
				'Either <kbd>{search}</kbd> was mistyped or it cannot be turned into a nano anymore.',
				search: $search,
			));
			return;
		}
		// If there are multiple matches, present a list of discs to choose from
		if (count($discs) > 1) {
			$context->reply($this->getDiscChoiceDialogue($discs));
			return;
		}
		// Only one found, so pick this one
		$disc = $discs[0];
		$this->discCommand($context, $disc);
	}

	public function discCommand(CmdContext $context, Disc $disc): void {
		$nanoDetails = $this->getNanoDetails($disc);
		if (!isset($nanoDetails)) {
			$context->reply(B::formatError(
				'Cannot find the nano details for {disc}.',
				disc: $disc->disc_name,
			));
			return;
		}
		$window = $this->discRecipeController->window($disc, $context->char->name);
		$format = '{disc} will turn into {crystal} ({profs}, {nanoline}, <strong>{location}</strong>)'
			. (isset($window) ? ' [{recipe}]' : '.');
		$args = [
			'disc' => $disc->itemLink(),
			'crystal' => $disc->crystalLink(),
			'profs' => implode(', ', explode(':', $nanoDetails->professions)),
			'nanoline' => $nanoDetails->nanoline_name,
			'location' => $nanoDetails->location,
		];
		if (isset($window)) {
			$args['recipe'] = $window->link('recipe');
		}
		if (strlen($disc->comment ?? '')) {
			$format .= ' <red>{comment}!</red>';
			$args['comment'] = $disc->comment;
		}
		$context->reply(B::format($format, ...$args));
	}

	/** Get additional information about the nano of a disc */
	public function getNanoDetails(Disc $disc): ?NanoDetails {
		return $this->db->table(Nano::getTable())
			->where('crystal_id', $disc->crystal_id)
			->select(['location', 'professions', 'strain AS nanoline_name'])
			->firstObj(NanoDetails::class);
	}

	/**
	 * Generate a choice dialogue if multiple discs match the search criteria
	 *
	 * @param iterable<Disc> $discs   The discs that matched the search
	 * @param string         $command The command each choice runs with the name of the disc
	 */
	public function getDiscChoiceDialogue(iterable $discs, string $command='disc'): Document {
		$window = B::window('Multiple matches, please choose one');
		$first = true;
		$count = 0;
		foreach ($discs as $disc) {
			if (!$first) {
				$window->add(B::pagebreak());
			}
			$window->add(B::p(B::cmd("{$command} {$disc->disc_name}", $disc->disc_name)));
			$first = false;
			$count++;
		}
		return B::document(
			B::text('Found '),
			$window->link("{$count} matches matching your search"),
			'.',
		);
	}
}
