<?php declare(strict_types=1);

namespace Nadybot\Modules\WHOIS_MODULE;

use AO\Markup\{Build as B, Content, Document};
use AO\Markup\Node\Align;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\Directory\DirectoryFeature,
	Modules\PLAYER_LOOKUP\Directory\DirectoryRegistry,
	Modules\PLAYER_LOOKUP\PlayerHistory,
	Modules\PLAYER_LOOKUP\PlayerHistoryManager,
	ParamClass\PCharacter,
	Types\AccessLevel,
	Types\Dimension,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'history',
		accessLevel: AccessLevel::Guest,
		description: 'Show history of a player',
	)
]
class PlayerHistoryController extends ModuleInstance {
	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private PlayerHistoryManager $playerHistoryManager;

	#[NCA\Inject]
	private DirectoryRegistry $directoryRegistry;

	/**
	 * Show the history of a player on this dimension or &lt;dimension&gt;
	 *
	 * Valid dimensions are 1 (Atlantean), 2 (Rimor), 5 (Rubi-Ka), and 6 (RK19)
	 */
	#[NCA\HandlesCommand('history')]
	public function playerHistoryCommand(CmdContext $context, PCharacter $char, ?int $dimension): void {
		$name = $char();
		$dimension ??= $this->config->main->dimension;

		if (!$this->directoryRegistry->supports(DirectoryFeature::History, $dimension)) {
			$context->reply(B::format(
				'There is no character history for {dimension}.',
				dimension: Dimension::nameOf($dimension),
			));
			return;
		}
		$history = $this->playerHistoryManager->lookup($name, $dimension);
		$msg = $this->renderPlayerHistory($history, $name, $dimension);
		$context->reply($msg);
	}

	private function renderPlayerHistory(?PlayerHistory $history, string $name, int $dimension): Content|Document {
		if ($history === null) {
			return B::format(
				'Could not get history of {name} on {dimension}.',
				name: $name,
				dimension: Dimension::nameOf($dimension),
			);
		}
		$table = B::table(border: true)->addHeaderRow(
			'Date',
			B::th('Level', align: Align::Right),
			B::th('AI', align: Align::Right),
			'Faction',
			'Breed',
			'Guild (rank)',
		);
		foreach ($history->data as $entry) {
			$date = B::date($entry->last_changed);

			if ($entry->deleted) {
				$table->addRow($date, B::td(B::red('DELETED'), colspan: 5));
				continue;
			}
			if (!isset($entry->guild_name) || $entry->guild_name === '') {
				$guild = 'Not in a guild';
			} elseif (isset($entry->guild_rank_name) && strlen($entry->guild_rank_name)) {
				$guild = B::text($entry->guild_name, ' (', B::strong($entry->guild_rank_name), ')');
			} else {
				$guild = $entry->guild_name;
			}
			$table->addRow(
				$date,
				B::td(B::strong($entry->level), align: Align::Right),
				B::td(B::green($entry->defender_rank), align: Align::Right),
				B::style($entry->faction->lower(), $entry->faction->value),
				$entry->breed,
				$guild,
			);
		}
		return B::window("History of {$name} for " . Dimension::nameOf($dimension))
			->add($table, B::footer('History provided by Auno.org, Chrisax, and Athen Paladins'))
			->asDocument();
	}
}
