<?php declare(strict_types=1);

namespace Nadybot\Modules\ORGLIST_MODULE;

use AO\Markup\{
	Build as B,
	Builder\SectionBuilder,
	Document,
	InlineContent,
};
use AO\Utils;
use Nadybot\Core\{
	Attributes as NCA,
	BuddylistManager,
	CmdContext,
	DBSchema\Player,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\Guild,
	Modules\PLAYER_LOOKUP\GuildManager,
	Modules\PLAYER_LOOKUP\PlayerManager,
	Nadybot,
	Registry,
	Types\AccessLevel,
};
use Psr\Log\LoggerInterface;

/**
 * @author Tyrence (RK2)
 * @author Lucier (RK1)
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'orglist',
		accessLevel: AccessLevel::Member,
		description: 'Check an org roster',
	)
]
class OrglistController extends ModuleInstance {
	/** How many offline characters are shown on one line */
	private const int OFFLINE_PER_LINE = 50;

	/** Show offline org members by default */
	#[NCA\Setting\Boolean]
	public bool $orglistShowOffline = true;

	/** @var array<string,list<string>> */
	protected array $orgrankmap = [
		'Anarchism'  => ['Anarchist'],
		'Monarchy'   => ['Monarch',   'Counsil',      'Follower'],
		'Feudalism'  => ['Lord',      'Knight',       'Vassal',          'Peasant'],
		'Republic'   => ['President', 'Advisor',      'Veteran',         'Member',         'Applicant'],
		'Faction'    => ['Director',  'Board Member', 'Executive',       'Member',         'Applicant'],
		'Department' => ['President', 'General',      'Squad Commander', 'Unit Commander', 'Unit Leader', 'Unit Member', 'Applicant'],
	];

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	#[NCA\Inject]
	private GuildManager $guildManager;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private FindOrgController $findOrgController;

	/**
	 * Show who is online in an org / a player's org. Add 'all' to see offline
	 * characters as well
	 *
	 * You can use '%' as a wildcard in the org name
	 */
	#[NCA\HandlesCommand('orglist')]
	#[NCA\Help\Example('orglist Team Rainbow')]
	#[NCA\Help\Example('orglist Nadyita')]
	public function orglistCommand(
		CmdContext $context,
		#[NCA\Parameter\NonGreedy] string $search,
		#[NCA\Parameter\Str('all')] ?string $all,
	): void {
		if ($this->orglistShowOffline) {
			$all = 'all';
		}
		if (ctype_digit($search)) {
			$orgId = (int)$search;
		} else {
			if ($this->findOrgController->isAvailable() && !$this->findOrgController->isReady()) {
				$this->findOrgController->sendNotReadyError($context);
				return;
			}
			$orgs = $this->getOrgsMatchingSearch($search);
			$count = count($orgs);

			if ($count === 0) {
				$context->reply(B::formatError(
					'Could not find any orgs (or players in orgs) that match <kbd>{search}</kbd>.',
					search: $search,
				));
				return;
			} elseif ($count !== 1) {
				$context->reply(
					B::window("Org Search Results for '{$search}' ({$count})")
						->add($this->findOrgController->formatResults($orgs))
						->asDocument()
				);
				return;
			}
			$orgId = $orgs[0]->id;
		}

		$org = $this->guildManager->byId($orgId);
		if (!isset($org)) {
			$context->reply(B::error(
				"Error in getting the Org info. Either org does not exist or AO's server was too slow to respond."
			));
			return;
		}
		$context->reply(B::format(
			'Checking online-status of <strong>{count}</strong> members of {org}.',
			count: count($org->members),
			org: $org->orgside->styled($org->orgname),
		));
		$startTime = microtime(true);
		$onlineStates = $this->getOnlineStates($org);
		$lookupTime = microtime(true) - $startTime;
		$context->reply($this->renderOrglist($org, $onlineStates, $lookupTime, isset($all)));
	}

	/**
	 * Get a list of orgs that match the given search string.
	 * If $search is a character name, this character's org will be
	 * included as well.
	 *
	 * @return list<Organization>
	 */
	public function getOrgsMatchingSearch(string $search): array {
		$orgs = [];
		if ($this->findOrgController->isAvailable()) {
			$orgs = $this->findOrgController->lookupOrg($search);
		}
		if (count($orgs) === 1 && strcasecmp($orgs[0]->name, $search) === 0) {
			return $orgs;
		}
		// check if search is a character and add character's org to org list if it's not already in the list
		$name = Utils::normalizeCharacter($search);
		$whois = $this->playerManager->byName($name);
		if ($whois === null || $whois->guild_id === 0 || $whois->guild_id === null) {
			return $orgs;
		}
		foreach ($orgs as $org) {
			if ($org->id === $whois->guild_id) {
				return $orgs;
			}
		}

		$obj = $this->findOrgController->getByID($whois->guild_id);
		if (isset($obj)) {
			$orgs []= $obj;
		}
		return $orgs;
	}

	/**
	 * Check the online status of all org members and return them in an array,
	 * keyed by the character name
	 *
	 * @return array<string,bool>
	 */
	public function getOnlineStates(Guild $org): array {
		$orglist = new OrglistJob(org: $org, logger: $this->logger);
		Registry::injectDependencies($orglist);
		return $orglist->run();
	}

	/** Get the number of currently unused buddylist slots */
	public function getFreeBuddylistSlots(): int {
		return $this->chatBot->getBuddyListSize() - $this->buddylistManager->getSize();
	}

	/**
	 * Render the given org and list of online chars into a window
	 *
	 * @param array<string,bool> $onlineStates
	 * @param float              $lookupTime   How many seconds it took to get the online states
	 */
	public function renderOrglist(Guild $org, array $onlineStates, float $lookupTime, bool $renderOffline): Document {
		$orgRankNames = $org->governing_form->getOrgRanks();

		$totalOnline = count(array_filter($onlineStates, static fn (bool $online): bool => $online));
		$totalCount = count($org->members);

		/** @var array<int,RankGroup> */
		$rankGroups = [];
		foreach ($org->members as $member) {
			if (!isset($member->guild_rank_id)) {
				continue;
			}
			$rankGroups[$member->guild_rank_id] ??= new RankGroup();
			$rankGroups[$member->guild_rank_id]->total++;
			if ($onlineStates[$member->name] ?? false) {
				$rankGroups[$member->guild_rank_id]->online []= $member;
			} else {
				if ($renderOffline) {
					$rankGroups[$member->guild_rank_id]->offline []= $member;
				}
			}
		}

		$window = B::window("Orglist for '{$org->orgname}' ({$totalOnline} / {$totalCount})");
		foreach ($orgRankNames as $rankId => $rankName) {
			if (isset($rankGroups[$rankId])) {
				$window->add(B::pagebreak(), $this->renderOrglistRankGroup($rankName, $rankGroups[$rankId]));
			}
		}
		return $window
			->add(B::footer('Lookup took ' . round($lookupTime, 1) . ' seconds.'))
			->asDocument();
	}

	/** Render the online/offline list for a single rank */
	private function renderOrglistRankGroup(string $rankName, RankGroup $rankGroup): SectionBuilder {
		$sortFunc = static fn (Player $p1, Player $p2): int => strcmp($p1->name, $p2->name);
		usort($rankGroup->online, $sortFunc);
		usort($rankGroup->offline, $sortFunc);
		$lines = array_map($this->renderOnlineMember(...), $rankGroup->online);
		// Pages can only be split between lines, so the offline characters must not all be on one
		$chunks = array_chunk(array_column($rankGroup->offline, 'name'), self::OFFLINE_PER_LINE);
		foreach ($chunks as $i => $names) {
			$suffix = ($i === count($chunks) - 1) ? '' : ',';
			$lines []= B::color('#555555', implode(',', $names) . $suffix);
		}
		if (count($lines) === 0) {
			$lines []= B::text('<none>');
		}
		return B::section(
			"{$rankName} (" . count($rankGroup->online) . "/{$rankGroup->total})",
			B::p(B::join($lines, B::br())),
		);
	}

	/** Render a single, online player */
	private function renderOnlineMember(Player $member): InlineContent {
		$details = [];
		if (isset($member->level)) {
			$details []= B::text(
				'Level ',
				B::strong($member->level),
				((int)$member->ai_level > 0) ? B::green("/{$member->ai_level}") : null,
			);
		}
		$details []= B::text(
			"{$member->gender} {$member->breed}",
			isset($member->profession) ? B::text(' ', B::strong($member->profession->value)) : null,
		);
		return B::text(B::strong($member->name), ' (', B::join($details, ', '), ')');
	}
}
