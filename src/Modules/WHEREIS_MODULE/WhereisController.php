<?php declare(strict_types=1);

namespace Nadybot\Modules\WHEREIS_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Markup\Builder\SectionBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * @author Jaqueme
 * Database adapted from one originally compiled by Malosar for BeBot
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'whereis',
		accessLevel: AccessLevel::Guest,
		description: 'Shows where places and NPCs are',
	)
]
class WhereisController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/whereis.csv');
	}

	/** @return Collection<int,Whereis> */
	public function getByName(string ...$name): Collection {
		return $this->db->table(Whereis::getTable())
			->whereIn('name', $name)
			->asObj(Whereis::class);
	}

	/** @return Collection<int,Whereis> */
	public function getAll(): Collection {
		return $this->db->table(Whereis::getTable())->asObj(Whereis::class);
	}

	/** Show the location of NPCs or places */
	#[NCA\HandlesCommand('whereis')]
	#[NCA\Help\Example('whereis elmer ragg')]
	#[NCA\Help\Example('whereis prisoner')]
	#[NCA\Help\Example('whereis 12m')]
	public function whereisCommand(CmdContext $context, string $search): void {
		$search = strtolower($search);
		$words = explode(' ', $search);
		$query = $this->db->table(Whereis::getTable());
		$this->db->addWhereFromParams($query, $words, 'name');
		$this->db->addWhereFromParams($query, $words, 'keywords', 'or');

		$sections = $query->asObj(Whereis::class)->map($this->renderNpc(...))->toList();
		$count = count($sections);
		if ($count === 0) {
			$context->reply(B::error('There were no matches for your search.'));
			return;
		}
		$window = B::window("Matches for \"{$search}\" ({$count})");
		foreach ($sections as $i => $section) {
			if ($i > 0) {
				$window->add(B::pagebreak());
			}
			$window->add($section);
		}
		$context->reply($window->asDocument());
	}

	/** Where a place or NPC is, which can have links to items */
	public function answer(Whereis $npc): InlineContent {
		return StoredText::display($this->markup, $npc->answer);
	}

	/** One place or NPC: its name as title, the answer and, if known, its waypoint */
	public function renderNpc(Whereis $npc): SectionBuilder {
		$answer = $this->answer($npc);
		if ($npc->hasLocation()) {
			$answer = B::text($answer, ' ', $npc->toWaypoint());
		}
		return B::section($npc->name, B::p($answer));
	}
}
