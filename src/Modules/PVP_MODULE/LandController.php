<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE;

use function Amp\delay;

use AO\Markup\{Build as B, Content};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	Config\BotConfig,
	ModuleInstance,
	ParamClass\PTowerSite,
	Types\AccessLevel,
	Types\Dimension,
	Types\Playfield
};

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: LandController::LC_CMD,
		alias: 'lc',
		description: 'Perform Notum Wars commands',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: 'nw wait',
		description: 'Wait for the Tower-API to be isnitialized',
		accessLevel: AccessLevel::Admin,
	)
]
class LandController extends ModuleInstance {
	public const string LC_CMD = 'nw lc';

	#[NCA\Inject]
	private NotumWarsController $nwCtrl;

	#[NCA\Inject]
	private BotConfig $config;

	/** Wait for the Tower-API to be available */
	#[NCA\HandlesCommand('nw wait')]
	public function waitForTowerAPI(
		CmdContext $context,
		#[Str('wait')] string $action,
		?int $maxWait,
	): void {
		$dimension = $this->config->main->dimension;
		if (!$this->nwCtrl->supportsTowerAPI($dimension)) {
			$context->reply(B::error('There is no Tower-API for ' . Dimension::nameOf($dimension) . ' yet.'));
			return;
		}
		$maxWait ??= 60;
		$start = time();
		while (!count($this->nwCtrl->state)) {
			if (time() - $start > $maxWait) {
				$context->reply(B::error("The Tower-API is still not ready after {$maxWait}s"));
				return;
			}
			delay(0.1);
		}
		$context->reply(B::text('The Tower-API is now ready to be used.'));
	}

	/** List all playfields with tower sites */
	#[NCA\HandlesCommand(self::LC_CMD)]
	public function listNWPlayfields(
		CmdContext $context,
		#[Str('lc')] string $action,
	): void {
		if (!$this->isTowerAPIReady($context)) {
			return;
		}
		$lines = [];
		foreach ($this->nwCtrl->state as $pfId => $pfState) {
			$lines[$pfState->longName] = B::text(
				B::cmd("nw lc {$pfState->shortName}", $pfState->longName),
				' ',
				B::strong("({$pfState->shortName})"),
			);
		}
		ksort($lines);
		$list = B::ul();
		foreach ($lines as $line) {
			$list->addItem($line);
		}
		$context->reply(
			B::window('Land Control Index')
				->add(B::section('Playfields with notum fields', $list))
				->asDocument()
		);
	}

	/** Show the status of all tower sites in a playfield */
	#[NCA\HandlesCommand(self::LC_CMD)]
	public function listTowerSites(
		CmdContext $context,
		#[Str('lc')] string $action,
		Playfield $playfield,
	): void {
		if (!$this->isTowerAPIReady($context)) {
			return;
		}
		$sites = $this->nwCtrl->state[$playfield->value] ?? null;
		if (!isset($sites)) {
			$context->reply(B::formatError('No tower sites found on <strong>{playfield}</strong>.', playfield: $playfield->long()));
			return;
		}
		$blocks = array_map(
			fn (FeedMessage\SiteUpdate $site): Content => $this->nwCtrl->renderSite($site),
			$sites->sorted()
		);
		$context->reply(B::window("All bases in {$playfield->long()}")->add(...$blocks)->asDocument());
	}

	/** Show the status of a single tower site */
	#[NCA\HandlesCommand(self::LC_CMD)]
	public function showTowerSite(
		CmdContext $context,
		#[Str('lc')] string $action,
		PTowerSite $site,
	): void {
		if (!$this->isTowerAPIReady($context)) {
			return;
		}
		$siteInfo = $this->nwCtrl->state[$site->pf->value][$site->site] ?? null;
		if (!isset($siteInfo)) {
			$context->reply(B::formatError('No tower sites <strong>{site}</strong> found.', site: "{$site->pf->short()} {$site->site}"));
			return;
		}
		$context->reply(
			B::window("{$site->pf->short()} {$site->site} ({$siteInfo->name})")
				->add($this->nwCtrl->renderSite($siteInfo))
				->asDocument()
		);
	}

	/** Check if the Tower-API can be used, and if not, tell the user why */
	private function isTowerAPIReady(CmdContext $context): bool {
		$dimension = $this->config->main->dimension;
		if (!$this->nwCtrl->supportsTowerAPI($dimension)) {
			$context->reply(B::error('There is no Tower-API for ' . Dimension::nameOf($dimension) . ' yet.'));
			return false;
		}
		if (!count($this->nwCtrl->state)) {
			$context->reply(B::error('The Tower-API is still initializing.'));
			return false;
		}
		return true;
	}
}
