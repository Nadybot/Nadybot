<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\CONFIG;

use AO\Markup\{Build as B, Content};
use Nadybot\Core\{
	AccessManager,
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	DBSchema\CmdCfg,
	DBSchema\CmdPermission,
	DBSchema\CommandSearchResult,
	Exceptions\SQLException,
	ModuleInstance,
	Types\AccessLevel,
	Types\Status,
};

#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'cmdsearch',
		accessLevel: AccessLevel::Guest,
		description: 'Finds commands based on key words',
		defaultStatus: Status::Enabled,
		alias: 'searchcmd'
	)
]
class CommandSearchController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private AccessManager $accessManager;

	/** Search for a command */
	#[NCA\HandlesCommand('cmdsearch')]
	public function searchCommand(CmdContext $context, string $search): void {
		$commands = $this->getAllCmds();
		$access = true;
		// if a mod or higher, show all commands, not just enabled commands
		if (!$this->accessManager->checkAccess($context->char->name, AccessLevel::Mod)) {
			$commands = $this->filterDisabled($commands);
			$access = false;
		}

		$commands = $this->filterResultsByAccessLevel($context->char->name, $commands);

		$exactMatch = $commands->where('cmd', $search)->first();

		if ($exactMatch) {
			$results = new Collection([$exactMatch]);
			$exactMatch = true;
		} else {
			$exactMatch = true;
			$results = $this->orderBySimilarity($commands, $search)->slice(0, 5);
		}

		$msg = $this->render($results, $access, $exactMatch);

		$context->reply($msg);
	}

	/**
	 * Remove all commands that we don't have access to
	 *
	 * @param Collection<int,CommandSearchResult> $data
	 *
	 * @return Collection<int,CommandSearchResult>
	 *
	 * @throws SQLException
	 */
	public function filterResultsByAccessLevel(string $sender, Collection $data): Collection {
		$charAccessLevel = $this->accessManager->getSingleAccessLevel($sender);
		return $data->filter(static function (CommandSearchResult $cmd) use ($charAccessLevel): bool {
			$cmd->permissions = array_filter($cmd->permissions, static function (CmdPermission $perm) use ($charAccessLevel): bool {
				return $charAccessLevel->atLeast($perm->access_level);
			});
			return count($cmd->permissions) > 0;
		});
	}

	/**
	 * @param Collection<int,CommandSearchResult> $data
	 *
	 * @return Collection<int,CommandSearchResult>
	 */
	public function orderBySimilarity(Collection $data, string $search): Collection {
		return $data->each(static function (CommandSearchResult $row) use ($search): void {
			similar_text($row->cmd, $search, $row->similarity_percent);
		})->filter(static function (CommandSearchResult $row): bool {
			return $row->similarity_percent >= 66;
		})->uasort(static function (CommandSearchResult $row1, CommandSearchResult $row2): int {
			return $row2->similarity_percent <=> $row1->similarity_percent;
		});
	}

	/** @param Collection<int,CommandSearchResult> $results */
	public function render(Collection $results, bool $hasAccess, bool $exactMatch): Content {
		if ($results->isEmpty()) {
			return B::error('No results found.');
		}
		$count = $results->count();
		$window = B::window($exactMatch ? "Command Search Results ({$count})" : "Possible Matches ({$count})");
		foreach ($results as $row) {
			$window->add(B::section($row->cmd)->add(B::p(B::format(
				'{module} - {description} [{help}]',
				module: $hasAccess ? B::cmd("config {$row->module}", $row->module) : $row->module,
				description: $row->description,
				help: B::cmd("help {$row->cmd}", 'help'),
			))));
		}
		return $window->asDocument();
	}

	/** @return Collection<int,CommandSearchResult> */
	public function findSimilarCommands(string $search, string $sender): Collection {
		$commands = $this->getAllCmds();
		$commands = $this->filterDisabled($commands);
		$commands = $this->filterResultsByAccessLevel($sender, $commands);
		return $this->orderBySimilarity($commands, $search);
	}

	/** @return Collection<int,CommandSearchResult> */
	protected function getAllCmds(): Collection {
		$permissions = $this->db->table(CmdPermission::getTable())
			->asObj(CmdPermission::class)
			->groupBy('cmd');
		return $this->db->table(CmdCfg::getTable())
			->where('cmdevent', 'cmd')
			->asObj(CommandSearchResult::class)
			->each(static function (CommandSearchResult $cmd) use ($permissions): void {
				$keyed = $permissions->get($cmd->cmd, new \Nadybot\Core\Collection())
					->keyByString('permission_set');
				$cmd->permissions = $keyed->toArray();
			});
	}

	/**
	 * @param Collection<int,CommandSearchResult> $commands
	 *
	 * @return Collection<int,CommandSearchResult>
	 */
	protected function filterDisabled(Collection $commands): Collection {
		return $commands->filter(static function (CommandSearchResult $cmd): bool {
			$cmd->permissions = array_filter($cmd->permissions, static function (CmdPermission $perm): bool {
				return $perm->enabled;
			});
			return count($cmd->permissions) > 0;
		})->values();
	}
}
