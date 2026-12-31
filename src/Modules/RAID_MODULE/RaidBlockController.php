<?php declare(strict_types=1);

namespace Nadybot\Modules\RAID_MODULE;

use AO\Markup\{Build as B, InlineContent};
use AO\Utils;
use Illuminate\Database\UniqueConstraintViolationException;
use Nadybot\Core\{
	Attributes as NCA,
	CmdContext,
	DB,
	Markup,
	Markup\StoredText,
	ModuleInstance,
	Modules\ALTS\AltsController,
	Nadybot,
	ParamClass\PCharacter,
	ParamClass\PDuration,
	Types\AccessLevel,
};

/**
 * This class contains all functions necessary to deal with temporary raid blocks
 */
#[
	NCA\Instance,
	NCA\HasMigrations('Migrations/Block'),
	NCA\DefineCommand(
		command: 'raidblock',
		accessLevel: AccessLevel::Member,
		description: 'Check your raid blocks',
	),
	NCA\DefineCommand(
		command: RaidBlockController::CMD_RAIDBLOCK_EDIT,
		accessLevel: AccessLevel::RaidLeader1,
		description: 'Temporarily block raiders',
	)
]
class RaidBlockController extends ModuleInstance {
	/** @var string */
	public const string POINTS_GAIN = 'points';

	/** @var string */
	public const string JOIN_RAIDS = 'join';

	/** @var string */
	public const string AUCTION_BIDS = 'bid';

	public const string CMD_RAIDBLOCK_EDIT = 'raidblock add/remove';

	public int $lastExpiration = 0;

	/** @var array<string,array<string,RaidBlock>> */
	public array $blocks = [];

	#[NCA\Inject]
	private DB $db;

	#[NCA\Inject]
	private Markup $markup;

	#[NCA\Inject]
	private Nadybot $chatBot;

	#[NCA\Inject]
	private AltsController $altsController;

	#[NCA\Setup]
	public function setup(): void {
		$this->loadBlocks();
	}

	/** Load all blocks from the database into memory */
	public function loadBlocks(): void {
		$this->db->table(RaidBlock::getTable())
			->orWhere('expiration', '<=', time())
			->delete();
		$this->db->table(RaidBlock::getTable())
			->asObj(RaidBlock::class)
			->each(function (RaidBlock $block): void {
				$this->blocks[$block->player] ??= [];
				$this->blocks[$block->player][$block->blocked_from] = $block;
			});
	}

	/** Remove all temporary bans that are expired from memory */
	public function expireBans(): void {
		// Prevent loops that check blocks from over-triggering this
		if (time() <= $this->lastExpiration) {
			return;
		}
		$this->lastExpiration = time();
		foreach ($this->blocks as $player => $blocks) {
			foreach ($blocks as $from => $block) {
				if ($block->expiration !== null && $block->expiration <= time()) {
					unset($this->blocks[$player][$from]);
				}
			}
			if (!count($this->blocks[$player])) {
				unset($this->blocks[$player]);
			}
		}
	}

	/** Check if a player is blocked from a certain raid activity */
	public function isBlocked(string $player, string $activity): bool {
		$player = $this->altsController->getMainOf($player);
		$this->expireBans();
		return isset($this->blocks[Utils::normalizeCharacter($player)][$activity]);
	}

	/** Get a descriptive noun for a raid block key */
	public function blockToString(string $block): string {
		$mapping = [
			static::AUCTION_BIDS => 'bidding in auctions',
			static::JOIN_RAIDS => 'joining raids',
			static::POINTS_GAIN => 'gaining raid points',
		];
		return $mapping[$block] ?? 'an unknown activity';
	}

	/**
	 * Block a player from attending aspects of the raids
	 *
	 * If &lt;duration&gt; is given, then the block is only temporary.
	 * Permanent blocks can only be lifted manually.
	 */
	#[NCA\HandlesCommand(self::CMD_RAIDBLOCK_EDIT)]
	public function raidBlockAddCommand(
		CmdContext $context,
		#[NCA\Parameter\StrChoice('points', 'join', 'bid')] string $blockFrom,
		PCharacter $character,
		?PDuration $duration,
		InlineContent $reason
	): void {
		$character = $character();
		$expiration = null;
		if (null === $this->chatBot->getUid($character)) {
			$context->reply(B::formatError("<kbd>{character}</kbd> doesn't exist.", character: $character));
			return;
		}
		if ($this->isBlocked($character, $blockFrom)) {
			$context->reply(self::alreadyBlocked($character, $blockFrom));
			return;
		}
		$character = $this->altsController->getMainOf($character);
		if (isset($duration)) {
			$duration = $duration->toSecs();
			$expiration = time() + $duration;
		}

		$block = new RaidBlock(
			blocked_by: $context->char->name,
			blocked_from: $blockFrom,
			expiration: $expiration??null,
			player: $character,
			reason: StoredText::fromContent($reason),
			time: time(),
		);
		$this->blocks[$character] ??= [];
		try {
			$this->db->awaitBeginTransaction();
			$this->db->table(RaidBlock::getTable())
				->orWhere('expiration', '<=', time())
				->delete();
			$this->db->insert($block);
		} catch (UniqueConstraintViolationException) {
			$this->db->rollback();
			$context->reply(self::alreadyBlocked($character, $blockFrom));
			return;
		} catch (\Throwable $e) {
			$this->db->rollback();
			throw $e;
		}
		$this->blocks[$character][$blockFrom] = $block;
		$this->db->commit();
		$context->reply(B::formatSuccess(
			'<strong>{character}</strong> is now blocked from <strong>{activity}</strong> {until}',
			character: $character,
			activity: $this->blockToString($blockFrom),
			until: (is_int($duration) && $duration > 0)
				? B::format('for <strong>{duration}</strong>.', duration: B::duration($duration))
				: 'until someone removes the block.',
		));
	}

	/** Check if you are blocked from some raid aspects and for how long */
	#[NCA\HandlesCommand('raidblock')]
	public function raidBlockCommand(CmdContext $context): void {
		$this->expireBans();
		$player = $this->altsController->getMainOf($context->char->name);
		if (!isset($this->blocks[$player])) {
			$context->reply(B::text('You are currently not blocked from any part of raiding.'));
			return;
		}
		$blocks = $this->blocks[$player];
		$list = B::ul();
		foreach ($blocks as $name => $block) {
			$list->addItem($this->blockLine($name, $block));
		}
		$context->reply(B::document(
			B::p('You are blocked from the following raid part' . ((count($blocks) > 1) ? 's' : '') . ':'),
			$list,
		));
	}

	/** Check another character's blocks */
	#[NCA\HandlesCommand(self::CMD_RAIDBLOCK_EDIT)]
	public function raidBlockShowCommand(CmdContext $context, PCharacter $char): void {
		$player = $char();
		$player = $this->altsController->getMainOf($player);
		$this->expireBans();
		if (!isset($this->blocks[$player])) {
			$context->reply(self::notBlocked($player));
			return;
		}
		$blocks = $this->blocks[$player];
		$list = B::ul();
		foreach ($blocks as $name => $block) {
			$list->addItem(
				$this->blockLine($name, $block),
				B::format(' (by <strong>{by}</strong>: {reason})', by: $block->blocked_by, reason: StoredText::display($this->markup, $block->reason)),
			);
		}
		$context->reply(
			B::window("Active blocks for {$player}")
				->add(B::section("Active blocks for {$player}", $list))
				->asDocument('Active raid blocks (' . count($blocks) . ')')
		);
	}

	/** Lift all or just one raid block from a character */
	#[NCA\HandlesCommand(self::CMD_RAIDBLOCK_EDIT)]
	public function raidBlockLiftCommand(
		CmdContext $context,
		#[NCA\Parameter\Remove] string $action,
		PCharacter $char,
		#[NCA\Parameter\StrChoice('points', 'join', 'bid')] ?string $blockFrom
	): void {
		$player = $char();
		$player = $this->altsController->getMainOf($player);
		$this->expireBans();
		if (!isset($this->blocks[$player])) {
			$context->reply(self::notBlocked($player));
			return;
		}
		if (isset($blockFrom) && !isset($this->blocks[$player][$blockFrom])) {
			$context->reply(B::formatError(
				'<strong>{player}</strong> is currently not blocked from {activity}.',
				player: $player,
				activity: $this->blockToString($blockFrom),
			));
			return;
		}
		$query = $this->db->table(RaidBlock::getTable())
			->where('player', $player);
		if (isset($blockFrom)) {
			$query->where('blocked_from', $blockFrom);
			unset($this->blocks[$player][$blockFrom]);
			if (!count($this->blocks[$player])) {
				unset($this->blocks[$player]);
			}
		} else {
			unset($this->blocks[$player]);
		}
		$query->update(['expiration' => time()]);
		$context->reply(B::formatSuccess('Raidblock removed from <strong>{player}</strong>.', player: $player));
	}

	/** What a block blocks, and until when */
	private function blockLine(string $name, RaidBlock $block): InlineContent {
		return B::text(
			B::strong($this->blockToString($name)),
			': until ',
			(isset($block->expiration) && $block->expiration > 0) ? B::datetime($block->expiration) : 'block is lifted',
		);
	}

	private static function alreadyBlocked(string $character, string $blockFrom): InlineContent {
		return B::formatError(
			'<strong>{character}</strong> is already blocked on <strong>{from}</strong>.',
			character: $character,
			from: $blockFrom,
		);
	}

	private static function notBlocked(string $player): InlineContent {
		return B::formatError('<strong>{player}</strong> is currently not blocked from any part of raiding.', player: $player);
	}
}
