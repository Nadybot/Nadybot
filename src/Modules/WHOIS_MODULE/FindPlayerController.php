<?php declare(strict_types=1);

namespace Nadybot\Modules\WHOIS_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'findplayer',
		accessLevel: AccessLevel::Guest,
		description: 'Find a player by name',
	)
]
class FindPlayerController extends ModuleInstance {
	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	/** Find a player by name in the local database */
	#[NCA\HandlesCommand('findplayer')]
	public function findplayerCommand(CmdContext $context, string $search): void {
		$players = $this->playerManager->searchForPlayers(
			$search,
			$this->config->main->dimension
		);
		$count = $players->count();

		if ($count === 0) {
			$context->reply(B::formatError(
				'Could not find any players matching <kbd>{search}</kbd>.',
				search: $search,
			));
			return;
		}
		$rows = [];
		foreach ($players as $player) {
			$rows []= $this->playerManager->getInfo($player, false);
		}
		$window = B::window("Search results for \"{$search}\" ({$count})");
		$window->add(
			B::section('Results')->add(B::join($rows, B::br()))
		);
		$context->reply($window->asDocument());
	}
}
