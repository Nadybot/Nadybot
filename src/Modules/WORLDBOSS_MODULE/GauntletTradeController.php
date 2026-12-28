<?php declare(strict_types=1);

namespace Nadybot\Modules\WORLDBOSS_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Filesystem,
	Markup,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * @author Equi
 * @author Nadyita (RK5) <nadyita@hodorraid.org>
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'gautrade',
		accessLevel: AccessLevel::Guest,
		description: 'Gauntlet tradeskills',
	)
]
class GauntletTradeController extends ModuleInstance {
	#[NCA\Inject]
	private Filesystem $fs;

	#[NCA\Inject]
	private Markup $markup;

	/** Show the Bastion trade-skill process for a single piece */
	#[NCA\HandlesCommand('gautrade')]
	public function gautradeCommand(CmdContext $context): void {
		$info = $this->fs->read(__DIR__ . '/gautrade.html');
		$window = B::window('Gauntlet Tradeskills');
		$window->add($this->markup->importBbml($info));
		$context->reply($window->asDocument());
	}
}
