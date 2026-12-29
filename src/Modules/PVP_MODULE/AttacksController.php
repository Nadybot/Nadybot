<?php declare(strict_types=1);

namespace Nadybot\Modules\PVP_MODULE;

use AO\Markup\{Build as B, Content, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\NonGreedy,
	Attributes\Parameter\Str,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	DBSchema\Player,
	Events\OrgMsgChannelMsgEvent,
	Markup,
	MessageHub,
	ModuleInstance,
	ParamClass\PDuration,
	ParamClass\PTowerSite,
	QueryBuilder,
	Routing\Source,
	Safe,
	Text,
	Types\AccessLevel,
	Types\Faction,
	Types\Playfield,
	Util
};
use Nadybot\Core\Modules\PLAYER_LOOKUP\PlayerManager;
use Nadybot\Core\Types\TemplateFormat;
use Nadybot\Modules\{
	LEVEL_MODULE\LevelController,
	PVP_MODULE\Event\TowerAttackInfoEvent,
	PVP_MODULE\FeedMessage\SiteUpdate,
	PVP_MODULE\FeedMessage\TowerAttack,
	PVP_MODULE\FeedMessage\TowerOutcome
};
use Psr\Log\LoggerInterface;

use Throwable;

#[
	NCA\Instance,
	NCA\EmitsMessages('pvp', 'tower-hit-own'),
	NCA\EmitsMessages('pvp', 'tower-shield-own'),
	NCA\EmitsMessages('pvp', 'tower-attack'),
	NCA\EmitsMessages('pvp', 'tower-attack-own'),
	NCA\EmitsMessages('pvp', 'tower-outcome'),
	NCA\EmitsMessages('pvp', 'tower-outcome-own'),
	NCA\DefineCommand(
		command: AttacksController::CMD_ATTACKS,
		alias: 'attacks',
		description: 'Show the last Tower Attack messages',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: AttacksController::CMD_OUTCOMES,
		alias: 'outcomes',
		description: 'Show the last tower outcomes',
		accessLevel: AccessLevel::Guest,
	),
	NCA\DefineCommand(
		command: AttacksController::CMD_STATS,
		alias: 'towerstats',
		description: 'Show how many towers each faction has lost',
		accessLevel: AccessLevel::Guest,
	),
]
class AttacksController extends ModuleInstance {
	public const string CMD_ATTACKS = 'nw attacks';
	public const string CMD_OUTCOMES = 'nw victory';
	public const string CMD_STATS = 'nw stats';

	private const string ATT_FMT_NORMAL = '{?att-org:{c-att-org}}{!att-org:{c-att-name}} attacked {c-def-org} '.
		'{?att-org:- {c-att-name} }{?att-level:({c-att-level}/{c-att-ai-level},{?att-gender: {att-gender} {att-breed}} {c-att-profession}{?att-org-rank:, {att-org-rank}})}';
	private const string VICTORY_FMT_NORMAL = '{c-winning-org} won against {c-losing-org} in <strong>{pf-short} {site-id}</strong>';
	private const string ABANDONED_FMT_NORMAL = '{c-losing-org} abandoned <strong>{pf-short} {site-id}</strong>';

	/** Display format for tower attacks */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			self::ATT_FMT_NORMAL,
			'{?att-org:{c-att-org}}{!att-org:{c-att-name}} attacked {c-def-org}',
			'{?att-org:{c-att-org}}{!att-org:{c-att-name}} attacked {c-def-org} CT <strong>{site-ct-ql}</strong>',
		],
		exampleValues: [
			...TowerAttack::EXAMPLE_TOKENS,
			...SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,
		],
	)]
	public string $towerAttackFormat = self::ATT_FMT_NORMAL;

	/** Display format for tower victories */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			self::VICTORY_FMT_NORMAL,
		],
		exampleValues: [
			...TowerOutcome::EXAMPLE_TOKENS,
			...SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,
		],
		help: 'tower_victory_format.aoxml',
	)]
	public string $towerVictoryFormat = self::VICTORY_FMT_NORMAL;

	/** Display format for towers being abandoned */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			self::ABANDONED_FMT_NORMAL,
			'{c-losing-org} abandoned their field at <strong>{pf-short} {site-id}</strong>',
		],
		exampleValues: [
			...TowerOutcome::EXAMPLE_ABANDON_TOKENS,
			...SiteUpdate::EXAMPLE_TOKENS,
			...Playfield::EXAMPLE_TOKENS,
		],
		help: 'site_abandoned_format.aoxml',
	)]
	public string $siteAbandonedFormat = self::ABANDONED_FMT_NORMAL;

	/** Display format when one of our org's towers is being hit */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{att-whois} reduced the {tower-type} health to {tower-health}%'.
				' in {site-details}',
			'{att-whois} reduced the {tower-type} health to {tower-health}%'.
				'{?pf-id: in {pf-short}{?site-id: {site-id}}}',
			'{c-att-name} '.
				'reduced the <strong>{tower-type}</strong> health to '.
				'<strong>{tower-health}%</strong> '.
				'in {site-details}',
			'{c-att-name} '.
				'reduced the <strong>{tower-type}</strong> health to '.
				'<strong>{tower-health}%</strong>'.
				'{?pf-id: in {pf-short}{?site-id: {site-id}}}',
			'{tower-type} health reduced to <strong>{tower-health}%</strong> '.
				'in {site-details}',
			'{tower-type} health reduced to <strong>{tower-health}%</strong>'.
				'{?pf-id: in {pf-short}{?site-id: {site-id}}}',
		],
		exampleValues: [
			'tower-health' => '75',
			'tower-type' => 'Control Tower - Neutral',
			'site-details' => '<item id="301560" ql="30">WW 6</item>',
			'att-name' => 'Nady',
			'c-att-name' => '<strong>Nady</strong>',
			'att-first-name' => null,
			'att-last-name' => null,
			'att-level' => 220,
			'c-att-level' => '<strong>220</strong>',
			'att-ai-level' => 30,
			'c-att-ai-level' => '<green>30</green>',
			'att-prof' => 'Bureaucrat',
			'c-att-prof' => '<strong>Bureaucrat</strong>',
			'att-profession' => 'Bureaucrat',
			'c-att-profession' => '<strong>Bureaucrat</strong>',
			'att-org' => 'Team Rainbow',
			'c-att-org' => '<clan>Team Rainbow</clan>',
			'att-org-rank' => 'Advisor',
			'att-breed' => 'Nano',
			'c-att-breed' => '<strong>Nano</strong>',
			'att-faction' => 'Clan',
			'c-att-faction' => '<clan>Clan</clan>',
			'att-gender' => 'Female',
			'att-whois' => '"Nady" (<strong>220</strong>/<green>30</green>, '.
				'Female Nano <strong>Bureaucrat</strong>, '.
				'<clan>Clan</clan>, Advisor of <clan>Team Rainbow</clan>)',
			'att-short-prof' => 'Crat',
			'c-att-short-prof' => '<strong>Crat</strong>',
			...Playfield::EXAMPLE_TOKENS,
			...SiteUpdate::EXAMPLE_TOKENS,
		],
		help: 'own_tower_hit_format.aoxml',
	)]
	public string $ownTowerHitFormat = '{tower-type} health reduced to <strong>{tower-health}%</strong> in {site-details}';

	/** Display format when the defense shield on one of our sites is disabled */
	#[NCA\Setting\Template(
		format: TemplateFormat::AoXml,
		options: [
			'{att-name} ({c-att-org}) disabled the defense shield in {site-details}',
			'{att-name} ({?att-level:{c-att-level}/{c-att-ai-level} {c-att-short-prof}, }{c-att-org}) disabled the defense shield in {site-details}',
			'{att-whois} disabled the defense shield in {site-details}',
		],
		exampleValues: [
			'tower-type' => 'Control Tower - Neutral',
			'site-details' => '<item id="301560" ql="30">WW 6</item>',
			'att-name' => 'Nady',
			'c-att-name' => '<strong>Nady</strong>',
			'att-first-name' => null,
			'att-last-name' => null,
			'att-level' => 220,
			'c-att-level' => '<strong>220</strong>',
			'att-ai-level' => 30,
			'c-att-ai-level' => '<green>30</green>',
			'att-prof' => 'Bureaucrat',
			'c-att-prof' => '<strong>Bureaucrat</strong>',
			'att-profession' => 'Bureaucrat',
			'c-att-profession' => '<strong>Bureaucrat</strong>',
			'att-org' => 'Team Rainbow',
			'c-att-org' => '<clan>Team Rainbow</clan>',
			'att-org-rank' => 'Advisor',
			'att-breed' => 'Nano',
			'c-att-breed' => '<strong>Nano</strong>',
			'att-faction' => 'Clan',
			'c-att-faction' => '<clan>Clan</clan>',
			'att-gender' => 'Female',
			'att-whois' => '"Nady" (<strong>220</strong>/<green>30</green>, '.
				'Female Nano <strong>Bureaucrat</strong>, '.
				'<clan>Clan</clan>, Advisor of <clan>Team Rainbow</clan>)',
			'att-short-prof' => 'Crat',
			'c-att-short-prof' => '<strong>Crat</strong>',
			...Playfield::EXAMPLE_TOKENS,
			...SiteUpdate::EXAMPLE_TOKENS,
		],
		help: 'own_shield_disabled_format.aoxml',
	)]
	public string $ownShieldDisabledFormat = '{att-name} ({?att-level:{c-att-level}/{c-att-ai-level} {c-att-short-prof}, }{c-att-org}) disabled the defense shield in {site-details}';

	/** Group tower attacks by site, owner and hot-phase */
	#[NCA\Setting\Boolean]
	public bool $groupTowerAttacks = true;

	#[NCA\Logger]
	private LoggerInterface $logger;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private SiteTrackerController $siteTracker;

	#[NCA\Inject]
	private NotumWarsController $nwCtrl;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private MessageHub $msgHub;

	#[NCA\Inject]
	private LevelController $lvlCtrl;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private DB $db;

	/** Notify if org's tower site defense shield is disabled via pvp(tower-shield-own) */
	#[NCA\HandlesEvent]
	public function shieldLoweredMessageEvent(OrgMsgChannelMsgEvent $eventObj): void {
		if (isset($eventObj->sender)) {
			return;
		}
		if (
			!count($matches = Safe::pregMatch(
				'/^Your (?<tower>.+?) tower in (?<site_name>.+?) in (?<playfield>.+?) has had its '.
				"defense shield disabled by (?<att_name>[^ ]+) \((?<att_faction>.+?)\)\.\s*".
				"The attacker is a member of the organization (?<att_org>.+?)\.$/",
				$eventObj->message,
			))
		) {
			return;
		}
		try {
			$pf = Playfield::fromName($matches['playfield']);
		} catch (Throwable) {
			return;
		}

		/** @var ?FeedMessage\SiteUpdate */
		$site = ($this->nwCtrl->getEnabledSites())
			->where('playfield_id', $pf->value)
			->where('name', $matches['site_name'])
			->first();

		$whois = $this->playerManager->byName($matches['att_name']);
		if ($whois === null) {
			$whois = new Player(
				name: $matches['att_name'],
				charid: 0,
				dimension: $this->config->main->dimension,
				faction: Faction::fromName($matches['att_faction']),
				guild: $matches['att_org'],
			);
		} else {
			$whois->faction = Faction::fromName($matches['att_faction']);
			$whois->guild = $matches['att_org'];
		}
		$siteName = $pf->short();
		if (isset($site)) {
			$siteName .= " {$site->site_id}";
			$siteName = self::detailsLink($siteName, $this->nwCtrl->renderSite($site, false, false, null));
		}
		$tokens = array_merge(
			$whois->getTokens('att-'),
			[
				'tower-type' => $matches['tower'],
				'att-name' => $matches['att_name'],
				'c-att-name' => B::strong($matches['att_name']),
				'att-faction' => ucfirst(strtolower($matches['att_faction'])),
				'c-att-faction' => B::style(strtolower($matches['att_faction']), ucfirst(strtolower($matches['att_faction']))),
				'att-org' => $matches['att_org'],
				'c-att-org' => B::style(strtolower($matches['att_faction']), $matches['att_org']),
				'site-details' => $siteName,
			],
			$site?->getTokens() ?? [],
			$pf->getTokens(),
		);
		$msg = $this->markup->renderTemplate($this->ownShieldDisabledFormat, TemplateFormat::AoXml, $tokens);
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->appendPath(new Source('pvp', 'tower-shield-own'));
		$this->msgHub->handle($rMsg);
	}

	/** Notify if org's towers are attacked via pvp(tower-hit-own) */
	#[NCA\HandlesEvent]
	public function attackOwnOrgMessageEvent(OrgMsgChannelMsgEvent $eventObj): void {
		if (isset($eventObj->sender)) {
			return;
		}
		if (
			!count($matches = Safe::pregMatch(
				"/^The tower (?<tower>.+?) in (?<playfield>.+?) was just reduced to (?<health>\d+) % health ".
				'by (?<att_name>[^ ]+) from the (?<att_org>.+?) organization!$/',
				$eventObj->message,
			))
			&& !count($matches = Safe::pregMatch(
				"/^The tower (?<toker>.+?) in (?<playfield>.+?) was just reduced to (?<health>\d+) % health by (?<att_name>[^ ]+)!$/",
				$eventObj->message,
			))
		) {
			return;
		}

		try {
			$pf = Playfield::fromName($matches['playfield']);
		} catch (Throwable) {
			return;
		}
		$attPlayer = $matches['att_name'];
		$attOrg = $matches['att_org'] ?? null;
		$attack = $this->getMatchingAttack($pf, $attPlayer, $attOrg);
		$site = $this->getMatchingSite($pf, $attack);

		$whois = $this->playerManager->byName($attPlayer);
		if ($whois === null) {
			$whois = new Player(
				charid: 0,
				dimension: $this->config->main->dimension,
				name: $attPlayer,
				faction: Faction::Unknown,
			);
		}
		$whois->guild = $attOrg;
		if (isset($attack->attacker->org) && $attack->attacker->org->name === $attOrg) {
			$whois->guild_id = $attack->attacker->org->id;
		}
		if (isset($attack->attacker->faction)) {
			$whois->faction = $attack->attacker->faction;
		}
		if (isset($attack) && $attack->attacker->name === $attPlayer) {
			if (isset($attack->attacker->level)) {
				$whois->level = $attack->attacker->level;
			}
			if (isset($attack->attacker->ai_level)) {
				$whois->ai_level = $attack->attacker->ai_level;
			}
			if (isset($attack->attacker->faction)) {
				$whois->faction = $attack->attacker->faction;
			}
			if (isset($attack->attacker->org_rank)) {
				$whois->guild_rank = $attack->attacker->org_rank;
			}
			if (isset($attack->attacker->profession)) {
				$whois->profession = $attack->attacker->profession;
			}
			if (isset($attack->attacker->character_id)) {
				$whois->charid = $attack->attacker->character_id;
			}
		}
		$siteName = $pf->short();
		if (isset($site)) {
			$siteName .= " {$site->site_id}";
			$siteName = self::detailsLink($siteName, $this->nwCtrl->renderSite($site, false, false, null));
		}
		$tokens = array_merge(
			[
				'tower-health' => $matches['health'],
				'tower-type' => $matches['tower'],
				'site-details' => $siteName,
			],
			$whois->getTokens('att-'),
			$pf->getTokens(),
		);
		if (isset($site)) {
			$tokens = array_merge($tokens, $site->getTokens());
		}
		if ($whois->faction !== Faction::Unknown) {
			$tokens['c-att-name'] = $whois->faction->styled($whois->name);
		}
		$msg = $this->markup->renderTemplate($this->ownTowerHitFormat, TemplateFormat::AoXml, $tokens);
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->appendPath(new Source('pvp', 'tower-hit-own'));
		$this->msgHub->handle($rMsg);
	}

	/** Announce tower attacks */
	#[NCA\HandlesEvent]
	public function announceTowerAttack(TowerAttackInfoEvent $event): void {
		if ($event->site === null) {
			$this->logger->error('ERROR! Could not find closest site for attack');
			return;
		}
		$site = $event->site;
		$this->logger->info('Site being attacked: {pf_short} {site_id}', [
			'pf_short' => $site->playfield->short(),
			'site_id' => $site->site_id,
		]);


		$details = $this->renderAttackInfo($event, $site->playfield);
		$shortSite = "{$site->playfield->short()} {$site->site_id}";
		$detailsLink = self::detailsLink($shortSite, $details, "Attack on {$shortSite}");

		$tokens = array_merge(
			$event->attack->getTokens(),
			$site->playfield->getTokens(),
			$site->getTokens(),
		);

		$msg = B::format(
			'{msg} [{details}]',
			msg: $this->markup->renderTemplate($this->towerAttackFormat, TemplateFormat::AoXml, $tokens),
			details: $detailsLink,
		);

		if (isset($site->org_id) && $this->config->orgId === $site->org_id) {
			$rMsg = $this->markup->routableMessage($msg);
			$rMsg->prependPath(new Source('pvp', 'tower-attack-own'));
			$this->msgHub->handle($rMsg);
		}
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->prependPath(new Source('pvp', 'tower-attack'));
		$this->msgHub->handle($rMsg);
		$this->siteTracker->fireEvent($this->markup->routableMessage($msg), $site, 'tower-attack');
	}

	/** Announce tower victories and abandoned sites */
	#[NCA\HandlesEvent]
	public function announceTowerVictories(Event\TowerOutcomeEvent $event): void {
		$outcome = $event->outcome;
		$pf = $outcome->playfield;
		$site = $this->nwCtrl->state[$pf->value][$outcome->site_id] ?? null;
		if (!isset($site)) {
			return;
		}
		/*
		$site->ct_pos = null;
		$site->num_conductors = 0;
		$site->num_turrets = 0;
		$site->org_faction = null;
		$site->org_id = null;
		$site->org_name = null;
		$site->plant_time = null;
		$site->ql = null;
		*/

		$tokens = array_merge(
			$outcome->getTokens(),
			$site->getTokens(),
			$pf->getTokens(),
		);
		$format = isset($tokens['winning-faction'])
			? $this->towerVictoryFormat
			: $this->siteAbandonedFormat;
		$details = $this->nwCtrl->renderSite($site, false, true, $outcome);
		$shortSite = "{$pf->short()} {$site->site_id}";
		$msg = B::format(
			'{msg} [{details}]',
			msg: $this->markup->renderTemplate($format, TemplateFormat::AoXml, $tokens),
			details: self::detailsLink($shortSite, $details),
		);

		if (isset($site->org_id) && $this->config->orgId === $site->org_id) {
			$rMsg = $this->markup->routableMessage($msg);
			$rMsg->prependPath(new Source('pvp', 'tower-outcome-own'));
			$this->msgHub->handle($rMsg);
		}
		$rMsg = $this->markup->routableMessage($msg);
		$rMsg->prependPath(new Source('pvp', 'tower-outcome'));
		$this->msgHub->handle($rMsg);
		$this->siteTracker->fireEvent($this->markup->routableMessage($msg), $site, 'tower-outcome');
	}

	/** Show the last tower attack messages */
	#[NCA\HandlesCommand(self::CMD_ATTACKS)]
	public function nwAttacksAnywhereCommand(
		CmdContext $context,
		#[Str('attacks')] string $action,
		?int $page,
	): void {
		$query = $this->db->table(DBTowerAttack::getTable());
		$context->reply($this->nwAttacksCmd(
			$query,
			'Tower Attacks',
			'nw attacks',
			$page??1,
			null,
		));
	}

	/** Show the last tower attack messages for a site */
	#[NCA\HandlesCommand(self::CMD_ATTACKS)]
	public function nwAttacksForSiteCommand(
		CmdContext $context,
		#[Str('attacks')] string $action,
		PTowerSite $towerSite,
		?int $page,
	): void {
		$query = $this->db->table(DBTowerAttack::getTable())
			->where('playfield_id', $towerSite->pf->value)
			->where('site_id', $towerSite->site);
		$context->reply($this->nwAttacksCmd(
			$query,
			"Tower Attacks on {$towerSite->pf->short()} {$towerSite->site}",
			'nw attacks',
			$page??1,
			false,
		));
	}

	/**
	 * Show the last tower attack messages involving a specific organization
	 *
	 * You can use '*' as a wildcard in org names
	 */
	#[NCA\HandlesCommand(self::CMD_ATTACKS)]
	#[NCA\Help\Example('nw attacks org *sneak*')]
	#[NCA\Help\Example('nw attacks org Komodo')]
	public function nwAttacksForOrgCommand(
		CmdContext $context,
		#[Str('attacks')] string $action,
		#[Str('org')] string $org,
		#[NonGreedy] string $orgName,
		?int $page,
	): void {
		$search = str_replace('*', '%', $orgName);
		$query = $this->db->table(DBTowerAttack::getTable())
			->whereIlike('att_org', $search)
			->orWhereIlike('def_org', $search);
		$context->reply(
			$this->nwAttacksCmd(
				$query,
				"Tower Attacks on/by '{$orgName}'",
				"nw attacks org {$orgName}",
				$page??1,
				false,
			)
		);
	}

	/**
	 * Show the last tower attack messages involving a given character
	 *
	 * You can use '*' as a wildcard in character names
	 */
	#[NCA\HandlesCommand(self::CMD_ATTACKS)]
	#[NCA\Help\Example('nw attacks char nady*')]
	#[NCA\Help\Example('nw attacks char nadyita')]
	public function nwAttacksForCharCommand(
		CmdContext $context,
		#[Str('attacks')] string $action,
		#[Str('char')] string $char,
		#[NonGreedy] string $search,
		?int $page,
	): void {
		$query = $this->db->table(DBTowerAttack::getTable())
			->whereIlike('att_name', str_replace('*', '%', $search));
		$context->reply(
			$this->nwAttacksCmd(
				$query,
				"Tower Attacks by '{$search}'",
				"nw attacks char {$search}",
				$page??1,
				false,
			)
		);
	}

	/** See how many tower sites each faction has taken and lost in the past 24 hours or &lt;duration&gt; */
	#[NCA\HandlesCommand(self::CMD_STATS)]
	public function nwSTatsCommand(
		CmdContext $context,
		#[Str('stats')] string $action,
		?PDuration $duration,
	): void {
		$from = time() - (isset($duration) ? $duration->toSecs() : 3_600 * 24);

		$attacks = $this->db->table(DBTowerAttack::getTable())
			->where('timestamp', '>', $from)
			->whereNotNull('att_faction')
			->asObj(DBTowerAttack::class);

		$victories = $this->db->table(DBOutcome::getTable())
			->where('timestamp', '>', $from)
			->whereNotNull('attacker_faction')
			->asObj(DBOutcome::class);

		$abandonments = $this->db->table(DBOutcome::getTable())
			->where('timestamp', '>', $from)
			->whereNull('attacker_faction')
			->asObj(DBOutcome::class);

		$factions = [Faction::Clan, Faction::Neutral, Faction::Omni];
		$attackList = B::ul();
		$victoryList = B::ul();
		$abandonList = B::ul();
		foreach ($factions as $faction) {
			$name = $faction->styled($faction->value . 's');
			$attackList->addItem(B::text($name, ' have attacked ', self::times($attacks->where('att_faction', $faction)->count()), '.'));
			$victoryList->addItem(B::text($name, ' have lost ', self::sites($victories->where('losing_faction', $faction)->count()), '.'));
			$abandonList->addItem(B::text($name, ' have abandoned ', self::sites($abandonments->where('losing_faction', $faction)->count()), '.'));
		}
		$context->reply(
			B::window('Tower stats for the last ' . Util::unixtimeToReadable(time() - $from))
				->add(
					B::section('Attacks', $attackList),
					B::section('Victories', $victoryList),
					B::section('Abandonments', $abandonList),
				)
				->asDocument()
		);
	}

	/** Show the last tower victories */
	#[NCA\HandlesCommand(self::CMD_OUTCOMES)]
	public function nwOutcomesAnywhereCommand(
		CmdContext $context,
		#[Str('victory')] string $action,
		?int $page,
	): void {
		$query = $this->db->table(DBOutcome::getTable());
		$context->reply($this->nwOutcomesCmd(
			$query,
			'Tower Victories',
			'nw victory',
			$page??1,
		));
	}

	/** Show the last tower victories for a site */
	#[NCA\HandlesCommand(self::CMD_OUTCOMES)]
	public function nwOutcomesForSiteCommand(
		CmdContext $context,
		#[Str('victory')] string $action,
		PTowerSite $towerSite,
		?int $page,
	): void {
		$query = $this->db->table(DBOutcome::getTable())
			->where('playfield_id', $towerSite->pf->value)
			->where('site_id', $towerSite->site);
		$context->reply($this->nwOutcomesCmd(
			$query,
			"Tower Victories on {$towerSite->pf->short()} {$towerSite->site}",
			'nw victory',
			$page??1,
		));
	}

	/**
	 * Show the last tower victories involving a specific organization
	 *
	 * You can use '*' as a wildcard in org names
	 */
	#[NCA\HandlesCommand(self::CMD_ATTACKS)]
	#[NCA\Help\Example('nw victory org *sneak*')]
	#[NCA\Help\Example('nw victory org Komodo')]
	public function nwOutcomesForOrgCommand(
		CmdContext $context,
		#[Str('victory')] string $action,
		#[Str('org')] string $org,
		#[NonGreedy] string $orgName,
		?int $page,
	): void {
		$search = str_replace('*', '%', $orgName);
		$query = $this->db->table(DBOutcome::getTable())
			->whereIlike('attacker_org', $search)
			->orWhereIlike('losing_org', $search);
		$context->reply(
			$this->nwOutcomesCmd(
				$query,
				"Tower Attacks on/by '{$orgName}'",
				"nw attacks org {$orgName}",
				$page??1
			)
		);
	}

	#[
		NCA\NewsTile(
			name: 'tower-own-new',
			description: "Show the last 5 attacks on your org's towers from the last 3\n".
				'days - or nothing, if no attacks occurred.',
			example: '<section>'.
				'<h2>Notum Wars [<u>see more</u>]</h2>'.
				'22-Oct-2021 18:20 UTC - Nady (<clan>Team Rainbow</clan>) attacked <u>CLON 6</u> (QL 35-50):'.
				'</section>'
		)
	]
	public function towerOwnTile(string $sender): ?Content {
		try {
			$whois = $this->playerManager->byName($sender);
			$text = $this->getTowerSelfTile($whois);
		} catch (Throwable) {
			return null;
		}
		return $text;
	}

	private function getMatchingAttack(Playfield $pf, string $attName, ?string $attOrgName): ?FeedMessage\TowerAttack {
		$attacks = (new Collection($this->nwCtrl->attacks))
			->where('playfield_id', $pf->value)
			->whereNull('penalizing_ended')
			->where('defender.name', $this->config->general->orgName);
		if (isset($attOrgName)) {
			$attacks = $attacks->where('attacker.org.name', $attOrgName);
		} else {
			$attacks = $attacks->where('attacker.name', $attName);
		}
		return $attacks->sortByDesc('timestamp')->first();
	}

	private function getMatchingSite(Playfield $pf, ?FeedMessage\TowerAttack $attack): ?FeedMessage\SiteUpdate {
		if (isset($attack)) {
			return $this->nwCtrl->state[$attack->playfield->value][$attack->site_id] ?? null;
		}
		$sites = $this->nwCtrl->getEnabledSites()
			->where('playfield_id', $pf->value)
			->where('org_id', $this->config->orgId);
		// Actually, this can only happen with gas 5% or 25%, but if it's 1 site only
		// already, use that one
		if ($sites->count() === 1) {
			return $sites->firstOrFail();
		}
		$sites = $sites
			->whereNull('gas')
			->where('gas', '!=', 75);
		if ($sites->count() === 1) {
			return $sites->firstOrFail();
		}
		return null;
	}

	/** "{$count} time(s)", emphasized */
	private static function times(int $count): InlineContent {
		return B::strong(B::count($count, 'time'));
	}

	/** "{$count} tower site(s)", emphasized */
	private static function sites(int $count): InlineContent {
		return B::strong(B::count($count, 'tower site'));
	}

	private function renderAttackInfo(TowerAttackInfoEvent $info, Playfield $pf): Content {
		$attack = $info->attack;
		$attacker = $attack->attacker;
		$site = $info->site;
		assert(isset($site));
		$blocks = [];
		if ($info->attack->isFake) {
			$blocks []= B::p(B::strong('Warning:'), ' The attacker is very likely a pet with a fake name!');
		}
		$fields = B::dl()
			->addField('Name', B::strong($attacker->name))
			->addField('Breed', (isset($attacker->breed) && strlen($attacker->breed)) ? B::strong($attacker->breed) : null)
			->addField('Gender', (isset($attacker->gender) && strlen($attacker->gender)) ? B::strong($attacker->gender) : null)
			->addField('Profession', isset($attacker->profession) ? B::strong($attacker->profession->value) : null);
		if (isset($attacker->level, $attacker->ai_level)) {
			$levelInfo = $this->lvlCtrl->getLevelInfo($attacker->level);
			if (isset($levelInfo)) {
				$fields->addField('Level', B::strong(
					"{$attacker->level}/",
					B::green($attacker->ai_level),
					" ({$levelInfo->pvpMin}-{$levelInfo->pvpMax})",
				));
			}
		}
		$attFaction = $attacker->faction ?? $attacker->org?->faction;
		$fields->addField('Alignment', $attFaction?->styled());
		if (isset($attacker->org)) {
			$fields->addField('Organization', B::strong($attacker->org->name));
			$fields->addField('Organization Rank', isset($attacker->org_rank) ? B::strong($attacker->org_rank) : null);
		}
		$blocks []= B::section('Attacker', $fields);

		$blocks []= B::section('Defender', B::dl()
			->addField('Organization', B::strong($attack->defender->name))
			->addField('Alignment', $attack->defender->faction->styled()));

		$blocks []= B::section('Waypoints', B::dl()
			->addField('Site', B::strong(
				B::cmd("nw lc {$pf->short()} {$site->site_id}", "{$pf->short()} {$site->site_id}"),
				" ({$site->min_ql}-{$site->max_ql})",
			))
			->addField('Attack', B::strong(
				"{$pf->long()} (",
				B::waypoint(
					$attack->location->x,
					$attack->location->y,
					$pf->value,
					"{$attack->location->x}x{$attack->location->y}",
				),
				')',
			)));
		return B::document(...$blocks);
	}

	private function renderDBOutcome(DBOutcome $outcome, FeedMessage\SiteUpdate $site, Playfield $pf): Content {
		return B::dl()
			->addField('Time', self::timeAndAge($outcome->timestamp))
			->addField('Winner', isset($outcome->attacker_org, $outcome->attacker_faction)
				? $outcome->attacker_faction->styled($outcome->attacker_org)
				: B::grey('abandoned'))
			->addField('Loser', $outcome->losing_faction->styled($outcome->losing_org))
			->addField('Site', B::text(
				B::cmd("nw lc {$pf->short()} {$site->site_id}", "{$pf->short()} {$site->site_id}"),
				" (QL {$site->min_ql}-{$site->max_ql})",
			));
	}

	/** The date and time, followed by how long ago that was */
	private static function timeAndAge(int $timestamp): InlineContent {
		return B::text(B::datetime($timestamp), ' (', B::strong(B::duration(time() - $timestamp)), ' ago)');
	}

	/** Links to the previous and next page, if the list has more than one */
	private static function pager(string $baseCommand, int $page, int $total): ?Content {
		if ($total <= 15) {
			return null;
		}
		return B::p(
			($page > 1) ? B::cmd("{$baseCommand} " . ($page - 1), '<<<') : '<<<',
			"   Page {$page}   ",
			($page * 15 < $total) ? B::cmd("{$baseCommand} " . ($page + 1), '>>>') : null,
		);
	}

	private function nwAttacksCmd(QueryBuilder $query, string $title, string $command, int $page, ?bool $group): Content {
		$numAttacks = $query->count();

		/**
		 * @psalm-suppress DocblockTypeContradiction
		 *
		 * @mago-ignore analysis:impossible-condition
		 */
		if ($query->limit === null) {
			$query = $query->limit(15)->offset(($page-1) * 15);
		}
		$attacks = $query
			->orderByDesc('timestamp')
			->asObj(DBTowerAttack::class);
		return $this->renderAttackList(
			$command,
			$page,
			$numAttacks,
			$title,
			$group,
			...$attacks->toArray()
		);
	}

	private function nwOutcomesCmd(QueryBuilder $query, string $title, string $command, int $page): Content {
		$numOutcomes = $query->count();
		$attacks = $query
			->orderByDesc('timestamp')
			->limit(15)
			->offset(($page-1) * 15)
			->asObj(DBOutcome::class);
		return $this->renderOutcomeList(
			$command,
			$page,
			$numOutcomes,
			$title,
			...$attacks->toArray()
		);
	}

	/**
	 * Group a given list of attacks into attack-phases divided
	 * by victories and 75% phases
	 *
	 * @psalm-suppress InvalidReturnType
	 *
	 * @return Collection<string,Collection<int,DBTowerAttack>>
	 */
	private function groupAttackList(DBTowerAttack ...$towerAttacks): Collection {
		$attacks = (new Collection($towerAttacks))->sortByDesc('timestamp');
		$firstAttack = $attacks->first();
		$lastAttack = $attacks->last();

		/** @var array<string,list<DBOutcome>> $outcomes */
		$outcomes = [];
		if (isset($firstAttack, $lastAttack)) {
			/**
			 * @var array<string,list<DBOutcome>>
			 *
			 * @mago-ignore analysis:docblock-type-mismatch
			 *
			 * @phpstan-ignore-next-line
			 */
			$outcomes = $this->db->table(DBOutcome::getTable())
				->where('timestamp', '>', $lastAttack->timestamp)
				->where('timestamp', '<', $firstAttack->timestamp)
				->orderByDesc('timestamp')
				->asObj(DBOutcome::class)
				->groupBy(static function (DBOutcome $outcome): string {
					return "{$outcome->losing_org}:{$outcome->playfield->value}:{$outcome->site_id}";
				})->toArray();
		}

		/**
		 * A hash with site/owner key and a list of attacks for this combination
		 *
		 * @var array<string,list<DBTowerAttack>>
		 */
		$groups = $attacks
			->reduce(
				/**
				 * @param array<string,list<DBTowerAttack>> $groups
				 *
				 * @return array<string,list<DBTowerAttack>>
				 */
				static function (array $groups, DBTowerAttack $attack): array {
					$key = "{$attack->def_org}:{$attack->playfield->value}:{$attack->site_id}";
					$groups[$key] ??= [];

					$groups[$key] []= $attack;
					return $groups;
				},
				[]
			);
		$lookup = [];
		foreach ($groups as $key => $gAttacks) {
			$keyOutcomes = $outcomes[$key] ?? [];
			$lastAttack = null;
			$id = 0;
			$lastOutcome = array_shift($keyOutcomes);
			foreach ($gAttacks as $attack) {
				if (isset($lastOutcome) && $lastOutcome->timestamp > $attack->timestamp) {
					$id++;
					$lastOutcome = array_shift($keyOutcomes);
				} elseif (!isset($lastAttack) || abs($lastAttack->timestamp - $attack->timestamp) > 6*3_600) {
					$id++;
				}
				$lookup["{$key}:{$attack->timestamp}"] = $id;
				$lastAttack = $attack;
			}
		}

		$grouped = $attacks->groupByString(
			static function (DBTowerAttack $attack) use ($lookup): string {
				$key = "{$attack->def_org}:{$attack->playfield->value}:{$attack->site_id}";
				return $key . ':' . $lookup["{$key}:{$attack->timestamp}"];
			}
		);

		/**
		 * @psalm-suppress InvalidReturnStatement
		 */
		return $grouped;
	}

	private function renderAttackList(
		string $baseCommand,
		int $page,
		int $numAttacks,
		string $title,
		?bool $groupTowerAttacks,
		DBTowerAttack ...$attacks
	): Content {
		if (!count($attacks)) {
			return B::text('No tower attacks found.');
		}
		return B::window($title)
			->add(
				self::pager($baseCommand, $page, $numAttacks),
				...$this->attackBlocks($groupTowerAttacks ?? $this->groupTowerAttacks, ...$attacks),
			)
			->asDocument();
	}

	/**
	 * The attacks, either grouped into attack phases per site, or one by one
	 *
	 * @return list<Content>
	 */
	private function attackBlocks(bool $groupTowerAttacks, DBTowerAttack ...$attacks): array {
		if (!$groupTowerAttacks) {
			return array_map($this->renderDBAttack(...), array_values($attacks));
		}
		$blocks = [];
		foreach ($this->groupAttackList(...$attacks) as $phase) {
			$first = $phase->firstOrFail();
			$last = $phase->last();
			$pf = $first->playfield;
			$site = $this->nwCtrl->state[$pf->value][$first->site_id] ?? null;
			assert(isset($last));
			assert(isset($site));

			$outcome = $this->db->table(DBOutcome::getTable())
				->where('losing_org', $first->def_org)
				->where('timestamp', '>', $last->timestamp)
				->where('timestamp', '<', $last->timestamp + 6 * 3_600)
				->where('playfield_id', $site->playfield->value)
				->where('site_id', $site->site_id)
				->whereNotNull('attacker_org')
				->orderBy('timestamp')
				->firstObj(DBOutcome::class);

			$fields = B::dl()->addField('Defender', $first->def_faction->styled($first->def_org));
			if (isset($outcome->attacker_faction, $outcome->attacker_org)) {
				$fields->addField('Won by', B::text(
					$outcome->attacker_faction->styled($outcome->attacker_org),
					' at ',
					B::datetime($outcome->timestamp),
				));
			}
			$list = B::ol();
			foreach ($phase as $attack) {
				$list->addItem(B::text(B::datetime($attack->timestamp), ': ', $this->renderDBAttacker($attack)));
			}
			$blocks []= B::section(
				B::text(
					"{$pf->short()} {$first->site_id}",
					isset($first->ql) ? " (QL {$first->ql}) [" : " (QL {$site->min_ql}-{$site->max_ql}) [",
					B::cmd("nw lc {$pf->short()} {$first->site_id}", 'details'),
					']',
				),
				$fields,
				$list,
			);
		}
		return $blocks;
	}

	private function renderOutcomeList(
		string $baseCommand,
		int $page,
		int $numAttacks,
		string $title,
		DBOutcome ...$outcomes
	): Content {
		if (!count($outcomes)) {
			return B::text('No tower victories found.');
		}
		$blocks = [];
		foreach ($outcomes as $outcome) {
			$pf = $outcome->playfield;
			$site = $this->nwCtrl->state[$pf->value][$outcome->site_id] ?? null;
			if (!isset($site)) {
				continue;
			}
			$blocks []= $this->renderDBOutcome($outcome, $site, $pf);
		}
		return B::window($title)
			->add(self::pager($baseCommand, $page, $numAttacks), ...$blocks)
			->asDocument();
	}

	/** Render info about an attacker for !nw attacks */
	private function renderDBAttacker(DBTowerAttack $attack): InlineContent {
		$faction = $attack->att_faction ?? Faction::Unknown;
		$parts = [$faction->styled($attack->att_name)];
		if (isset($attack->att_level, $attack->att_ai_level, $attack->att_profession)) {
			$parts []= " ({$attack->att_level}/";
			$parts []= B::green($attack->att_ai_level);
			if (isset($attack->att_gender)) {
				$parts []= ", {$attack->att_gender}";
			}
			if (isset($attack->att_breed)) {
				$parts []= " {$attack->att_breed}";
			}
			$parts []= ' ';
			$parts []= B::strong($attack->att_profession->value);
			if (isset($attack->att_org_rank)) {
				$parts []= ", {$attack->att_org_rank}";
			}
			if (isset($attack->att_org)) {
				$parts []= ' of ';
				$parts []= $faction->styled($attack->att_org);
			}
			$parts []= ')';
		} elseif (isset($attack->att_org)) {
			$parts []= ' ';
			$parts []= $faction->styled($attack->att_org);
		}
		return B::text(...$parts);
	}

	/** Render a single, un-grouped !nw attacks line */
	private function renderDBAttack(DBTowerAttack $attack): Content {
		$site = $this->nwCtrl->state[$attack->playfield->value][$attack->site_id] ?? null;
		$pf = $attack->playfield;
		return B::dl()
			->addField('Time', self::timeAndAge($attack->timestamp))
			->addField('Attacker', $this->renderDBAttacker($attack))
			->addField('Defender', $attack->def_faction->styled($attack->def_org))
			->addField('Site', isset($site)
				? B::text(
					B::cmd("nw lc {$pf->short()} {$attack->site_id}", "{$pf->short()} {$attack->site_id}"),
					" (QL {$site->min_ql}-{$site->max_ql})",
				)
				: null);
	}

	private function getTowerSelfTile(?Player $whois): ?Content {
		if (!isset($whois) || !isset($whois->guild)) {
			return null;
		}
		$attacks = $this->db->table(DBTowerAttack::getTable())
			->where('def_org', $whois->guild)
			->where('timestamp', '>=', time() - (3 * 24 * 3_600))
			->orderByDesc('timestamp')
			->limit(5)
			->asObj(DBTowerAttack::class);
		if ($attacks->isEmpty()) {
			return null;
		}
		return B::section(
			B::text('Notum Wars [', B::cmd("nw attacks org {$whois->guild} 1", 'see more'), ']'),
			...$this->attackBlocks(true, ...$attacks->toArray()),
		);
	}

	/**
	 * A link to a window with the details of a site or an attack
	 *
	 * @param string  $title       The link text
	 * @param Content $details     The content of the window
	 * @param ?string $windowTitle The title of the window, if not the link text
	 */
	private static function detailsLink(string $title, Content $details, ?string $windowTitle=null): InlineContent {
		return B::window($windowTitle ?? $title)->add($details)->link($title);
	}
}
