<?php declare(strict_types=1);

namespace Nadybot\Modules\GUILD_MODULE;

use AO\Markup\Build as B;
use AO\Markup\Node\Align;
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	Collection,
	Config\BotConfig,
	DB,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\Guild,
	Modules\PLAYER_LOOKUP\GuildManager,
	MyOrg,
	Types\AccessLevel,
	Types\AccessLevelProvider,
	Types\CommandReply,
};

/**
 * @author Nadyita (RK5)
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/RankMapping'),
	NCA\DefineCommand(
		command: 'ranks',
		accessLevel: AccessLevel::Guest,
		description: 'Show a list of all available org ranks',
	),
	NCA\DefineCommand(
		command: 'maprank',
		accessLevel: AccessLevel::Admin,
		description: 'Define how org ranks map to bot ranks',
	),
]
class GuildRankController extends ModuleInstance implements AccessLevelProvider {
	/** Map org ranks to bot ranks */
	#[NCA\Setting\Boolean]
	public bool $mapOrgRanksToBotRanks = false;

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private AccessManager $accessManager;

	#[NCA\Inject]
	private GuildController $guildController;

	#[NCA\Inject]
	private GuildManager $guildManager;

	#[NCA\Inject]
	private MyOrg $myOrg;

	#[NCA\Setup]
	public function setup(): void {
		$this->accessManager->registerProvider($this);
	}

	public function getSingleAccessLevel(string $sender): ?AccessLevel {
		$level = $this->myOrg->getMemberLevel($sender);
		if (!isset($level)) {
			return null;
		}
		if (!$this->mapOrgRanksToBotRanks) {
			return AccessLevel::Guild;
		}
		return $this->getEffectiveAccessLevel($level);
	}

	/**
	 * Get a list of all defined rank mappings
	 *
	 * @return Collection<int,OrgRankMapping>
	 */
	public function getMappings(): Collection {
		return $this->db->table(OrgRankMapping::getTable())
			->orderBy('min_rank')
			->asObj(OrgRankMapping::class);
	}

	public function getEffectiveAccessLevel(int $rank): AccessLevel {
		$rank = $this->db->table(OrgRankMapping::getTable())
			->where('min_rank', '>=', $rank)
			->orderBy('min_rank')
			->firstObj(OrgRankMapping::class);
		return $rank->access_level ?? AccessLevel::Guild;
	}

	/** Get a list of all your defined mappings of org rank to bot access level */
	#[NCA\HandlesCommand('maprank')]
	#[NCA\Help\Group('org-ranks')]
	public function maprankListCommand(CmdContext $context): void {
		if (!$this->guildController->isGuildBot()) {
			$context->reply(B::error('The bot must be in an org.'));
			return;
		}
		$org = $this->guildManager->byId($this->config->orgId??0, null, false);
		$this->displayRankMappings($org, $context);
	}

	public function displayRankMappings(?Guild $guild, CmdContext $context): void {
		if (!isset($guild)) {
			$context->reply(B::error('Unable to find information about organization. Maybe PORK is down.'));
			return;
		}
		$maps = $this->getMappings();

		/** @var array<int,true> */
		$initial = [];

		/** @var array<int,true> */
		$mapKeys = $maps->reduce(
			/** @param array<int,true> $carry */
			static function (array $carry, OrgRankMapping $m): array {
				$carry[$m->min_rank] = true;
				return $carry;
			},
			$initial,
		);
		$ranks = $guild->governing_form->getOrgRanks();
		if ($maps->isEmpty()) {
			$context->reply(B::text('There are currently no org rank to bot rank mappings defined.'));
			return;
		}
		$table = B::table();
		foreach ($ranks as $rank => $rankName) {
			$accessLevel = $this->getEffectiveAccessLevel($rank);
			$table->addRow(
				B::td($rank, align: Align::Right),
				$rankName,
				B::strong($accessLevel->displayName()),
				isset($mapKeys[$rank]) ? B::text('[', B::cmd("maprank del {$rank}", 'remove'), ']') : null,
			);
		}
		$window = B::window("Defined mappings ({$maps->count()})")
			->add(B::section('Mapped ranks', $table));
		$context->reply($window->asDocument());
	}

	/** Give &lt;access level&gt; rights to every org member rank &lt;rank id&gt; or higher */
	#[NCA\HandlesCommand('maprank')]
	#[NCA\Help\Group('org-ranks')]
	#[NCA\Help\Example(
		command: 'maprank 0 to admin',
		description: 'Give admin rights to org rank 0 (President, Monarch, Lorg, etc.)'
	)]
	#[NCA\Help\Example(
		command: 'maprank 1 to mod',
		description: 'Give mod rights to org rank 1 (Knight, Advisor, Board Member, etc.) or higher',
	)]
	#[NCA\Help\Epilogue(
		'Use <cmd>ranks</cmd> to get the numeric rank IDs of your org'
	)]
	public function maprankCommand(
		CmdContext $context,
		int $rankId,
		#[NCA\Parameter\Str('to')] ?string $to,
		#[NCA\Parameter\WordStr] string $accessLevel
	): void {
		if (!$this->guildController->isGuildBot()) {
			$context->reply(B::error('The bot must be in an org.'));
			return;
		}
		$org = $this->guildManager->byId($this->config->orgId??0, null, false);
		$this->setRankMapping($org, $rankId, $accessLevel, $context->char->name, $context);
	}

	public function setRankMapping(?Guild $guild, int $rank, string $accessLevel, string $sender, CommandReply $sendto): void {
		if (!isset($guild)) {
			$sendto->reply(B::error("This org's governing form cannot be determined."));
			return;
		}
		$ranks = $guild->governing_form->getOrgRanks();
		$alEnum = AccessLevel::tryFromName($accessLevel);
		if (!isset($alEnum)) {
			$sendto->reply(B::formatError(
				"<kbd>{level}</kbd> is not a valid access level. Please use the short form like 'admin', 'mod' or 'rl'.",
				level: $accessLevel,
			));
			return;
		}
		$senderAL = $this->accessManager->getAccessLevelForCharacter($sender);
		$senderHasHigherAL = $senderAL->higherThan($alEnum);
		if ($senderAL !== AccessLevel::Superadmin && !$senderHasHigherAL) {
			$sendto->reply(B::error('You can only manage access levels below your own.'));
			return;
		}
		if (!isset($ranks[$rank])) {
			$sendto->reply(B::formatError(
				"{form} doesn't have a rank <kbd>#{rank}</kbd>.",
				form: $guild->governing_form->value,
				rank: $rank,
			));
			return;
		}
		$currentEAL = $this->getEffectiveAccessLevel($rank);
		if ($alEnum->lowerThan($currentEAL)) {
			$sendto->reply(B::error('You cannot assign declining access levels.'));
			return;
		}
		$alName = $alEnum->displayName();
		$rankName = $ranks[$rank];

		$rankMapping = new OrgRankMapping(
			access_level: $alEnum,
			min_rank: $rank,
		);

		$alEntry = $this->db->table(OrgRankMapping::getTable())
			->where('access_level', $rankMapping->access_level)
			->firstObj(OrgRankMapping::class);

		$rankEntry = $this->db->table(OrgRankMapping::getTable())
			->where('min_rank', $rankMapping->min_rank)
			->firstObj(OrgRankMapping::class);
		if (isset($alEntry, $rankEntry)) {
			$sendto->reply(B::formatError(
				'You have already assigned rank mapping for both <strong>{al}</strong> and <strong>{rank}</strong>.',
				al: $alName,
				rank: $rankName,
			));
			return;
		}
		if (isset($alEntry)) {
			$this->db->update($rankMapping, 'access_level');
		} elseif (isset($rankEntry)) {
			$this->db->update($rankMapping, 'min_rank');
		} else {
			$this->db->insert($rankMapping);
		}
		$sendto->reply(B::formatSuccess(
			'Every <strong>{rank}</strong> or higher will now be mapped to <strong>{al}</strong>.',
			rank: $rankName,
			al: $alName,
		));
	}

	/** Remove the special rights for an org rank */
	#[NCA\HandlesCommand('maprank')]
	#[NCA\Help\Group('org-ranks')]
	public function maprankDelCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action,
		int $rankId
	): void {
		if (!$this->guildController->isGuildBot()) {
			$context->reply(B::error('The bot must be in an org.'));
			return;
		}
		$org = $this->guildManager->byId($this->config->orgId??0, null, false);
		$this->delRankMapping($org, $rankId, $context->char->name, $context);
	}

	public function delRankMapping(?Guild $guild, int $rank, string $sender, CmdContext $context): void {
		if (!isset($guild)) {
			$context->reply(B::error("This org's governing form cannot be determined."));
			return;
		}
		$ranks = $guild->governing_form->getOrgRanks();
		if (!isset($ranks[$rank])) {
			$context->reply(B::formatError(
				"{form} doesn't have a rank <kbd>#{rank}</kbd>.",
				form: $guild->governing_form->value,
				rank: $rank,
			));
			return;
		}

		$oldEntry = $this->db->table(OrgRankMapping::getTable())
			->where('min_rank', $rank)
			->firstObj(OrgRankMapping::class);
		if (!isset($oldEntry)) {
			$context->reply(B::formatError(
				"You haven't defined any access level for <strong>{rank}</strong>.",
				rank: $ranks[$rank],
			));
			return;
		}
		$senderAL = $this->accessManager->getAccessLevelForCharacter($sender);
		$senderHasHigherAL = $senderAL->higherThan($oldEntry->access_level);
		if ($senderAL !== AccessLevel::Superadmin && !$senderHasHigherAL) {
			$context->reply(B::error('You can only manage access levels below your own.'));
			return;
		}
		$this->db->table(OrgRankMapping::getTable())
			->where('min_rank', $rank)
			->delete();
		$context->reply(B::formatSuccess(
			'The access level mapping <strong>{rank}</strong> to <strong>{al}</strong> was deleted successfully.',
			rank: $ranks[$rank],
			al: $oldEntry->access_level->displayName(),
		));
	}

	/** Get a list of all your org's ranks */
	#[NCA\HandlesCommand('ranks')]
	#[NCA\Help\Group('org-ranks')]
	public function ranksCommand(CmdContext $context): void {
		if (!$this->guildController->isGuildBot()) {
			$context->reply(B::error('The bot must be in an org.'));
			return;
		}
		$org = $this->guildManager->byId($this->config->orgId??0, null, false);
		$this->displayGuildRanks($org, $context);
	}

	public function displayGuildRanks(?Guild $guild, CommandReply $sendto): void {
		if (!isset($guild)) {
			$sendto->reply(B::error("This org's governing form cannot be determined."));
			return;
		}
		$ranks = $guild->governing_form->getOrgRanks();
		$list = B::dl();
		foreach ($ranks as $id => $name) {
			$list->addField((string)$id, $name);
		}
		$window = B::window("Ranks of {$guild->governing_form->value} (" . count($ranks) . ')')
			->add(B::section("Org ranks of {$guild->governing_form->value}", $list));
		$sendto->reply($window->asDocument());
	}
}
