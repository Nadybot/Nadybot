<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\LIMITS;

use AO\Markup\{Build as B, InlineContent};
use AO\Utils;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	Collection,
	DB,
	DBSchema\RateIgnoreList,
	Exceptions\SQLException,
	ModuleInstance,
	ParamClass\PCharacter,
	Types\AccessLevel,
	Types\Status,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasMigrations,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'rateignore',
		accessLevel: AccessLevel::Mod,
		description: 'Add players to the rate limit ignore list to bypass limits check',
		defaultStatus: Status::Enabled
	)
]
class RateIgnoreController extends ModuleInstance {
	#[NCA\Inject]
	private DB $db;

	/** See a list of characters on the rate ignore list */
	#[NCA\HandlesCommand('rateignore')]
	#[NCA\Help\Prologue(
		"The rate ignore list is a list of characters/bots that should be able to\n".
		"access the bot, but would normally not be able to due to limits being set.\n".
		"See <a href='chatcmd:///tell <myname> help limits'><symbol>limits</a>"
	)]
	public function rateignoreCommand(CmdContext $context): void {
		$list = $this->all();
		if ($list->isEmpty()) {
			$context->reply(B::format('No entries in rate limit ignore list'));
			return;
		}
		$entries = B::ul();
		foreach ($list as $entry) {
			$entries->addItem(B::format(
				'<strong>{name}</strong> [added by {addedBy}] {date} [{remove}]',
				name: $entry->name,
				addedBy: $entry->added_by,
				date: B::datetime($entry->added_dt),
				remove: B::cmd("rateignore remove {$entry->name}", 'Remove'),
			));
		}
		$context->reply(B::window('Rate limit ignore list')->add($entries)->asDocument());
	}

	/** Add a character to the rate ignore list */
	#[NCA\HandlesCommand('rateignore')]
	public function rateignoreAddCommand(
		CmdContext $context,
		#[NCA\Parameter\Str('add')] string $action,
		PCharacter $who
	): void {
		$context->reply($this->add($who(), $context->char->name));
	}

	/** Remove a character from the rate ignore list */
	#[NCA\HandlesCommand('rateignore')]
	public function rateignoreRemoveCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $rem,
		PCharacter $who
	): void {
		$context->reply($this->remove($who()));
	}

	/**
	 * Add someone to the RateIgnoreList
	 *
	 * @param string $user   Person to add
	 * @param string $sender Name of the person that adds
	 *
	 * @return InlineContent Message of success or failure
	 *
	 * @throws SQLException
	 */
	public function add(string $user, string $sender): InlineContent {
		$user = Utils::normalizeCharacter($user);
		$sender = Utils::normalizeCharacter($sender);

		if ($user === '' || $sender === '') {
			return B::error(B::format('User or sender is blank'));
		}

		if ($this->check($user) === true) {
			return B::error(B::format('<strong>{user}</strong> is already on the rate limit ignore list.', user: $user));
		}
		$this->db->insert(new RateIgnoreList(
			name: $user,
			added_by: $sender,
			added_dt: time(),
		));
		return B::success(B::format('<strong>{user}</strong> has been added to the rate limit ignore list.', user: $user));
	}

	/**
	 * Remove someone from the rate-limit ignore list
	 *
	 * @param string $user Who to remove
	 *
	 * @return InlineContent Message with success or failure
	 *
	 * @throws SQLException
	 */
	public function remove(string $user): InlineContent {
		$user = Utils::normalizeCharacter($user);

		if ($user === '') {
			return B::error(B::format('User is blank'));
		}

		if ($this->check($user) === false) {
			return B::error(B::format('<strong>{user}</strong> is not on the rate limit ignore list.', user: $user));
		}
		$this->db->table(RateIgnoreList::getTable())->where('name', $user)->delete();
		return B::success(B::format('<strong>{user}</strong> has been removed from the rate limit ignore list.', user: $user));
	}

	public function check(string $user): bool {
		return $this->db->table(RateIgnoreList::getTable())
			->where('name', Utils::normalizeCharacter($user))
			->exists();
	}

	/**
	 * Get all rate ignore list entries
	 *
	 * @return Collection<int,RateIgnoreList>
	 *
	 * @throws SQLException
	 */
	public function all(): Collection {
		return $this->db->table(RateIgnoreList::getTable())
			->orderBy('name')
			->asObj(RateIgnoreList::class);
	}
}
