<?php declare(strict_types=1);

namespace Nadybot\Modules\GUILD_MODULE;

use AO\Markup\Build as B;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	ModuleInstance,
	Modules\ALTS\AltsController,
	ParamClass\PDuration,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 * @author Mindrila (RK1)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'inactivemem',
		accessLevel: AccessLevel::Guild,
		description: 'Check for inactive members',
	)
]
class InactiveMemberController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AltsController $altsController;

	/** Show org members who have not logged on for a specified amount of time */
	#[NCA\HandlesCommand('inactivemem')]
	public function inactivememCommand(CmdContext $context, PDuration $duration): void {
		$time = $duration->toSecs();
		if ($time < 1) {
			$context->reply(B::error('You must enter a valid time parameter.'));
			return;
		}

		$duration = $time;
		$time = time() - $time;

		$members = $this->db->table(OrgMember::getTable())
			->where('mode', '!=', 'del')
			->orderByDesc('logged_off')
			->asObj(OrgMember::class)
			->map(function (OrgMember $member): RecentOrgMember {
				return new RecentOrgMember(
					main: $this->altsController->getMainOf($member->name),
					name: $member->name,
					mode: $member->mode,
					logged_off: $member->logged_off,
				);
			})
			->groupByString('main')
			->ksort();
		if (count($members) === 0) {
			$context->reply(B::text('There are no members in the org roster.'));
			return;
		}

		$numInactive = 0;
		$list = B::ul();

		foreach ($members as $mainName => $altsLink) {
			$alt = $altsLink->firstOrFail();

			if (($alt->logged_off??0) >= $time) {
				continue;
			}
			$alt->logged_off ??= 0;
			$numInactive++;
			$list->addItem(
				'[',
				B::cmd("alts {$alt->main}", 'alts'),
				"] {$alt->main}: ",
				$alt->logged_off
					? B::text("Last seen on [{$alt->name}] on ", B::datetime($alt->logged_off))
					: 'Never seen',
			);
		}
		$window = B::window("{$numInactive} Inactive Org Members")->add(
			B::p(
				'Org members who have not logged off since ',
				B::strong(B::duration($duration)),
				' ago.',
			),
			B::section('Inactive org members', $list),
		);
		$context->reply($window->asDocument());
	}
}
