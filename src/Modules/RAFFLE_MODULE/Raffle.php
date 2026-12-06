<?php declare(strict_types=1);

namespace Nadybot\Modules\RAFFLE_MODULE;

use AO\Markup\{Build as B, InlineContent};
use Nadybot\Core\{Safe, Types\CommandReply};

class Raffle {
	/** Timestamp when the raffle was started */
	public int $start;

	/** Unix timestamp when the raffle was announced the last time */
	public ?int $lastAnnounce = null;

	/**
	 * @param CommandReply     $sendto           Where to send announcements, etc. to
	 * @param string           $raffler          Name of the character giving away items
	 * @param list<RaffleSlot> $slots
	 * @param ?int             $start            Timestamp when the raffle was started
	 * @param ?int             $end              If set, this is the unix timestamp when the raffle will end
	 * @param ?int             $announceInterval Interval (in second) between 2 announcements
	 * @param bool             $allowMultiJoin   Allow someone to join for more than 1 item at a time
	 */
	public function __construct(
		public CommandReply $sendto,
		public string $raffler,
		public array $slots=[],
		?int $start=null,
		public ?int $end=null,
		public ?int $announceInterval=null,
		public bool $allowMultiJoin=true,
	) {
		$this->start = $this->lastAnnounce = $start ?? time();
	}

	/**
	 * The raffle as markup: one line per slot, "Item N: " before each but a single slot
	 *
	 * @return list<InlineContent>
	 */
	public function display(): array {
		$multiple = count($this->slots) > 1;
		$lines = [];
		foreach ($this->slots as $i => $slot) {
			$parts = [];
			if ($multiple) {
				$parts []= 'Item ' . ($i + 1) . ': ';
			}
			$parts []= B::strong($slot->display());
			$lines []= B::text(...$parts);
		}
		return $lines;
	}

	public function fromString(string $text): void {
		$text = Safe::pregReplace("/>\s*</", '>,<', $text);
		// Items with "," in their name get this escaped
		$text = Safe::pregReplaceCallback(
			"/(['\"]?itemref:\/\/\d+\/\d+\/\d+['\"]?>)(.+?)(<\/a>)/",
			/** @param string[] $matches */
			static function (array $matches): string {
				return $matches[1] .  str_replace(',', '&#44;', $matches[2]) . $matches[3];
			},
			$text
		);
		$parts = Safe::pregSplit("/\s*,\s*/", $text);
		foreach ($parts as $part) {
			$slot = new RaffleSlot();
			$slot->fromString($part);
			$this->slots []= $slot;
		}
	}

	/** @return list<string> */
	public function getParticipantNames(): array {
		/** @var list<string> */
		$result = array_values(array_reduce(
			$this->slots,
			/**
			 * @param string[] $carry
			 *
			 * @return string[]
			 */
			static function (array $carry, RaffleSlot $slot): array {
				return array_unique([...$carry, ...$slot->participants]);
			},
			[]
		));
		return $result;
	}

	public function isInRaffle(string $player, ?int $slot=null): ?bool {
		if ($slot !== null) {
			if (!isset($this->slots[$slot])) {
				return null;
			}
			$participants = $this->slots[$slot]->participants;
		} else {
			$participants = $this->getParticipantNames();
		}
		return in_array($player, $participants, true);
	}

	/** @return list<string> */
	public function getWinnerNames(): array {
		/** @var list<list<string>> */
		$winners = array_map(
			/** @return list<string> */
			static function (RaffleSlot $slot): array {
				return $slot->getWinnerNames();
			},
			$this->slots
		);

		return array_merge(...$winners);
	}

	public function getMatchingSlot(RaffleSlot $check): ?RaffleSlot {
		foreach ($this->slots as $slot) {
			if ($slot->isSameAs($check)) {
				return $slot;
			}
		}
		return null;
	}
}
