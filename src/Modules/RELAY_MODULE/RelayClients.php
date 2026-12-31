<?php declare(strict_types=1);

namespace Nadybot\Modules\RELAY_MODULE;

/**
 * The other bots of a relay, and which protocol versions they understand
 *
 * Only some transports and layers know who is in the relay. They set the rooms
 * they are going to join with expect(), and who is in them with setRoom(). Without
 * them, or as long as a room is still missing, the other bots are not known.
 */
class RelayClients {
	/** @var array<string,null|array<string,true>> Client IDs by room, null if the room is not known yet */
	private array $rooms = [];

	/** @var array<string,list<int>> Protocol versions by client ID */
	private array $versions = [];

	/** @var array<string,string> Name of the bot by client ID */
	private array $names = [];

	/** Forget everything, e.g. because the relay reconnects */
	public function clear(): void {
		$this->rooms = [];
		$this->versions = [];
		$this->names = [];
	}

	/** Announce the rooms for which setRoom() will be called */
	public function expect(string ...$rooms): void {
		foreach ($rooms as $room) {
			$this->rooms[$room] ??= null;
		}
	}

	/** Set who else is in a room */
	public function setRoom(string $room, string ...$clientIds): void {
		$this->rooms[$room] = array_fill_keys($clientIds, true);
	}

	public function join(string $clientId, string $room): void {
		if (isset($this->rooms[$room])) {
			$this->rooms[$room][$clientId] = true;
		}
	}

	/** A client left a room. If it is in no other room, it has to announce its versions again */
	public function leave(string $clientId, string $room): void {
		if (isset($this->rooms[$room])) {
			unset($this->rooms[$room][$clientId]);
		}
		foreach ($this->rooms as $clients) {
			if (isset($clients[$clientId])) {
				return;
			}
		}
		unset($this->versions[$clientId], $this->names[$clientId]);
	}

	/** Do we know who is in the relay? */
	public function areKnown(): bool {
		return count($this->rooms) > 0 && !in_array(null, $this->rooms, true);
	}

	/** @param list<int> $versions The protocol versions that this client understands */
	public function setVersions(string $clientId, array $versions): void {
		$this->versions[$clientId] = $versions;
	}

	public function setName(string $clientId, string $name): void {
		$this->names[$clientId] = $name;
	}

	/**
	 * The highest of our versions that everyone in the relay understands
	 *
	 * Clients that did not announce anything only understand version 1. If it
	 * is not known who is in the relay, there could always be one of them.
	 *
	 * @param non-empty-list<int> $ours The versions we understand
	 */
	public function commonVersion(array $ours): int {
		if (!$this->areKnown()) {
			return 1;
		}
		$common = $ours;
		foreach ($this->getIds() as $clientId) {
			$common = array_intersect($common, $this->versions[$clientId] ?? [1]);
		}
		return count($common) ? max($common) : 1;
	}

	/**
	 * Who does not understand $version?
	 *
	 * @return list<null|string> The names of these bots, or null for each bot without a known name
	 */
	public function withoutVersion(int $version): array {
		$result = [];
		foreach ($this->getIds() as $clientId) {
			if (!in_array($version, $this->versions[$clientId] ?? [1], true)) {
				$result []= $this->names[$clientId] ?? null;
			}
		}
		return $result;
	}

	/** @return list<string> */
	private function getIds(): array {
		$ids = [];
		foreach ($this->rooms as $clients) {
			$ids += $clients ?? [];
		}
		return array_map(strval(...), array_keys($ids));
	}
}
