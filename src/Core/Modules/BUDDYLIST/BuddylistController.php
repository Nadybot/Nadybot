<?php declare(strict_types=1);

namespace Nadybot\Core\Modules\BUDDYLIST;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Remove,
	Attributes\Parameter\Str,
	BuddylistEntry,
	BuddylistManager,
	CmdContext,
	ModuleInstance,
	Nadybot,
	ParamClass\PCharacter,
	Safe,
	Types\AccessLevel,
};

/**
 * @author Tyrence (RK2)
 */
#[
	NCA\Instance,
	NCA\HasTests,
	NCA\DefineCommand(
		command: 'buddylist',
		accessLevel: AccessLevel::Admin,
		description: 'Shows and manages buddies on the buddylist',
		alias: 'friendlist'
	)
]
class BuddylistController extends ModuleInstance {
	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private BuddylistManager $buddylistManager;

	/** Show all characters currently on the buddylist */
	#[NCA\HandlesCommand('buddylist')]
	public function buddylistShowCommand(CmdContext $context): void {
		if ($this->buddylistManager->getSize() === 0) {
			$context->reply(B::format('There are no players on the buddy list.'));
			return;
		}
		$orphanCount = 0;
		$dupeCount = 0;
		$buddies = B::ul();
		$count = 0;
		foreach ($this->getSortedBuddyList() as $value) {
			if (!$value->known) {
				// skip the characters that have been added but the server hasn't sent back an update yet
				continue;
			}

			$count++;
			if (count($value->types ?? []) === 0) {
				$orphanCount++;
			}
			if (count($value->worker) > 1) {
				$dupeCount++;
			}
			$buddies->addItem($this->renderBuddyLine($value));
		}

		$window = B::window("Buddy list ({$count})")->add($buddies);
		$actions = [];
		if ($orphanCount > 0) {
			$actions []= B::text("Unknown: {$orphanCount} [", B::cmd('buddylist clean', 'remove orphans'), ']');
		}
		if ($dupeCount > 0) {
			$actions []= B::text("Duplicates: {$dupeCount} [", B::cmd('buddylist rebalance', 'remove duplicates'), ']');
		}
		if (count($actions)) {
			$window->add(B::p(B::join($actions, separator: B::br())));
		}
		$context->reply($window->asDocument());
	}

	/** Remove unneeded players from the buddy list */
	#[NCA\HandlesCommand('buddylist')]
	public function buddylistClearCommand(
		CmdContext $context,
		#[Str('clear', 'clean')] string $action
	): void {
		if ($this->buddylistManager->getSize() === 0) {
			$context->reply(B::format('There are no players on the buddy list.'));
			return;
		}
		$orphanCount = 0;
		$buddies = B::ul();
		$count = 0;
		foreach ($this->getSortedBuddyList() as $value) {
			if (!$value->known) {
				// skip the characters that have been added but the server hasn't sent back an update yet
				continue;
			}

			$removed = null;
			if (count($value->types ?? []) === 0) {
				$orphanCount++;
				$this->buddylistManager->remove($value->name);
				$removed = B::off('REMOVED');
			} else {
				// don't count removed characters
				$count++;
			}
			$buddies->addItem($this->renderBuddyLine($value, $removed));
		}

		$context->reply(B::format(
			'Removed {count} characters from the buddy list.',
			count: $orphanCount,
		));
		$context->reply(
			B::window("Buddy list ({$count})")
				->add($buddies, B::p("Removed: ({$orphanCount})"))
				->asDocument()
		);
	}

	/**
	 * Manually add a character to the buddy list
	 * Type is the reason why a character should be on the buddylist.
	 * It's displayed on the '<symbol>buddylist' command in square brackets.
	 */
	#[NCA\HandlesCommand('buddylist')]
	public function buddylistAddCommand(
		CmdContext $context,
		#[Str('add')] string $action,
		PCharacter $who,
		#[NCA\Parameter\WordStr] string $type
	): void {
		$name = $who();

		if (true === $this->buddylistManager->addName($name, $type)) {
			$context->reply(B::success(B::format('<strong>{name}</strong> added to the buddy list successfully.', name: $name)));
		} else {
			$context->reply(B::error(B::format('Could not add <strong>{name}</strong> to the buddy list.', name: $name)));
		}
	}

	/** Remove all characters from the buddylist. Use with caution. */
	#[
		NCA\HandlesCommand('buddylist'),
		NCA\Untestable,
	]
	public function buddylistRemAllCommand(
		CmdContext $context,
		#[Remove] string $rem,
		#[Str('all')] string $all
	): void {
		foreach ($this->buddylistManager->getBuddylist() as $uid => $buddy) {
			$this->chatBot->aoClient->buddyRemove($uid);
		}

		$context->reply(B::success(B::format('All characters have been removed from the buddy list.')));
	}

	/**
	 * Manually remove a character from the buddy list
	 * Type is the reason why a character is on the buddylist.
	 * It's displayed on the '<symbol>buddylist' command in square brackets.
	 */
	#[NCA\HandlesCommand('buddylist')]
	public function buddylistRemCommand(
		CmdContext $context,
		#[Remove] string $action,
		PCharacter $who,
		#[NCA\Parameter\WordStr] string $type
	): void {
		$name = $who();

		if ($this->buddylistManager->remove($name, $type)) {
			$context->reply(B::success(B::format('<strong>{name}</strong> removed from the buddy list successfully.', name: $name)));
		} else {
			$context->reply(B::error(B::format('Could not remove <strong>{name}</strong> from the buddy list.', name: $name)));
		}
	}

	/**
	 * Render a BuddylistEntry as one line
	 *
	 * The line is the name, $suffix, the reasons for being on the buddy list
	 * in square brackets, the workers in curly braces if there are several,
	 * and whether the character is online.
	 */
	public function renderBuddyLine(BuddylistEntry $entry, ?InlineContent $suffix=null): InlineContent {
		$parts = [$entry->name];
		if (isset($suffix)) {
			$parts []= $suffix;
		}
		$parts []= '[' . (count($entry->types) ? implode(', ', array_keys($entry->types)) : '-') . ']';
		if (count($entry->worker) > 1) {
			$parts []= '{' . implode(', ', array_keys($entry->worker)) . '}';
		}
		if ($entry->known && $entry->online) {
			$parts []= B::on('Online');
		}
		return B::join($parts, separator: ' ');
	}

	/** Search for characters on the buddylist containing &lt;search&gt; */
	#[NCA\HandlesCommand('buddylist')]
	public function buddylistSearchCommand(
		CmdContext $context,
		#[Str('search')] string $action,
		string $search
	): void {
		if ($this->buddylistManager->getSize() === 0) {
			$context->reply(B::format('There are no characters on the buddy list.'));
			return;
		}
		$count = 0;
		$buddies = B::ul();
		$quotedSearch = preg_quote($search, '/');
		foreach ($this->getSortedBuddyList() as $value) {
			if (Safe::pregMatches("/{$quotedSearch}/i", $value->name)) {
				$count++;
				$buddies->addItem($this->renderBuddyLine($value));
			}
		}

		if ($count === 0) {
			$context->reply(B::format(
				'No characters on the buddy list found containing <kbd>{search}</kbd>',
				search: $search,
			));
			return;
		}
		$context->reply(
			B::window("Buddy List Search ({$count})")
				->add(B::format('Buddy list Search: <kbd>{search}</kbd>', search: $search), $buddies)
				->asDocument()
		);
	}

	/** Re-balance the buddies on the workers by removing and re-adding all of them */
	#[
		NCA\HandlesCommand('buddylist'),
		NCA\Untestable
	]
	public function buddylistRebalanceCommand(
		CmdContext $context,
		#[Str('rebalance')] string $action,
	): void {
		if ($this->buddylistManager->getSize() === 0) {
			$context->reply(B::format('There are no characters on the buddy list.'));
			return;
		}
		if ($this->buddylistManager->isRebalancing()) {
			$context->reply(B::error(B::format('There is already a rebalance in progress.')));
			return;
		}
		$this->buddylistManager->rebalance($context);
		$context->reply(B::format(
			'Rebalancing all {count} buddies...',
			count: $this->buddylistManager->getSize(),
		));
	}

	/**
	 * @return array<int,BuddylistEntry>
	 *
	 * @psalm-return list<BuddylistEntry>
	 */
	public function getSortedBuddyList(): array {
		$buddylist = $this->buddylistManager->getBuddylist();
		usort($buddylist, static function (BuddylistEntry $entry1, BuddylistEntry $entry2): int {
			return strnatcmp($entry1->name, $entry2->name);
		});
		return $buddylist;
	}
}
