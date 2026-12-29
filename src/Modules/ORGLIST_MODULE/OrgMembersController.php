<?php declare(strict_types=1);

namespace Nadybot\Modules\ORGLIST_MODULE;

use AO\Markup\{
	Build as B,
	Document,
	InlineContent,
};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	DBSchema\Player,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\GuildManager,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'orgmembers',
		accessLevel: AccessLevel::Member,
		description: 'Show guild members sorted by name',
	)
]
class OrgMembersController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private GuildManager $guildManager;

	/** Show the members of an organization, sorted by name */
	#[NCA\HandlesCommand('orgmembers')]
	public function orgmembers2Command(CmdContext $context, int $orgId): void {
		$context->reply('Getting org info...');

		$org = $this->guildManager->byId($orgId);
		if ($org === null) {
			$context->reply(B::error(
				"Error in getting the org info. Either org does not exist or AO's server was too slow to respond."
			));
			return;
		}

		$players = $this->db->table(Player::getTable())
			->where('guild_id', $orgId)
			->where('dimension', $this->db->getDim())
			->orderBy('name')
			->asObj(Player::class)
			->toList();
		$context->reply(self::renderMembers($org->orgname, $players));
	}

	/**
	 * The window with the members of an org, a section for every first letter
	 *
	 * @param list<Player> $players Sorted by name
	 */
	public static function renderMembers(string $orgName, array $players): Document {
		/** @var array<string,list<InlineContent>> */
		$letters = [];
		foreach ($players as $player) {
			$letters[$player->name[0]] []= self::renderMember($player);
		}
		$window = B::window("Org members for '{$orgName}' (" . count($players) . ')');
		foreach ($letters as $letter => $lines) {
			$window->add(B::pagebreak(), B::section($letter, B::p(B::join($lines, B::br()))));
		}
		return $window->asDocument();
	}

	private static function renderMember(Player $player): InlineContent {
		return B::text(
			B::strong($player->name),
			" ({$player->level}",
			((int)$player->ai_level > 0) ? B::text('/', B::green($player->ai_level)) : null,
			", {$player->gender} {$player->breed} ",
			isset($player->profession) ? B::strong($player->profession->value) : null,
			", {$player->guild_rank})",
		);
	}
}
