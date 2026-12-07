<?php declare(strict_types=1);

namespace Nadybot\Modules\BASIC_CHAT_MODULE;

use AO\Markup\{Build as B, Content};
use Nadybot\Core\{
	Attributes as NCA,
	Attributes\Parameter\Str,
	CmdContext,
	Events\LeaveMyPrivEvent,
	ModuleInstance,
	Types\AccessLevel,
};

/**
 * Commands this class contains:
 */
#[
	NCA\Instance,
	NCA\DefineCommand(
		command: 'group',
		accessLevel: AccessLevel::Guest,
		description: 'Join the group selection',
	),
	NCA\DefineCommand(
		command: 'group manage',
		accessLevel: AccessLevel::RaidLeader,
		description: 'Divide people into groups',
	),
]
class ChatGroupingController extends ModuleInstance {
	/** @var list<string> */
	public array $joined = [];

	/** @var array<int,list<string>> */
	public array $grouped = [];

	/** Clear current grouping */
	#[NCA\HandlesCommand('group manage')]
	public function groupClearCommand(
		CmdContext $context,
		#[Str('clear')] string $action,
	): void {
		$this->joined = [];
		$this->grouped = [];
		$context->reply(B::success('All grouping cleared.'));
	}

	/** Show current groups */
	#[NCA\HandlesCommand('group')]
	public function groupShowCommand(
		CmdContext $context,
	): void {
		if (!count($this->grouped)) {
			if (!count($this->joined)) {
				$context->reply(B::text('No current groups, no players joined.'));
				return;
			}
			$window = B::window(count($this->joined) . ' players joined')->add(
				B::section('Joined players', self::nameList($this->joined)),
				B::p(B::i('Use ', B::strong(B::symbol(), 'group divide <number of groups>'), ' to divide into groups.')),
			);
			$context->reply(B::text('No current groups, ', $window->link(count($this->joined) . ' players joined'), '.'));
			return;
		}
		$context->reply(B::window('Current groups')->add(...self::renderGroups($this->grouped))->asDocument());
	}

	/** Divide joined people into equally-sized groups */
	#[NCA\HandlesCommand('group manage')]
	public function groupDivideCommand(
		CmdContext $context,
		#[Str('divide')] string $action,
		int $numGroups,
	): void {
		if (!count($this->joined)) {
			$context->reply(B::error('No one has joined yet.'));
			return;
		}
		if (count($this->joined) < $numGroups) {
			$context->reply(B::error('You cannot divide ' . count($this->joined) . " by {$numGroups}."));
			return;
		}
		$this->grouped = [];
		$queue = $this->joined;
		for ($i = 0; $i < count($this->joined); $i++) {
			// @phpstan-ignore argument.type
			$entry = array_rand($queue);
			$this->grouped[$i % $numGroups] ??= [];
			$this->grouped[$i % $numGroups] []= $queue[$entry];
			unset($queue[$entry]);
		}
		$window = B::window('Divided ' . count($this->joined) . ' players')
			->add(...self::renderGroups($this->grouped));
		$context->reply($window->asDocument());
	}

	/** Join the currently rolled groups */
	#[NCA\HandlesCommand('group')]
	public function groupJoinCommand(
		CmdContext $context,
		#[Str('join')] string $action,
	): void {
		if (in_array($context->char->name, $this->joined, true)) {
			$context->reply(B::error("You've already joined."));
			return;
		}
		$this->joined []= $context->char->name;
		$context->reply(B::success('You joined the grouping.'));
	}

	/** Leave the currently rolled groups */
	#[NCA\HandlesCommand('group')]
	public function groupLeaveCommand(
		CmdContext $context,
		#[Str('leave')] string $action,
	): void {
		if (!in_array($context->char->name, $this->joined, true)) {
			$context->reply(B::error("You're not in the grouping."));
			return;
		}
		$this->joined = array_values(array_diff($this->joined, [$context->char->name]));
		$context->reply(B::success('You left the grouping.'));
	}

	/** Removes people from the grouping when they leave the channel */
	#[NCA\HandlesEvent]
	public function leavePrivEvent(LeaveMyPrivEvent $eventObj): void {
		if (!in_array($eventObj->sender, $this->joined, true)) {
			return;
		}
		$this->joined = array_values(array_diff($this->joined, [$eventObj->sender]));
	}

	/**
	 * One section per group
	 *
	 * @param iterable<int,iterable<string>> $groups
	 *
	 * @return list<Content>
	 */
	private static function renderGroups(iterable $groups): array {
		$sections = [];
		foreach ($groups as $groupId => $members) {
			$sections []= B::section('Group ' . ($groupId + 1), self::nameList($members));
		}
		return $sections;
	}

	/** @param iterable<string> $names */
	private static function nameList(iterable $names): Content {
		$list = B::ul();
		foreach ($names as $name) {
			$list->addItem($name);
		}
		return $list;
	}
}
