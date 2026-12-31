<?php declare(strict_types=1);

namespace Nadybot\Modules\DEV_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	ModuleInstance,
	Types\AccessLevel,
	Util,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'unixtime',
		accessLevel: AccessLevel::Guest,
		description: 'Show the date and time for a unix timestamp',
	)
]
class UnixtimeController extends ModuleInstance {
	/** Show the date and time for a unix time stamp */
	#[NCA\HandlesCommand('unixtime')]
	public function reloadinstanceAllCommand(CmdContext $context, int $time): void {
		$context->reply(B::text(
			$time,
			' is ',
			// Without $else, the time 0 counts as not set
			B::strong(B::datetime($time, else: Util::date($time))),
			'.',
		));
	}
}
