<?php declare(strict_types=1);

namespace Nadybot\Modules\SPIRITS_MODULE;

use AO\Markup\{Build as B, Content, Document};
use AO\Markup\Builder\LiBuilder;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Types\AccessLevel,
	Types\ImplantSlot,
};
use Nadybot\Core\Attributes\Parameter\{NoSpace, NonNumberStr, Regexp};
use Nadybot\Modules\{
	ITEMS_MODULE\AODBEntry,
};

/**
 * @author Tyrence (RK2)
 * Originally Written for Budabot By Jaqueme
 * Database Adapted From One Originally Compiled by Wolfbiter For BeBot
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'spirits',
		accessLevel: AccessLevel::Guest,
		description: 'Search for spirits',
	)
]
class SpiritsController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Setup]
	public function setup(): void {
		$this->db->loadCSVFile($this->moduleName, __DIR__ . '/spiritsdb.csv');
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits head 60-70')]
	public function spiritsSlotAndRangeCommand(
		CmdContext $context,
		ImplantSlot $slot,
		#[Regexp('\d+)(?:\s*-', example: '<param>ql range</param>')] int $lowQL,
		#[NoSpace, Regexp('\s*\d+', example: '')] int $highQL,
	): void {
		$this->spiritsRangeAndSlotCommand($context, $lowQL, $highQL, $slot);
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits 60-70 feet')]
	public function spiritsRangeAndSlotCommand(
		CmdContext $context,
		#[Regexp('\d+)(?:\s*-', example: '<param>ql range</param>')] int $lowQL,
		#[NoSpace, Regexp('\s*\d+', example: '')] int $highQL,
		ImplantSlot $slot,
	): void {
		$title = "{$slot->longName()} Spirits QL {$lowQL} to {$highQL}";
		if ($lowQL < 1 or $highQL > 300 or $lowQL >= $highQL) {
			$context->reply(B::error('Invalid QL range specified.'));
			return;
		}

		$data = $this->db->table(Spirit::getTable())
			->where('spot', ucfirst($slot->designSlotName()))
			->where('ql', '>=', $lowQL)
			->where('ql', '<=', $highQL)
			->orderBy('ql')
			->asObj(Spirit::class);
		if ($data->isEmpty()) {
			$context->reply(B::error("No {$slot->longName()} spirits found in ql {$lowQL} to {$highQL}."));
			return;
		}
		$context->reply($this->spiritsWindow($title, 'Spirits', $data));
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits grave feet')]
	public function spiritsCommandTypeAndSlot(
		CmdContext $context,
		#[NonNumberStr] string $name,
		ImplantSlot $slot
	): void {
		$this->spiritsCommandSlotAndType($context, $slot, $name);
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits feet grave')]
	public function spiritsCommandSlotAndType(
		CmdContext $context,
		ImplantSlot $slot,
		#[NonNumberStr] string $name
	): void {
		$name = ucwords(strtolower($name));
		$title = "Spirits Database for {$name} {$slot->longName()}";

		$data = $this->db->table(Spirit::getTable())
			->whereIlike('name', "%{$name}%")
			->where('spot', ucfirst($slot->designSlotName()))
			->orderBy('level')
			->asObj(Spirit::class);
		if ($data->isEmpty()) {
			$context->reply(B::formatError(
				'No {slot} implants found matching <kbd>{name}</kbd>.',
				slot: $slot->longName(),
				name: $name,
			));
			return;
		}
		$context->reply($this->spiritsWindow($title, "Spirits ({$data->count()})", $data));
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits 220')]
	public function spiritsQLCommand(CmdContext $context, int $ql): void {
		if ($ql < 1 or $ql > 300) {
			$context->reply(B::error('Invalid QL specified.'));
			return;
		}
		$title = "Spirits QL {$ql}";

		$data = $this->db->table(Spirit::getTable())
			->where('ql', $ql)
			->asObj(Spirit::class);
		if ($data->isEmpty()) {
			$context->reply(B::error("No spirits found in ql {$ql}."));
			return;
		}
		$context->reply($this->spiritsWindow($title, "Spirits ({$data->count()})", $data));
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits 210-230')]
	public function spiritsCommandQLRange(
		CmdContext $context,
		#[Regexp('\d+)(?:\s*-', example: '<param>ql range</param>')] int $lowQL,
		#[NoSpace, Regexp('\s*\d+', example: '')] int $highQL,
	): void {
		if ($lowQL < 1 or $highQL > 300 or $lowQL >= $highQL) {
			$context->reply(B::error('Invalid QL range specified.'));
			return;
		}
		$title = "Spirits QL {$lowQL} to {$highQL}";

		$data = $this->db->table(Spirit::getTable())
			->where('ql', '>=', $lowQL)
			->where('ql', '<=', $highQL)
			->orderBy('ql')
			->asObj(Spirit::class);
		if ($data->isEmpty()) {
			$context->reply(B::error("No spirits found in ql {$lowQL} to {$highQL}."));
			return;
		}
		$context->reply($this->spiritsWindow($title, "Spirits ({$data->count()})", $data));
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits chest 210')]
	public function spiritsTypeAndQlCommand(
		CmdContext $context,
		ImplantSlot $slot,
		int $ql,
	): void {
		$this->spiritsQlAndTypeCommand($context, $ql, $slot);
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits 210 chest')]
	public function spiritsQlAndTypeCommand(
		CmdContext $context,
		int $ql,
		ImplantSlot $slot,
	): void {
		$title = "{$slot->longName()} Spirits QL {$ql}";
		if ($ql < 1 or $ql > 300) {
			$context->reply(B::error('Invalid QL specified.'));
			return;
		}

		$data = $this->db->table(Spirit::getTable())
			->where('spot', ucfirst($slot->designSlotName()))
			->where('ql', $ql)
			->asObj(Spirit::class);
		if ($data->isEmpty()) {
			$context->reply(B::error("No {$slot->longName()} spirits found in ql {$ql}."));
			return;
		}
		$context->reply($this->spiritsWindow($title, "Spirits ({$data->count()})", $data));
	}

	/** Search for spirits by a variety of attributes */
	#[NCA\HandlesCommand('spirits')]
	#[NCA\Help\Example('spirits beta')]
	public function spiritsCommandSearch(
		CmdContext $context,
		#[NonNumberStr()] string $search
	): void {
		$name = ucwords(strtolower($search));
		$title = "Spirits Database for {$name}";
		$name = ImplantSlot::tryFromName($name)?->designSlotName() ?? $name;

		$data = $this->db->table(Spirit::getTable())
			->whereIlike('name', "%{$name}%")
			->orWhereIlike('spot', "%{$name}%")
			->orderBy('level')
			->asObj(Spirit::class);
		if ($data->isEmpty()) {
			$context->reply(B::formatError(
				'There were no matches found for <kbd>{search}</kbd>. '.
					'Try putting a comma between search values. {slots}',
				search: $search,
				slots: $this->getValidSlotTypes(),
			));
			return;
		}
		$context->reply($this->spiritsWindow($title, "Spirits ({$data->count()})", $data));
	}

	/**
	 * A popup with the spirits, opened by a link with $label
	 *
	 * @param iterable<Spirit> $spirits
	 */
	public function spiritsWindow(string $title, string $label, iterable $spirits): Document {
		return B::window($title)->add(...$this->formatSpiritOutput($spirits))->asDocument($label);
	}

	/**
	 * @param iterable<Spirit> $spirits
	 *
	 * @return list<Content>
	 */
	public function formatSpiritOutput(iterable $spirits): array {
		$list = B::ul();
		$found = false;
		foreach ($spirits as $spirit) {
			$dbSpirit = $this->db->table(AODBEntry::getTable())
				->where('lowid', $spirit->id)
				->union(
					$this->db->table(AODBEntry::getTable())
						->where('highid', $spirit->id)
				)->firstObj(AODBEntry::class);
			if ($dbSpirit) {
				$list->add(self::renderSpirit($spirit, $dbSpirit));
				$found = true;
			}
		}
		if (!$found) {
			return [B::p('No matches found.')];
		}
		return [$list];
	}

	/** A spirit with its icon, link and requirements */
	public static function renderSpirit(Spirit $spirit, AODBEntry $item): LiBuilder {
		return B::li(
			B::p(
				$item->iconImage(),
				' ',
				$item->itemLink($item->highql),
				B::br(),
				"Minimum Level={$spirit->level}, Slot={$spirit->spot->longName()}, ".
					"Agility/Sense Needed={$spirit->agility}",
			),
		);
	}

	public function getValidSlotTypes(): string {
		$output = 'Valid slots for spirits are: Head, Eye, Ear, Chest, Larm, '.
			'Rarm, Waist, Lwrist, Rwrist, Legs, Lhand, Rhand and Feet';

		return $output;
	}

	/** Check if a given aoid is a spirit */
	public function isSpirit(int $aoid): bool {
		return $this->db->table(Spirit::getTable())
			->where('id', $aoid)
			->exists();
	}
}
