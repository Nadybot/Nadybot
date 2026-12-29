<?php declare(strict_types=1);

namespace Nadybot\Modules\ORGLIST_MODULE;

use AO\Markup\{
	Build as B,
	Builder\DlBuilder,
	Builder\TableBuilder,
	Content,
	Node\Align,
};
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Config\BotConfig,
	DBSchema\Player,
	ModuleInstance,
	Modules\PLAYER_LOOKUP\Guild,
	Modules\PLAYER_LOOKUP\GuildManager,
	Modules\PLAYER_LOOKUP\PlayerManager,
	ParamClass\PCharacter,
	Types\AccessLevel,
	Types\Profession,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'whoisorg',
		accessLevel: AccessLevel::Guest,
		description: 'Display org info',
	)
]
class WhoisOrgController extends ModuleInstance {
	#[NCA\Inject]
	private BotConfig $config;

	#[NCA\Inject]
	private PlayerManager $playerManager;

	#[NCA\Inject]
	private GuildManager $guildManager;

	/** Show information about an organization */
	#[NCA\HandlesCommand('whoisorg')]
	public function whoisorgIdCommand(CmdContext $context, int $orgId, ?int $dimension): void {
		$dimension ??= $this->config->main->dimension;

		$guild = $this->guildManager->byId($orgId, $dimension);
		$context->reply($this->getOrgInfo($guild));
	}

	/** Show information about a character's org */
	#[NCA\HandlesCommand('whoisorg')]
	public function whoisorgCommand(CmdContext $context, PCharacter $char, ?int $dimension): void {
		$dimension ??= $this->config->main->dimension;
		$name = $char();

		$whois = $this->playerManager->byName($name, $dimension);
		if ($whois === null) {
			$context->reply(B::formatError('Could not find character info for <kbd>{name}</kbd>.', name: $name));
			return;
		} elseif (!isset($whois->guild_id) || $whois->guild_id === 0) {
			$context->reply(B::formatError('Character <kbd>{name}</kbd> does not seem to be in an org.', name: $name));
			return;
		}

		$guild = $this->guildManager->byId($whois->guild_id, $dimension);
		$context->reply($this->getOrgInfo($guild));
	}

	/** The window with the information about an org, or an error if there is none */
	public function getOrgInfo(?Guild $org): Content {
		if ($org === null) {
			return B::error(
				'Error in getting the org info. '.
				"Either the org does not exist or AO's server ".
				'was too slow to respond.'
			);
		}

		$leader = null;
		foreach ($org->members as $member) {
			if ($member->guild_rank_id === 0) {
				$leader = $member;
			}
		}

		$window = B::window("Org Info for {$org->orgname}")
			->add(B::section('General Info', self::renderGeneralInfo($org)));
		if (isset($leader)) {
			$window->add(B::section($leader->guild_rank, self::renderLeader($leader)));
		}
		$window->add(B::section('Members (' . count($org->members) . ')', self::renderProfessions($org)));
		return $window->asDocument();
	}

	/** Faction and levels of an org */
	private static function renderGeneralInfo(Guild $org): DlBuilder {
		$levels = [];
		foreach ($org->members as $member) {
			if (isset($member->level)) {
				$levels []= $member->level;
			}
		}
		$list = B::dl()->addField('Faction', $org->orgside->styled());
		if (count($levels) === 0) {
			return $list;
		}
		return $list
			->addField('Lowest lvl', min($levels))
			->addField('Highest lvl', max($levels))
			->addField('Average lvl', (int)round(array_sum($levels) / count($levels)));
	}

	private static function renderLeader(Player $leader): DlBuilder {
		return B::dl()
			->addField('Name', $leader->name)
			->addField('Profession', $leader->profession?->value)
			->addField('Level', $leader->level)
			->addField('Gender', $leader->gender)
			->addField('Breed', $leader->breed);
	}

	/** How many members of each profession an org has */
	private static function renderProfessions(Guild $org): TableBuilder {
		/** @var array<string,int> */
		$countProfs = [];
		foreach ($org->members as $member) {
			if (isset($member->profession)) {
				$countProfs[$member->profession->value] ??= 0;
				$countProfs[$member->profession->value]++;
			}
		}
		ksort($countProfs);
		$table = B::table();
		foreach ($countProfs as $prof => $numMembers) {
			$percent = (int)round(($numMembers * 100) / count($org->members));
			$table->addRow(
				B::td(B::strong($numMembers), align: Align::Right),
				B::td("({$percent}%)", align: Align::Right),
				B::text(
					B::img('tdb:GFX_GUI_ICON_PROFESSION_' . Profession::from($prof)->toNumber()),
					' ',
					$prof,
				),
			);
		}
		return $table;
	}
}
